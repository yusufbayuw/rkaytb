<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{AuditEvent, Book, Cycle};
use Illuminate\Support\Facades\DB;

/** Read frozen sources only. Never estimate historical values or infer an RKAP from a title. */
class HistoricalBudgetComparison
{
    private const METRICS = [
        'income'=>'Pendapatan', 'direct_expense'=>'Beban langsung menurut profil',
        'sharing'=>'Alokasi Sharing Budget', 'expense'=>'Beban setelah sharing menurut profil',
        'surplus'=>'Surplus menurut profil', 'excluded_income'=>'Pendapatan pengecualian',
        'surplus_without_excluded_income'=>'Surplus tanpa pengecualian',
        'investment'=>'Investasi', 'total_spending'=>'Total belanja dan investasi',
        'balance_after_investment'=>'Selisih setelah investasi',
    ];

    public function __construct(private HistoricalBudgetDetail $detail) {}

    public function build(Cycle $cycle, array $source): array
    {
        $currency = $source['currency'];
        $current = $source['financial_report'];
        $currentDetail = $this->detail->project($source);
        if ($currentDetail === null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['book'=>'Rincian pembanding tidak sesuai dengan rekap anggaran.']);
        }
        $tables = [];
        $refs = [];
        $fingerprints = [];
        $year = (int)$cycle->year;
        $currentBooks = $this->books($cycle,$currency);
        if ($currentBooks['found']) {
            $tables['history_revision'] = $this->planTable('Perbandingan versi anggaran '.$year,
                'Perbandingan Versi', $currentBooks, $current);
            $tables += $this->detail->compare('revision',(string)$year,$currentBooks,$currentDetail,
                $this->comparable($currentBooks['latest']['report'] ?? null,$current));
            $this->addRefs($refs,$fingerprints,$currentBooks,$year);
        }

        // Match the corresponding fiscal period, not a similarly named or overlapping cycle.
        // The database enforces one cycle per organization/year.
        $prior = Cycle::where('organization_id',$cycle->organization_id)->where('year',$year-1)->first();
        $samePeriod = $prior && $this->periodShape($prior) === $this->periodShape($cycle);
        if ($samePeriod) {
            $books = $this->books($prior,$currency);
            if ($books['found']) {
                $tables['history_year'] = $this->planTable('Perbandingan anggaran '.($year-1).' dengan '.$year,
                    'Anggaran Antar Tahun',$books,$current);
                $tables += $this->detail->compare('year',($year-1).' dengan '.$year,$books,$currentDetail,
                    $this->comparable($books['latest']['report'] ?? null,$current));
            }
            $this->addRefs($refs,$fingerprints,$books,$year-1);
            $closing = $this->closing($prior,$currency);
            $refs[] = [(string)($year-1),'Closing',$closing['reference'],$closing['status']];
            if ($closing['report']) {
                $fingerprints[] = $closing['fingerprint'];
                $tables['history_actual'] = $this->actualTable($closing['report'],$year-1);
                $attainment = $this->attainmentTable($closing['report'],$year-1);
                if ($attainment) $tables['history_attainment'] = $attainment;
                else $refs[] = [(string)($year-1),'Capaian manajerial','—','Dasar pagu belum sebanding; capaian tidak dihitung'];
                $actualUnits = $this->detail->actuals($closing['report'],$year-1,$attainment !== null);
                if ($actualUnits) $tables['history_actual_units'] = $actualUnits;
                else $refs[] = [(string)($year-1),'Realisasi per unit','—','Identitas unit atau rincian closing belum tersedia/terverifikasi'];
            }
        } else {
            $refs[] = [(string)($year-1),'Siklus pembanding','—','Tidak ada periode tahun sebelumnya yang sepadan'];
        }
        if ($tables || $prior) {
            $tables['history_sources'] = $this->table('Sumber historis dan keterbandingan','Sumber Historis',
                ['Tahun','Sumber','Referensi versi','Status'], $refs, []);
        }

