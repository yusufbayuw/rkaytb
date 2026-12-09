<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, BudgetLine, BudgetRevision, Cycle, NarrativeConflict, Organization, SharedPool, SharedPoolRevision, Synthesis, Unit};
use App\Support\RkaDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Planning figures and explicit, frozen cash assumptions; never fabricate cash or actuals. */
class PlanningBookReport
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['book' => $message]);
    }

    public function capture(Cycle $cycle, bool $lock = false, bool $draft = false): array
    {
        // Normalize persisted attributes; freshly created Eloquent models can omit DB defaults.
        $query = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id);
        $cycle = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        if ($cycle->status !== 'draft') $this->fail('RKA perencanaan hanya tersedia pada siklus terbuka.');
        $closingPending = ApprovalRequest::where('organization_id', $cycle->organization_id)
            ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)->where('status', 'pending')->exists();
        if (!$draft && $closingPending) $this->fail('Penerbitan RKA perencanaan hanya tersedia sebelum closing.');
        $profile = BudgetSummaryService::profileFor($cycle);
        if (!is_array($profile)) $this->fail('Tetapkan klasifikasi anggaran terlebih dahulu.');
        app(BudgetSummaryService::class)->validateProfile($profile);
        if (!is_bool($profile['sharing_already_in_expense'] ?? null)) {
            $this->fail('Pastikan kebijakan penyertaan Sharing Budget dalam belanja telah ditetapkan.');
        }
        $budgetRevisionPending = BudgetRevision::forCycle($cycle)->where('status', 'pending')->exists();
        $poolRevisions = SharedPoolRevision::forCycle($cycle)->where('status', 'pending')->get()->keyBy('pool_id');
        $disputeOpen = DB::table('rka_sharing_disputes')->where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->where('status', 'open')->exists();
        if (!$draft && ($budgetRevisionPending || $poolRevisions->isNotEmpty() || $disputeOpen)) {
            $this->fail('Selesaikan revisi dan sengketa anggaran sebelum review buku.');
        }
        $conflictOpen = NarrativeConflict::where('organization_id', $cycle->organization_id)->where('status', 'open')
            ->whereHas('instance', fn ($q) => $q->where('cycle_id', $cycle->id))->exists();
        if (!$draft && $conflictOpen) $this->fail('Selesaikan konflik narasi sebelum review buku.');
        $split = BudgetSummaryService::separatesInvestment($profile);
        $get = fn ($query) => ($lock ? $query->lockForUpdate() : $query)->get();
        $orgQuery = Organization::whereKey($cycle->organization_id);
        $org = ($lock ? $orgQuery->lockForUpdate() : $orgQuery)->firstOrFail();
        $units = $get(Unit::where('organization_id', $cycle->organization_id)->orderBy('id'));
        $budgets = $get(BudgetLine::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)->orderBy('id'));
        $pools = $get(SharedPool::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)->orderBy('id'));
        $syntheses = $get(Synthesis::where('organization_id', $cycle->organization_id)->where('status', 'verified')
            ->whereHas('instance', fn ($q) => $q->where('organization_id',$cycle->organization_id)->where('cycle_id', $cycle->id))->orderBy('id'));
        if (!$draft && $budgets->isEmpty()) $this->fail('Belum ada anggaran yang disetujui.');
        // A pending formal pool revision does not replace the approved baseline in a draft document.
        if ($draft) $pools = $pools->map(fn ($pool) => $poolRevisions->get($pool->id)?->baselinePool() ?? $pool);
        $unapproved = $unapprovedPools = $invalidSchedules = 0;
        $empty = fn ($name) => ['unit' => $name, 'plan_income'=>'0.00', 'plan_expense'=>'0.00',
            'plan_sharing'=>'0.00', 'plan_excluded_income'=>'0.00'] + ($split ? ['plan_investment'=>'0.00'] : []);
        $rows = [];
        foreach ($units as $unit) if ($unit->active) $rows[$unit->id] = $empty($unit->name) + ['unit_id'=>$unit->id];
        $rows['none'] = $empty('Tanpa unit') + ['unit_id'=>null];
        $missing = 0;
        foreach ($budgets as $line) {
            if ($line->status !== 'approved' || !$line->approved_by || !$line->created_by || $line->isMaker((int) $line->approved_by)) {
                if (!$draft) $this->fail('Rincian #'.$line->id.' belum disetujui secara independen.');
                $unapproved++;
            }
            $key = $line->unit_id ?? 'none';
            if (!isset($rows[$key])) $this->fail('Unit anggaran #'.$line->id.' tidak valid atau tidak aktif.');
            $amount = RkaDecimal::input($line->amount, 'book');
            if (in_array($line->category, $profile['income_categories'], true)) {
                $rows[$key]['plan_income'] = bcadd($rows[$key]['plan_income'], $amount, 2);
                if (in_array($line->category, $profile['excluded_income_categories'] ?? [], true)) {
                    $rows[$key]['plan_excluded_income'] = bcadd($rows[$key]['plan_excluded_income'], $amount, 2);
                }
            } elseif (in_array($line->category, $profile['expense_categories'], true)) {
                $field = BudgetSummaryService::isInvestment($profile,$line->category) ? 'plan_investment' : 'plan_expense';
                $rows[$key][$field] = bcadd($rows[$key][$field], $amount, 2);
            } else $this->fail('Kategori rincian #'.$line->id.' belum diklasifikasikan.');
            if (BudgetPeriodPlan::hasSchedule($line->period_amounts)) {
                if (BudgetPeriodPlan::read($cycle, $line->period_amounts, $amount) === null) {
                    if (!$draft) $this->fail('Rencana bulanan rincian #'.$line->id.' tidak valid.');
                    $invalidSchedules++;
                }
            } else $missing++;
        }
        foreach ($pools as $pool) {
            if ($pool->status !== 'approved' || !$pool->approved_by || !$pool->created_by ||
                (int) $pool->approved_by === (int) $pool->created_by) {
                if (!$draft) $this->fail('Sharing Budget '.$pool->code.' belum disetujui secara independen.');
                $unapprovedPools++;
            }
            if (!is_array($pool->allocations) || !$pool->allocations) {
                $this->fail('Sharing Budget '.$pool->code.' belum memiliki alokasi lengkap.');
            }
            $sum = '0.00';
            foreach ($pool->allocations as $unitId => $value) {
                if (!ctype_digit((string)$unitId) || !isset($rows[(int)$unitId])) $this->fail('Penerima Sharing Budget tidak aktif atau tidak valid.');
                $value = RkaDecimal::input($value, 'book');
                $sum = bcadd($sum, $value, 2);
                $rows[(int)$unitId]['plan_sharing'] = bcadd($rows[(int)$unitId]['plan_sharing'], $value, 2);
            }
            if (bccomp($sum, RkaDecimal::input($pool->amount, 'book'), 2) !== 0) $this->fail('Total Sharing Budget tidak cocok.');
            if (!$draft) app(SharedPoolUnitConsentService::class)->requireAll($pool, $cycle);
        }
        $totals = $empty('');
        foreach ($rows as &$row) {
            $row['plan_surplus'] = bcsub(bcsub($row['plan_income'], $row['plan_expense'], 2),
                $profile['sharing_already_in_expense'] ? '0.00' : $row['plan_sharing'], 2);
            $row['plan_surplus_without_excluded_income'] = bcsub($row['plan_surplus'], $row['plan_excluded_income'], 2);
            if ($split) {
                $row['plan_total_spending'] = bcadd(bcadd($row['plan_expense'],$row['plan_investment'],2),
                    $profile['sharing_already_in_expense'] ? '0.00' : $row['plan_sharing'],2);
                $row['plan_balance_after_investment'] = bcsub($row['plan_surplus'],$row['plan_investment'],2);
            }
            foreach (['plan_income','plan_expense','plan_sharing','plan_excluded_income', ...($split ? ['plan_investment'] : [])] as $field) {
                $totals[$field] = bcadd($totals[$field], $row[$field], 2);
            }
        }
        unset($row);
        $expense = bcadd($totals['plan_expense'], $profile['sharing_already_in_expense'] ? '0.00' : $totals['plan_sharing'], 2);
        $surplus = bcsub($totals['plan_income'], $expense, 2);
        $report = [
            'period' => [$cycle->starts_on->toDateString(), $cycle->ends_on->toDateString()],
            'profile' => $profile, 'budget_count' => $budgets->count(), 'missing_schedule_count' => $missing,
            'unit_managerial' => array_values($rows),
            'consolidated' => [
                'income' => $totals['plan_income'], 'direct_expense' => $totals['plan_expense'],
                'sharing' => $totals['plan_sharing'], 'expense' => $expense, 'surplus' => $surplus,
                'excluded_income' => $totals['plan_excluded_income'],
                'surplus_without_excluded_income' => bcsub($surplus, $totals['plan_excluded_income'], 2),
            ] + ($split ? ['investment'=>$totals['plan_investment'],
                'total_spending'=>bcadd($expense,$totals['plan_investment'],2),
                'balance_after_investment'=>bcsub($surplus,$totals['plan_investment'],2)] : []),
            'note' => 'Rekap anggaran manajerial. Sharing Budget mengikuti kebijakan penyertaan biaya. Bukan realisasi jurnal, eliminasi transaksi internal atau proyeksi kas.',
        ];
        if ($draft) {
            $report['draft_notice'] = 'Mencakup seluruh rincian anggaran yang tersimpan (termasuk draf); bukan dokumen resmi. '.
                $unapproved.' rincian belum disetujui secara independen; '.$unapprovedPools.' pool belum disetujui secara independen; '.
                $invalidSchedules.' jadwal bulanan tidak valid. Persetujuan unit belum divalidasi untuk ekspor draf.'.
                ($budgets->isEmpty() ? ' Belum ada rincian anggaran.' : '').
                ($budgetRevisionPending || $poolRevisions->isNotEmpty() ? ' Revisi masih menunggu: gunakan baseline anggaran/alokasi yang tersimpan, bukan usulan revisi.' : '').
                ($disputeOpen ? ' Sengketa sharing masih terbuka.' : '').
                ($conflictOpen ? ' Konflik narasi masih terbuka.' : '').
                ($closingPending ? ' Pengajuan closing masih berjalan.' : '');
            $report['note'] .= ' '.$report['draft_notice'];
        }
        $narratives = app(VerifiedBookNarratives::class)->capture($cycle,$units,$syntheses,$lock);
        $included = array_column($narratives['rows'],'synthesis_id');
        $data = [
            'document_kind'=>'planning', 'reporting_schema_version'=>13,
            'organization_name'=>$org->name, 'brand_name'=>$org->brand_name ?: $org->name,
            'cycle_name'=>$cycle->name, 'organization_id'=>$org->id, 'cycle_id'=>$cycle->id,
            'currency'=>$org->currency, 'brand_color'=>$org->primary_color,
            'units'=>$units->map->only(['id','code','name','active'])->values()->all(),
            'financial_report'=>$report,
            'budgets'=>$budgets->map(function ($line) use ($draft) {
                $row = $line->only(['unit_id','account_code','category','name','amount','period_amounts']);
                $row['detail'] = BudgetDetail::effective($line->metadata, $line->amount);
                if (array_key_exists(BudgetActivityPlan::KEY,$line->metadata ?? [])) {
                    $row[BudgetActivityPlan::KEY] = $line->metadata[BudgetActivityPlan::KEY];
                }
                if ($draft) {
                    $row['approval_status'] = $line->status === 'approved' && $line->approved_by && $line->created_by &&
                        !$line->isMaker((int)$line->approved_by) ? 'Disetujui' : 'Belum disetujui';
                }
                return $row;
            })->all(),
            'shared_pools'=>$pools->map(function ($pool) use ($draft) {
                $row = $pool->only(['code','name','amount','allocations','method','version']);
                if ($draft) $row['approval_status'] = $pool->status === 'approved' && $pool->approved_by && $pool->created_by &&
                    (int)$pool->approved_by !== (int)$pool->created_by ? 'Disetujui pusat' : 'Belum disetujui';
                return $row;
            })->values()->all(),
            'syntheses'=>$syntheses->whereIn('id',$included)->map->only(['instance_id','content','version','verified_at'])->values()->all(),
            'verified_narratives'=>$narratives,
        ];
        $data['financial_report']['catalog'] = app(PlanningFinancialCatalog::class)->build($data);
        $data['financial_report']['note'] .= ' Rekap komponen mengikuti kategori yang dikonfigurasi; beban langsung tidak ditambah alokasi sharing dua kali. '.
            'Rasio menggunakan beban rencana dan pendapatan anggaran; pembagi nol ditampilkan kosong. '.
            'Unit tanpa rincian dan alokasi tidak muncul dalam katalog komponen. '.
            ($split ? 'Investasi dipisahkan sesuai kategori yang dikonfirmasi. Sharing Budget diasumsikan biaya, bukan investasi. Surplus rencana sebelum investasi bukan laba akuntansi terverifikasi; selisih setelah investasi bukan saldo kas. ' :
                'Investasi belum dipisahkan dari biaya; rasio ini bukan CIR operasional. ').
            'Rekap tahun berjalan tidak mencakup penyusutan yang belum dianggarkan atau realisasi jurnal.';
        $history = app(HistoricalBudgetComparison::class)->build($cycle,$data);
        $data['financial_report']['historical'] = $history['tables'];
        $data['financial_report']['historical_fingerprints'] = $history['fingerprints'];
        $data['financial_report']['note'] .= ' '.$history['note'];
        $cash = app(PlanningCashProjection::class)->build($cycle,$data);
        $data['financial_report']['cash_projection'] = $cash;
        $data['financial_report']['program_timeline'] = app(ProgramTimeline::class)->build($cycle,$data + ['is_draft'=>$draft]);
        // Include approval identities and revision-sensitive source attributes even when totals are unchanged.
        $data['planning_source_hash'] = hash('sha256', json_encode([
            $data, $cycle->getAttributes(), $budgets->map->getAttributes()->all(),
            $pools->map->getAttributes()->all(), $units->map->getAttributes()->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $data;
    }
}
