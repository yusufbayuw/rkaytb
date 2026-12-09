<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, Cycle, SharedPool, SharedPoolRevision};
use App\Support\RkaDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Optional, budget-based cash scenario. Never treat accounting surplus as cash. */
class PlanningCashProjection
{
    public const KEY = 'cash_projection';

    public const FLOW_TYPES = [
        'sharing'=>['Pembayaran sharing terpisah','out'],
        'receivable'=>['Penerimaan piutang awal','in'],
        'payable'=>['Pembayaran utang awal','out'],
        'financing_in'=>['Penerimaan pembiayaan','in'],
        'financing_out'=>['Pembayaran pembiayaan','out'],
        'other_in'=>['Penerimaan lain di luar anggaran','in'],
        'other_out'=>['Pembayaran lain di luar anggaran','out'],
    ];
    public const MAX_FLOWS = 60;


    public function __construct(private TenantAccess $access, private AuditTrail $audit) {}

    public function save(Cycle $cycle, int $actor, bool $confirmed, string $opening, string $reference, string $noncash,
        array $flows = [], bool $sharingInternal = false, string $sharingReference = ''): void
    {
        $this->access->requireRole($cycle->organization_id,$actor,['owner','admin','finance']);
        DB::transaction(function () use ($cycle,$actor,$confirmed,$opening,$reference,$noncash,$flows,$sharingInternal,$sharingReference) {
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
                if (!is_array($profile) || !is_bool($profile['sharing_already_in_expense'] ?? null)) {
                    throw ValidationException::withMessages(['cashProjection'=>'Simpan klasifikasi anggaran terlebih dahulu.']);
                }
                app(BudgetSummaryService::class)->validateProfile($profile);
                $codes = array_values(array_unique(array_filter(array_map('trim',preg_split('/[,;\r\n]+/',$noncash)),
                    fn ($value) => $value !== '')));
                sort($codes,SORT_STRING);
                $config = [
                    'opening_balance'=>trim($opening),'reference'=>trim($reference),'noncash_categories'=>$codes,
                    'confirmed'=>true,'additional_flows'=>$flows,
                ];
                if ($sharingInternal) {
                    $config['sharing_internal'] = true;
                    $config['sharing_reference'] = trim($sharingReference);
                    $config['sharing_basis'] = $this->sharingTotal($cycle);
                }
                $settings[self::KEY] = $this->validate($config,$profile,$cycle);
                // A partial settlement must never silently omit the remaining sharing obligation.
                if ($sharingInternal || $this->hasSharingFlows($settings[self::KEY])) {
                    $error = $this->sharingError($settings[self::KEY],$profile,$this->sharingTotal($cycle));
                    if ($error) throw ValidationException::withMessages(['cashProjection'=>$error]);
                }
            }
            // MySQL may reorder JSON object keys on write; do not invalidate an unchanged review.
            $digest = fn ($value) => BookPublishingService::snapshotHash([
                'document_kind'=>'planning','reporting_schema_version'=>11,'cash_projection'=>$value,
            ]);
            if ($digest($settings[self::KEY] ?? null) === $digest(($cycle->settings ?? [])[self::KEY] ?? null)) return;
            $cycle->update(['settings'=>$settings]);
            $this->audit->record($cycle->organization_id,$actor,'cash_projection.updated','cycle',$cycle->id,
                ['enabled'=>$confirmed,'assumptions'=>$settings[self::KEY] ?? null]);
        },3);
    }

    private function validate(array $config,array $profile,Cycle $cycle): array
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
        $normalized = [
            'opening_balance'=>RkaDecimal::input($config['opening_balance'],'cashOpeningBalance'),
            'reference'=>trim($reference),'noncash_categories'=>$codes,'confirmed'=>true,
        ];
        $flows = $config['additional_flows'] ?? [];
        if (!is_array($flows) || !array_is_list($flows) || count($flows)>self::MAX_FLOWS) {
            throw ValidationException::withMessages(['cashProjection'=>'Maksimal '.self::MAX_FLOWS.' rincian arus kas tambahan per siklus.']);
        }
        $months = BudgetPeriodPlan::months($cycle);
        $seen = [];
        foreach ($flows as $row) {
            if (!is_array($row) || !is_string($row['type'] ?? null) || !isset(self::FLOW_TYPES[$row['type']]) ||
                !is_string($row['month'] ?? null) || !isset($months[$row['month']]) ||
                !is_string($row['reference'] ?? null) || trim($row['reference']) === '' ||
                mb_strlen($row['reference'])>180 || !is_string($row['amount'] ?? null)) {
                throw ValidationException::withMessages(['cashProjection'=>'Isi jenis, bulan, nominal dan referensi setiap arus tambahan dengan benar.']);
            }
            $reference = trim($row['reference']);
            $amount = RkaDecimal::input($row['amount'],'cashProjection');
            if (bccomp($amount,'0',2)<=0) throw ValidationException::withMessages(['cashProjection'=>'Nominal arus tambahan harus lebih besar dari nol.']);
            $key = json_encode([$row['type'],$row['month'],mb_strtolower($reference)],JSON_THROW_ON_ERROR);
            if (isset($seen[$key])) throw ValidationException::withMessages(['cashProjection'=>'Jenis, bulan dan referensi arus tambahan tidak boleh duplikat.']);
            $seen[$key] = true;
            $normalized['additional_flows'][] = [
                'type'=>$row['type'],'month'=>$row['month'],'amount'=>$amount,'reference'=>$reference,
            ];
        }
        if (!empty($normalized['additional_flows'])) {
            usort($normalized['additional_flows'],fn ($a,$b) =>
                [$a['month'],$a['type'],$a['reference']] <=> [$b['month'],$b['type'],$b['reference']]);
        }
        if (array_key_exists('sharing_internal',$config)) {
            if ($config['sharing_internal'] !== true || !is_string($config['sharing_reference'] ?? null) ||
                trim($config['sharing_reference']) === '' || mb_strlen($config['sharing_reference'])>180 ||
                !is_string($config['sharing_basis'] ?? null)) {
                throw ValidationException::withMessages(['cashProjection'=>'Isi dasar sharing tanpa pembayaran kas tambahan.']);
            }
            $normalized += ['sharing_internal'=>true,'sharing_reference'=>trim($config['sharing_reference']),
                'sharing_basis'=>RkaDecimal::input($config['sharing_basis'],'cashProjection')];
        }
        return $normalized;
    }

    /** Reuse the same baseline pool set as planning draft capture. */
    private function sharingTotal(Cycle $cycle): string
    {
        $pending = SharedPoolRevision::forCycle($cycle)->where('status','pending')->get()->keyBy('pool_id');
        $total = '0.00';
        foreach (SharedPool::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)->get() as $pool) {
            $pool = $pending->get($pool->id)?->baselinePool() ?? $pool;
            $total = bcadd($total,RkaDecimal::input($pool->amount,'cashProjection'),2);
        }
        return $total;
    }

    private function hasSharingFlows(array $config): bool
    {
        return collect($config['additional_flows'] ?? [])->contains('type','sharing');
    }

    private function sharingError(array $config,array $profile,string $total): ?string
    {
        $scheduled = '0.00';
        foreach ($config['additional_flows'] ?? [] as $row) {
            if ($row['type'] === 'sharing') $scheduled = bcadd($scheduled,$row['amount'],2);
        }
        $internal = ($config['sharing_internal'] ?? false) === true;
        if ($profile['sharing_already_in_expense'] || bccomp($total,'0',2)===0) {
            return $internal || bccomp($scheduled,'0',2)!==0
                ? 'Sharing sudah tercakup dalam biaya atau bernilai nol; hapus perlakuan sharing tambahan.' : null;
        }
        if ($internal) {
            if (bccomp($scheduled,'0',2)!==0) return 'Sharing tanpa kas tambahan tidak boleh sekaligus dijadwalkan sebagai pembayaran tambahan.';
            return bccomp($config['sharing_basis'],$total,2)!==0
                ? 'Total Sharing Budget berubah; konfirmasikan kembali perlakuan kas sharing.' : null;
        }
        if (bccomp($scheduled,'0',2)===0) return 'Sharing Budget terpisah belum memiliki jadwal pembayaran kas; saldo kas tidak dihitung.';
        return bccomp($scheduled,$total,2)!==0
            ? 'Total jadwal pembayaran Sharing Budget harus sama dengan total sharing terpisah ('.RkaDecimal::display($total).').' : null;
    }

    public function build(Cycle $cycle,array $source): array
    {
        $raw = ($cycle->settings ?? [])[self::KEY] ?? null;
        $unavailable = fn ($message) => ['status'=>'unavailable','message'=>$message,'tables'=>[]];
        if ($raw === null) return ['status'=>'not_configured','message'=>'Asumsi proyeksi kas belum dikonfirmasi.','tables'=>[]];
        $report = $source['financial_report'];
        $profile = $report['profile'];
        if (!is_array($raw)) return $unavailable('Pengaturan proyeksi kas tidak valid.');
        try { $config = $this->validate($raw,$profile,$cycle); }
        catch (ValidationException $e) { return $unavailable(collect($e->errors())->flatten()->first()); }
        if (!BudgetSummaryService::separatesInvestment($profile)) {
            return $unavailable('Konfirmasikan pemisahan kategori investasi sebelum menghitung proyeksi kas.');
        }
        if ($error = $this->sharingError($config,$profile,$report['consolidated']['sharing'])) return $unavailable($error);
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
        $extra = array_fill_keys($months,['in'=>'0.00','out'=>'0.00']);
        $extraRows = [];
        foreach ($config['additional_flows'] ?? [] as $flow) {
            [$label,$direction] = self::FLOW_TYPES[$flow['type']];
            $extra[$flow['month']][$direction] = bcadd($extra[$flow['month']][$direction],$flow['amount'],2);
            $extraRows[] = [$flow['month'],$label,$flow['reference'],$flow['amount']];
        }
        $extended = (bool)$extraRows;
        $balance = $config['opening_balance'];
        $rows = $composition = [];
        $deficit = 0;
        $sums = ['income'=>'0.00','expense'=>'0.00','investment'=>'0.00'];
        $extraSums = ['in'=>'0.00','out'=>'0.00'];
        foreach ($monthly as $month=>$row) {
            $incoming = bcadd($row['income'],$extra[$month]['in'],2);
            $outgoing = bcadd(bcadd($row['expense'],$row['investment'],2),$extra[$month]['out'],2);
            $net = bcsub($incoming,$outgoing,2);
            $end = bcadd($balance,$net,2);
            if (bccomp($end,'0',2)<0) $deficit++;
            $rows[] = $extended ? [$month,$balance,$incoming,$outgoing,$net,$end]
                : [$month,$balance,$row['income'],$row['expense'],$row['investment'],$end];
            if ($extended) $composition[] = [$month,$row['income'],$row['expense'],$row['investment'],$extra[$month]['in'],$extra[$month]['out']];
            $balance = $end;
            foreach ($sums as $kind=>$value) $sums[$kind] = bcadd($value,$row[$kind],2);
            foreach ($extraSums as $direction=>$value) $extraSums[$direction] = bcadd($value,$extra[$month][$direction],2);
        }
        if ($sums !== $annual) return $unavailable('Alokasi bulanan tidak sama dengan total arus kas anggaran.');
        $incoming = bcadd($annual['income'],$extraSums['in'],2);
        $outgoing = bcadd(bcadd($annual['expense'],$annual['investment'],2),$extraSums['out'],2);
        $rows[] = $extended ? ['Total periode',$config['opening_balance'],$incoming,$outgoing,bcsub($incoming,$outgoing,2),$balance]
            : ['Total periode',$config['opening_balance'],$annual['income'],$annual['expense'],$annual['investment'],$balance];
        if ($extended) $composition[] = ['Total periode',$annual['income'],$annual['expense'],$annual['investment'],$extraSums['in'],$extraSums['out']];
        $note = 'Skenario kas berbasis anggaran, bukan saldo bank atau laporan arus kas akuntansi. Keuangan mengonfirmasi waktu kas mengikuti jadwal bulanan. '.
            ($extended ? 'Arus tambahan hanya yang secara eksplisit dimasukkan dan dikonfirmasi belum tercakup dalam anggaran. ' :
                'Tanpa menambahkan piutang/utang awal, pembiayaan, atau arus lain yang belum tercatat. ').
            'Sharing tidak ditambahkan dua kali. Arus yang tidak tercatat belum diperhitungkan.';
        return [
            'status'=>'available','message'=>$note,
            'assumptions'=>$config,'closing_balance'=>$balance,'deficit_months'=>$deficit,
            'tables'=>[
                ['title'=>'Proyeksi kas bulanan berbasis anggaran','sheet'=>'Proyeksi Kas',
                    'headers'=>$extended ? ['Bulan','Saldo awal','Total penerimaan','Total pembayaran','Arus bersih','Saldo akhir']
                        : ['Bulan','Saldo awal','Penerimaan','Pembayaran biaya','Pembayaran investasi','Saldo akhir'],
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
                        ...($extended ? [
                            ['Kas masuk tambahan',RkaDecimal::display($extraSums['in'])],
                            ['Kas keluar tambahan',RkaDecimal::display($extraSums['out'])],
                        ] : []),
                        ...(!empty($config['sharing_internal']) ? [
                            ['Sharing tanpa tambahan kas',RkaDecimal::display($config['sharing_basis'])],
                            ['Dasar perlakuan sharing',$config['sharing_reference']],
                        ] : []),
                    ],'money_columns'=>[],'decimal_columns'=>[],'subtotal_rows'=>[]],
                ...($extended ? [
                    ['title'=>'Komponen arus kas bulanan','sheet'=>'Komponen Kas',
                        'headers'=>['Bulan','Penerimaan anggaran','Pembayaran biaya','Pembayaran investasi','Masuk tambahan','Keluar tambahan'],
                        'rows'=>$composition,'money_columns'=>[1,2,3,4,5],'decimal_columns'=>[],'subtotal_rows'=>[count($composition)-1]],
                    ['title'=>'Rincian arus kas di luar anggaran langsung','sheet'=>'Arus Tambahan',
                        'headers'=>['Bulan','Jenis','Referensi','Nominal'],
                        'rows'=>$extraRows,'money_columns'=>[3],'decimal_columns'=>[],'subtotal_rows'=>[]],
                ] : []),
            ],
        ];
    }
}