        $note = $tables
            ? 'Historis: RKA v1 dan revisi berasal dari buku terbit (revisi bukan otomatis RKAP). Persentase perubahan memakai revisi terakhir atau v1, hanya jika profil sama dan pembagi positif. Capaian manajerial closing mencakup transaksi internal; berbeda dari konsolidasi. Unit dicocokkan menurut ID, nama mengikuti versi terbaru tersedia. Sel kosong berarti belum tersedia/tidak sebanding atau tidak ada rincian pada sumber; subtotal kategori tidak dijumlah ulang.'
            : 'Historis: belum tersedia sumber buku terbit atau periode pembanding yang sepadan.';
        return ['tables'=>$tables,'fingerprints'=>$fingerprints,'note'=>$note];
    }

    private function periodShape(Cycle $cycle): array
    {
        return [
            $cycle->starts_on->year - (int)$cycle->year, $cycle->starts_on->format('m-d'),
            $cycle->ends_on->year - (int)$cycle->year, $cycle->ends_on->format('m-d'),
        ];
    }

    private function period(Cycle $cycle): array
    {
        return [$cycle->starts_on->toDateString(),$cycle->ends_on->toDateString()];
    }

    private function books(Cycle $cycle,string $currency): array
    {
        $first = $latest = null;
        $versions = [];
        $links = [];
        // Stream: a previous book may include a large appendix. Retain at most two projections.
        foreach (Book::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)
            ->where('kind','planning')->where('status','published')->orderBy('id')->cursor() as $book) {
            $snapshot = $book->snapshot;
            $version = is_array($snapshot) ? ($snapshot['planning_version'] ?? null) : null;
            if (!is_int($version) || $version < 1) {
                $versions[0] = true;
                continue;
            }
            if (isset($versions[$version])) $versions[$version] = false;
            else $versions[$version] = true;
            $links[$version] = ['id'=>(int)$book->id,'previous'=>$snapshot['supersedes_book_id'] ?? null];
            if ($version !== 1 && $latest && $version < $latest['version']) continue;
            $report = $snapshot['financial_report'] ?? null;
            $sha = $snapshot['sha256'] ?? '';
            $valid = is_array($snapshot) && ($snapshot['document_kind'] ?? null) === 'planning' &&
                empty($snapshot['is_draft']) && $book->published_at && $book->approved_by &&
                (int)($snapshot['organization_id'] ?? 0) === (int)$cycle->organization_id &&
                (int)($snapshot['cycle_id'] ?? 0) === (int)$cycle->id &&
                ($snapshot['currency'] ?? null) === $currency && ($report['period'] ?? null) === $this->period($cycle) &&
                is_string($sha) && preg_match('/^[a-f0-9]{64}$/D',$sha) &&
                hash_equals($sha,BookPublishingService::snapshotHash($snapshot)) &&
                $this->validPlan($report);
            if ($valid) {
                $valid = AuditEvent::where('organization_id',$cycle->organization_id)->where('action','book.published')
                    ->where('subject_type','book')->where('subject_id',$book->id)->where('actor_id',$book->approved_by)
                    ->where('payload->sha256',$sha)->exists();
            }
            $entry = [
                'version'=>$version,'reference'=>'Buku #'.$book->id.' v'.$version.' · '.substr(is_string($sha) ? $sha : '',0,12),
                'fingerprint'=>$valid ? ['kind'=>'book','id'=>$book->id,'sha256'=>$sha] : null,
                'report'=>$valid ? ['profile'=>$report['profile'],'consolidated'=>$report['consolidated']] : null,
                'detail'=>$valid ? $this->detail->project($snapshot) : null,
                'status'=>$valid ? 'Terbit; hash valid' : 'Identitas, mata uang, periode, atau hash buku tidak terverifikasi',
            ];
            if ($version === 1) $first = $entry;
            if (!$latest || $version >= $latest['version']) $latest = $entry;
        }
        $found = (bool)$versions;
        $chain = true;
        ksort($links,SORT_NUMERIC);
        $expectedPrevious = null;
        foreach ($links as $link) {
            if ($link['previous'] !== $expectedPrevious) { $chain = false; break; }
            $expectedPrevious = $link['id'];
        }
        if (!$chain || in_array(false,$versions,true) || isset($versions[0]) ||
            ($latest && count($versions) !== $latest['version'])) {
            // No arbitrary choice between duplicate, missing, or invalid versions.
            $invalid = ['version'=>null,'report'=>null,'reference'=>'—','status'=>'Rantai versi tidak lengkap atau ambigu'];
            return ['found'=>$found,'first'=>$invalid,'latest'=>$invalid];
        }
        return ['found'=>$found,'first'=>$first,'latest'=>$latest];
    }

    private function validPlan(mixed $report): bool
    {
        if (!is_array($report) || !is_array($report['profile'] ?? null) || !is_array($report['consolidated'] ?? null)) return false;
        try {
            app(BudgetSummaryService::class)->validateProfile($report['profile']);
        } catch (\Illuminate\Validation\ValidationException) {
            return false;
        }
        $con = $report['consolidated'];
        if (!is_bool($report['profile']['sharing_already_in_expense'] ?? null)) return false;
        foreach (array_keys(self::METRICS) as $metric) {
            if (in_array($metric,['investment','total_spending','balance_after_investment'],true) &&
                !BudgetSummaryService::separatesInvestment($report['profile'])) continue;
            if (!$this->decimal($con[$metric] ?? null)) return false;
        }
        $expectedCost = bcadd($con['direct_expense'],$report['profile']['sharing_already_in_expense'] ? '0.00' : $con['sharing'],2);
        $surplus = bcsub($con['income'],$expectedCost,2);
        if (bccomp($expectedCost,$con['expense'],2) !== 0 ||
            bccomp($surplus,$con['surplus'],2) !== 0 ||
            bccomp(bcsub($surplus,$con['excluded_income'],2),$con['surplus_without_excluded_income'],2) !== 0) return false;
        return !BudgetSummaryService::separatesInvestment($report['profile']) ||
            (bccomp(bcadd($expectedCost,$con['investment'],2),$con['total_spending'],2) === 0 &&
                bccomp(bcsub($surplus,$con['investment'],2),$con['balance_after_investment'],2) === 0);
    }

    private function addRefs(array &$refs,array &$fingerprints,array $books,int $year): void
    {
        $first = $books['first'];
        $latest = $books['latest'];
        if (!empty($first['fingerprint'])) $fingerprints[] = $first['fingerprint'];
        if (!empty($latest['fingerprint']) && $latest['version'] !== 1) $fingerprints[] = $latest['fingerprint'];
        $refs[] = [(string)$year,'RKA versi pertama',$first['reference'] ?? '—',$first['status'] ?? 'Belum ada buku terbit'];
        $refs[] = [(string)$year,'Revisi terbit',$latest && $latest['version'] !== 1 ? $latest['reference'] : '—',
            $latest && $latest['version'] !== 1 ? $latest['status'] : 'Belum ada revisi terbit'];
        if ((!empty($first['report']) && empty($first['detail'])) ||
            (!empty($latest['report']) && empty($latest['detail']))) {
            $refs[] = [(string)$year,'Rincian per unit/kategori','—','Rincian snapshot belum tersedia atau tidak cocok dengan rekap'];
        }
    }

    private function comparable(?array $prior,array $current): bool
    {
        if (!$prior) return false;
        $normalize = static function (array $profile) {
            foreach (['income_categories','expense_categories','excluded_income_categories','investment_categories'] as $key) {
                if (isset($profile[$key])) sort($profile[$key],SORT_STRING);
            }
            $profile['excluded_income_categories'] ??= [];
            ksort($profile);
            return $profile;
        };
        return $normalize($prior['profile']) === $normalize($current['profile']);
    }

    private function planTable(string $title,string $sheet,array $books,array $current): array
    {
        $first = $books['first']['report'] ?? null;
        $latest = $books['latest']['report'] ?? null;
        $revised = ($books['latest']['version'] ?? 0) > 1;
        $same = $this->comparable($latest,$current);
        $rows = [];
        foreach (self::METRICS as $key=>$label) {
            $a = $first['consolidated'][$key] ?? '';
            $b = $revised ? ($latest['consolidated'][$key] ?? '') : '';
            $now = $current['consolidated'][$key] ?? '';
            if ($a === '' && $b === '' && $now === '') continue;
            $base = $latest['consolidated'][$key] ?? '';
            $growth = $same && $this->decimal($now) && $this->decimal($base)
                ? $this->ratio(bcsub($now,$base,2),$base) : '';
            $rows[] = [$label,$a,$b,$now,$growth];
        }
        return $this->table($title.($same ? '' : ' (persentase tidak tersedia)'),$sheet,
            ['Komponen','RKA v1','Revisi terakhir','Rencana kini','Perubahan (%)'],$rows,[1,2,3],[4=>2]);
    }

    private function closing(Cycle $cycle,string $currency): array
    {
        $invalid = fn ($reason,$ref='—') => ['report'=>null,'reference'=>$ref,'status'=>$reason];
        if ($cycle->status !== 'closed') return $invalid('Siklus belum closing atau telah dibuka kembali');
        $closing = DB::table('rka_cycle_closings')->where('organization_id',$cycle->organization_id)
            ->where('cycle_id',$cycle->id)->latest('version')->first();
        if (!$closing) return $invalid('Snapshot closing belum tersedia');
        $ref = 'Closing #'.$closing->id.' v'.$closing->version.' · '.substr($closing->report_hash,0,12);
        $report = json_decode($closing->report,true);
        $run = DB::table('rka_reconciliation_runs')->where('organization_id',$cycle->organization_id)
            ->where('cycle_id',$cycle->id)->where('id',$closing->reconciliation_id)
            ->where('status','verified')->whereNotNull('verified_by')->whereColumn('prepared_by','!=','verified_by')->first();
        $approved = DB::table('rka_approval_requests')->where('organization_id',$cycle->organization_id)
            ->where('id',$closing->approval_request_id)->where('subject_type','cycle')->where('subject_id',$cycle->id)
            ->where('action','cycle.close')->where('status','approved')->where('reconciliation_id',$closing->reconciliation_id)
            ->where('source_hash',$closing->source_hash)->exists();
        if (!is_array($report) || !$run || !$approved || $run->source_hash !== $closing->source_hash ||
            ($report['blocker_count'] ?? null) !== 0 || ($report['posted_line_count'] ?? 0) < 1 ||
            (int)($report['cycle_id'] ?? 0) !== (int)$cycle->id || ($report['currency'] ?? null) !== $currency ||
            ($report['period'] ?? null) !== $this->period($cycle) ||
            !hash_equals($closing->report_hash,hash('sha256',json_encode($report,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) ||
            json_decode($run->report,true) !== $report) return $invalid('Closing tidak dapat diverifikasi',$ref);
        foreach (['income','expense','surplus'] as $key) {
            if (!$this->decimal($report['consolidated'][$key] ?? null)) return $invalid('Nominal closing tidak valid',$ref);
        }
        return ['report'=>$report,'reference'=>$ref,'status'=>'Closing disahkan; rekonsiliasi dan hash cocok',
            'fingerprint'=>['kind'=>'closing','id'=>$closing->id,'sha256'=>$closing->report_hash,'source_hash'=>$closing->source_hash]];
    }

    private function actualTable(?array $report,int $year): array
    {
        return $this->table('Realisasi konsolidasi closing '.$year,'Realisasi Historis',
            ['Komponen','Realisasi setelah eliminasi'],array_map(
                fn ($key,$label) => [$label,$report['consolidated'][$key] ?? ''],
                ['income','expense','surplus'],['Pendapatan','Beban','Surplus']),[1]);
    }

    private function attainmentTable(array $report,int $year): ?array
    {
        $plan = $actual = array_fill_keys(['income','expense','surplus'],'0.00');
        $valid = $report && is_array($report['unit_managerial'] ?? null) && $report['unit_managerial'] &&
            BudgetSummaryService::separatesInvestment($report['profile'] ?? null) &&
            is_bool($report['profile']['sharing_already_in_expense'] ?? null) &&
            ($report['approved_exception_count'] ?? 1) === 0 && ($report['excluded_budget_minor'] ?? null) === 0;
        if ($valid) {
            foreach ($report['unit_managerial'] as $row) {
                foreach (['plan_income','plan_expense','plan_sharing','plan_surplus','income','expense','internal_income','internal_expense','actual_surplus'] as $key) {
                    if (!$this->decimal($row[$key] ?? null)) { $valid = false; break 2; }
                }
                $plan['income'] = bcadd($plan['income'],$row['plan_income'],2);
                $cost = bcadd($row['plan_expense'],$report['profile']['sharing_already_in_expense'] ? '0.00' : $row['plan_sharing'],2);
                $plan['expense'] = bcadd($plan['expense'],$cost,2);
                $plan['surplus'] = bcadd($plan['surplus'],$row['plan_surplus'],2);
                $actual['income'] = bcadd($actual['income'],bcadd($row['income'],$row['internal_income'],2),2);
                $actual['expense'] = bcadd($actual['expense'],bcadd($row['expense'],$row['internal_expense'],2),2);
                $actual['surplus'] = bcadd($actual['surplus'],$row['actual_surplus'],2);
            }
        }
        if (!$valid) return null;
        $rows = [];
        foreach (['income'=>'Pendapatan','expense'=>'Beban tanpa investasi','surplus'=>'Surplus sebelum investasi'] as $key=>$label) {
            $rows[] = [$label,$plan[$key],$actual[$key],
                bcsub($actual[$key],$plan[$key],2),$this->ratio($actual[$key],$plan[$key])];
        }
        return $this->table('Capaian manajerial '.$year.' (termasuk transaksi internal)',
            'Capaian Historis',['Komponen','Pagu closing','Realisasi','Selisih aktual-rencana','Capaian (%)'],$rows,[1,2,3],[4=>2]);
    }

    private function decimal(mixed $amount): bool
    {
        return is_string($amount) && preg_match('/^-?\d{1,30}\.\d{2}$/D',$amount) === 1;
    }

    private function ratio(string $numerator,string $denominator): string
    {
        if (bccomp($denominator,'0',2)<=0) return '';
        $value = bcdiv(bcmul($numerator,'100',2),$denominator,3);
        return bcadd($value,bccomp($value,'0',3)<0 ? '-0.005' : '0.005',2);
    }

    private function table(string $title,string $sheet,array $headers,array $rows,array $money,array $decimal=[]): array
    {
        return ['title'=>$title,'sheet'=>$sheet,'headers'=>$headers,'rows'=>$rows,'money_columns'=>$money,
            'decimal_columns'=>$decimal,'subtotal_rows'=>[]];
    }
}
