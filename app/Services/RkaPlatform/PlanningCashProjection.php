<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, Cycle};
use App\Support\RkaDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Optional, budget-based cash scenario. Never treat accounting surplus as cash. */
class PlanningCashProjection
{
    public const KEY = 'cash_projection';

    public function __construct(private TenantAccess $access, private AuditTrail $audit) {}

    public function save(Cycle $cycle, int $actor, bool $confirmed, string $opening, string $reference, string $noncash): void
    {
        $this->access->requireRole($cycle->organization_id,$actor,['owner','admin','finance']);
        DB::transaction(function () use ($cycle,$actor,$confirmed,$opening,$reference,$noncash) {
            $cycle = Cycle::where('organization_id',$cycle->organization_id)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            $this->access->requireRole($cycle->organization_id,$actor,['owner','admin','finance']);
            if ($cycle->status !== 'draft' || ApprovalRequest::where('organization_id',$cycle->organization_id)
                ->where('subject_type','cycle')->where('subject_id',$cycle->id)->where('status','pending')->exists()) {
                throw ValidationException::withMessages(['cashProjection'=>'Asumsi kas hanya dapat diubah pada siklus terbuka tanpa pengajuan closing.']);
            }
            $settings = $cycle->settings ?? [];
            if (!$confirmed) {
                unset($settings[self::KEY]);
            } else {
                $profile = BudgetSummaryService::profileFor($cycle);
                if (!is_array($profile)) {
                    throw ValidationException::withMessages(['cashProjection'=>'Simpan klasifikasi anggaran terlebih dahulu.']);
                }
                app(BudgetSummaryService::class)->validateProfile($profile);
                $codes = array_values(array_unique(array_filter(array_map('trim',preg_split('/[,;\r\n]+/',$noncash)),
                    fn ($value) => $value !== '')));
                sort($codes,SORT_STRING);
                $settings[self::KEY] = $this->validate([
                    'opening_balance'=>trim($opening),'reference'=>trim($reference),'noncash_categories'=>$codes,
                    'confirmed'=>true,
                ],$profile);
            }
            if ($settings === ($cycle->settings ?? [])) return;
            $cycle->update(['settings'=>$settings]);
            $this->audit->record($cycle->organization_id,$actor,'cash_projection.updated','cycle',$cycle->id,
                ['enabled'=>$confirmed,'assumptions'=>$settings[self::KEY] ?? null]);
        },3);
    }

    private function validate(array $config,array $profile): array
    {
        $reference = $config['reference'] ?? null;
        $codes = $config['noncash_categories'] ?? null;
        if (($config['confirmed'] ?? null) !== true || !is_string($reference) ||
            trim($reference) === '' || mb_strlen($reference)>180 || !is_array($codes) ||
            !array_is_list($codes) || count($codes)>200) {
            throw ValidationException::withMessages(['cashProjection'=>'Isi referensi saldo awal dan konfirmasi dasar waktu kas.']);
        }
        foreach ($codes as $code) {
            if (!is_string($code) || !in_array($code,[...$profile['income_categories'],...$profile['expense_categories']],true)) {
                throw ValidationException::withMessages(['cashProjection'=>'Kode nonkas harus termasuk kategori anggaran yang berlaku.']);
            }
        }
        if (!is_string($config['opening_balance'] ?? null)) {
            throw ValidationException::withMessages(['cashOpeningBalance'=>'Isi saldo awal kas, termasuk angka 0 jika memang nol.']);
        }
        $codes = array_values(array_unique($codes));
        sort($codes,SORT_STRING);
        return [
            'opening_balance'=>RkaDecimal::input($config['opening_balance'],'cashOpeningBalance'),
            'reference'=>trim($reference),'noncash_categories'=>$codes,'confirmed'=>true,
        ];
    }

