<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, BudgetLine, BudgetRevision, Cycle, NarrativeConflict, Organization, SharedPool, SharedPoolRevision, Synthesis, Unit};
use App\Support\RkaDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Planning figures only. No journals, actuals, closing, or fabricated cash projections. */
class PlanningBookReport
{
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['book' => $message]);
    }

    public function capture(Cycle $cycle, bool $lock = false): array
    {
        // Normalize persisted attributes; freshly created Eloquent models can omit DB defaults.
        $query = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id);
        $cycle = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        if ($cycle->status !== 'draft' ||
            ApprovalRequest::where('organization_id', $cycle->organization_id)
                ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)->where('status', 'pending')->exists()) {
            $this->fail('Penerbitan RKA perencanaan hanya tersedia sebelum closing.');
        }
        $profile = BudgetSummaryService::profileFor($cycle);
        if (!is_array($profile)) $this->fail('Tetapkan klasifikasi anggaran terlebih dahulu.');
        app(BudgetSummaryService::class)->validateProfile($profile);
        if (!is_bool($profile['sharing_already_in_expense'] ?? null)) {
            $this->fail('Pastikan kebijakan penyertaan Sharing Budget dalam belanja telah ditetapkan.');
        }
        if (BudgetRevision::forCycle($cycle)->where('status', 'pending')->exists() ||
            SharedPoolRevision::forCycle($cycle)->where('status', 'pending')->exists() ||
            DB::table('rka_sharing_disputes')->where('organization_id', $cycle->organization_id)
                ->where('cycle_id', $cycle->id)->where('status', 'open')->exists()) {
            $this->fail('Selesaikan revisi dan sengketa anggaran sebelum review buku.');
        }
        if (NarrativeConflict::where('organization_id', $cycle->organization_id)->where('status', 'open')
            ->whereHas('instance', fn ($q) => $q->where('cycle_id', $cycle->id))->exists()) {
            $this->fail('Selesaikan konflik narasi sebelum review buku.');
        }
        $get = fn ($query) => ($lock ? $query->lockForUpdate() : $query)->get();
        $orgQuery = Organization::whereKey($cycle->organization_id);
        $org = ($lock ? $orgQuery->lockForUpdate() : $orgQuery)->firstOrFail();
        $units = $get(Unit::where('organization_id', $cycle->organization_id)->orderBy('id'));
        $budgets = $get(BudgetLine::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)->orderBy('id'));
        $pools = $get(SharedPool::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)->orderBy('id'));
        $syntheses = $get(Synthesis::where('organization_id', $cycle->organization_id)->where('status', 'verified')
            ->whereHas('instance', fn ($q) => $q->where('cycle_id', $cycle->id))->orderBy('id'));
        if ($budgets->isEmpty()) $this->fail('Belum ada anggaran yang disetujui.');
        $empty = fn ($name) => ['unit' => $name, 'plan_income'=>'0.00', 'plan_expense'=>'0.00',
            'plan_sharing'=>'0.00', 'plan_excluded_income'=>'0.00'];
        $rows = [];
        foreach ($units as $unit) if ($unit->active) $rows[$unit->id] = $empty($unit->name);
        $rows['none'] = $empty('Tanpa unit');
        $missing = 0;
        foreach ($budgets as $line) {
            if ($line->status !== 'approved' || !$line->approved_by || !$line->created_by || $line->isMaker((int) $line->approved_by)) {
                $this->fail('Rincian #'.$line->id.' belum disetujui secara independen.');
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
                $rows[$key]['plan_expense'] = bcadd($rows[$key]['plan_expense'], $amount, 2);
            } else $this->fail('Kategori rincian #'.$line->id.' belum diklasifikasikan.');
            if (BudgetPeriodPlan::hasSchedule($line->period_amounts)) {
                if (BudgetPeriodPlan::read($cycle, $line->period_amounts, $amount) === null) {
                    $this->fail('Rencana bulanan rincian #'.$line->id.' tidak valid.');
                }
            } else $missing++;
        }
        foreach ($pools as $pool) {
            if ($pool->status !== 'approved' || !$pool->approved_by || !$pool->created_by ||
                (int) $pool->approved_by === (int) $pool->created_by || !is_array($pool->allocations) || !$pool->allocations) {
                $this->fail('Sharing Budget '.$pool->code.' belum disetujui secara independen.');
            }
            $sum = '0.00';
            foreach ($pool->allocations as $unitId => $value) {
                if (!ctype_digit((string)$unitId) || !isset($rows[(int)$unitId])) $this->fail('Penerima Sharing Budget tidak aktif atau tidak valid.');
                $value = RkaDecimal::input($value, 'book');
                $sum = bcadd($sum, $value, 2);
                $rows[(int)$unitId]['plan_sharing'] = bcadd($rows[(int)$unitId]['plan_sharing'], $value, 2);
            }
            if (bccomp($sum, RkaDecimal::input($pool->amount, 'book'), 2) !== 0) $this->fail('Total Sharing Budget tidak cocok.');
            app(SharedPoolUnitConsentService::class)->requireAll($pool, $cycle);
        }
        $totals = $empty('');
        foreach ($rows as &$row) {
            $row['plan_surplus'] = bcsub(bcsub($row['plan_income'], $row['plan_expense'], 2),
                $profile['sharing_already_in_expense'] ? '0.00' : $row['plan_sharing'], 2);
            $row['plan_surplus_without_excluded_income'] = bcsub($row['plan_surplus'], $row['plan_excluded_income'], 2);
            foreach (['plan_income','plan_expense','plan_sharing','plan_excluded_income'] as $field) {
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
            ],
            'note' => 'Rekap anggaran manajerial. Sharing Budget mengikuti kebijakan penyertaan biaya. Bukan realisasi jurnal, eliminasi transaksi internal atau proyeksi kas.',
        ];
        $data = [
            'document_kind'=>'planning', 'reporting_schema_version'=>5,
            'organization_name'=>$org->name, 'brand_name'=>$org->brand_name ?: $org->name,
            'cycle_name'=>$cycle->name, 'organization_id'=>$org->id, 'cycle_id'=>$cycle->id,
            'currency'=>$org->currency, 'brand_color'=>$org->primary_color,
            'units'=>$units->map->only(['id','code','name'])->values()->all(),
            'financial_report'=>$report,
            'budgets'=>$budgets->map(function ($line) {
                $row = $line->only(['unit_id','account_code','category','name','amount','period_amounts']);
                $row['detail'] = BudgetDetail::effective($line->metadata, $line->amount);
                return $row;
            })->all(),
            'shared_pools'=>$pools->map->only(['code','name','amount','allocations','method','version'])->values()->all(),
            'syntheses'=>$syntheses->map->only(['instance_id','content','version','verified_at'])->values()->all(),
        ];
        // Include approval identities and revision-sensitive source attributes even when totals are unchanged.
        $data['planning_source_hash'] = hash('sha256', json_encode([
            $data, $cycle->getAttributes(), $budgets->map->getAttributes()->all(),
            $pools->map->getAttributes()->all(), $units->map->getAttributes()->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return $data;
    }
}