    public function build(Cycle $cycle,array $source): array
    {
        $raw = ($cycle->settings ?? [])[self::KEY] ?? null;
        $unavailable = fn ($message) => ['status'=>'unavailable','message'=>$message,'tables'=>[]];
        if ($raw === null) return ['status'=>'not_configured','message'=>'Asumsi proyeksi kas belum dikonfirmasi.','tables'=>[]];
        $report = $source['financial_report'];
        $profile = $report['profile'];
        if (!is_array($raw)) return $unavailable('Pengaturan proyeksi kas tidak valid.');
        try { $config = $this->validate($raw,$profile); }
        catch (ValidationException $e) { return $unavailable(collect($e->errors())->flatten()->first()); }
        if (!BudgetSummaryService::separatesInvestment($profile)) {
            return $unavailable('Konfirmasikan pemisahan kategori investasi sebelum menghitung proyeksi kas.');
        }
        if (!$profile['sharing_already_in_expense'] && bccomp($report['consolidated']['sharing'],'0',2)!==0) {
            return $unavailable('Sharing Budget terpisah belum memiliki jadwal pembayaran kas; saldo kas tidak dihitung.');
        }
        $months = array_keys(BudgetPeriodPlan::months($cycle));
        if (!$months || !$source['budgets']) return $unavailable('Periode atau rincian anggaran belum tersedia.');
        $monthly = array_fill_keys($months,['income'=>'0.00','expense'=>'0.00','investment'=>'0.00']);
        $annual = ['income'=>'0.00','expense'=>'0.00','investment'=>'0.00'];
        $excluded = $annual;
        $missing = 0;
        foreach ($source['budgets'] as $line) {
            $kind = in_array($line['category'],$profile['income_categories'],true) ? 'income'
                : (BudgetSummaryService::isInvestment($profile,$line['category']) ? 'investment' : 'expense');
            $amount = RkaDecimal::input($line['amount'],'book');
            if (in_array($line['category'],$config['noncash_categories'],true)) {
                $excluded[$kind] = bcadd($excluded[$kind],$amount,2);
                continue;
            }
            $annual[$kind] = bcadd($annual[$kind],$amount,2);
            $plan = BudgetPeriodPlan::read($cycle,$line['period_amounts'] ?? null,$amount);
            if ($plan === null) {
                if (bccomp($amount,'0',2)!==0 || BudgetPeriodPlan::hasSchedule($line['period_amounts'] ?? null)) $missing++;
                continue;
            }
            foreach ($plan as $month=>$value) {
                $monthly[$month][$kind] = bcadd($monthly[$month][$kind],$value,2);
            }
        }
        if ($missing) return $unavailable($missing.' rincian kas belum memiliki alokasi bulanan lengkap/valid.');
        // Reconcile the annual cash base to all budget leaves, not to accounting surplus.
        foreach (['income'=>'income','expense'=>'direct_expense','investment'=>'investment'] as $kind=>$key) {
            if (bccomp(bcadd($annual[$kind],$excluded[$kind],2),$report['consolidated'][$key],2)!==0) {
                return $unavailable('Dasar proyeksi tidak cocok dengan rekap anggaran.');
            }
        }
        $balance = $config['opening_balance'];
        $rows = [];
        $deficit = 0;
        $sums = ['income'=>'0.00','expense'=>'0.00','investment'=>'0.00'];
        foreach ($monthly as $month=>$row) {
            $net = bcsub(bcsub($row['income'],$row['expense'],2),$row['investment'],2);
            $end = bcadd($balance,$net,2);
            if (bccomp($end,'0',2)<0) $deficit++;
            $rows[] = [$month,$balance,$row['income'],$row['expense'],$row['investment'],$end];
            $balance = $end;
            foreach ($sums as $kind=>$value) $sums[$kind] = bcadd($value,$row[$kind],2);
        }
        if ($sums !== $annual) return $unavailable('Alokasi bulanan tidak sama dengan total arus kas anggaran.');
        $rows[] = ['Total periode',$config['opening_balance'],$annual['income'],$annual['expense'],$annual['investment'],$balance];
        $note = 'Skenario kas berbasis anggaran, bukan saldo bank atau laporan arus kas akuntansi. Keuangan mengonfirmasi waktu kas mengikuti jadwal bulanan; hanya arus yang dianggarkan, tanpa menambahkan piutang/utang awal, pembiayaan, atau arus lain yang belum tercatat. Sharing tidak ditambahkan dua kali.';
        return [
            'status'=>'available','message'=>$note,
            'assumptions'=>$config,'closing_balance'=>$balance,'deficit_months'=>$deficit,
            'tables'=>[
                ['title'=>'Proyeksi kas bulanan berbasis anggaran','sheet'=>'Proyeksi Kas',
                    'headers'=>['Bulan','Saldo awal','Penerimaan','Pembayaran biaya','Pembayaran investasi','Saldo akhir'],
                    'rows'=>$rows,'money_columns'=>[1,2,3,4,5],'decimal_columns'=>[],'subtotal_rows'=>[count($rows)-1]],
                ['title'=>'Dasar dan batas proyeksi kas','sheet'=>'Dasar Proyeksi Kas','headers'=>['Keterangan','Nilai'],
                    'rows'=>[
                        ['Referensi saldo awal',$config['reference']],
                        ['Saldo awal ('.$source['currency'].')',RkaDecimal::display($config['opening_balance'])],
                        ['Kategori nonkas',$config['noncash_categories'] ? implode(', ',$config['noncash_categories']) : 'Tidak ada'],
                        ['Pendapatan nonkas dikecualikan',RkaDecimal::display($excluded['income'])],
                        ['Biaya nonkas dikecualikan',RkaDecimal::display($excluded['expense'])],
                        ['Investasi nonkas dikecualikan',RkaDecimal::display($excluded['investment'])],
                        ['Bulan dengan saldo akhir negatif',(string)$deficit],
                        ['Cakupan',$note],
                    ],'money_columns'=>[],'decimal_columns'=>[],'subtotal_rows'=>[]],
            ],
        ];
    }
}
