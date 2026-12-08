<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\Cycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Read-only managerial monitoring using the existing reconciliation source. */
class BudgetMonitoringService
{
    public function __construct(
        private TenantAccess $access,
        private FinancialReconciliationService $reconciliation,
    ) {}

    public function view(Cycle $cycle, int $actor): array
    {
        $this->access->requireRole($cycle->organization_id, $actor, ['owner', 'admin', 'finance']);
        $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)->firstOrFail();

        $status = 'preview';
        $notice = 'Pratinjau manajerial, belum merupakan laporan closing. Realisasi hanya mencakup jurnal posted terpetakan dari batch terverifikasi.';
        $months = [];
        $plans = [];
        $budgetAvailable = false;
        $snapshot = null;

        if ($cycle->status === 'closed') {
            $closing = DB::table('rka_cycle_closings')->where('organization_id', $cycle->organization_id)
                ->where('cycle_id', $cycle->id)->latest('version')->first();
            $snapshot = $closing ? json_decode($closing->report, true) : null;
            $verified = $closing && DB::table('rka_reconciliation_runs')
                ->where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)
                ->where('id', $closing->reconciliation_id)->where('status', 'verified')
                ->where('source_hash', $closing->source_hash)->exists();
            if (!$verified || !is_array($snapshot) || ($snapshot['blocker_count'] ?? 1) !== 0 ||
                !hash_equals($closing->report_hash, hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))) {
                return ['status' => 'unavailable', 'notice' => 'Snapshot closing yang sah belum tersedia. Monev resmi tidak ditampilkan.',
                    'currency' => null, 'blocker_count' => null, 'rows' => []];
            }
            $status = 'closed';
            $budgetAvailable = true;
            $notice = 'Angka periode menggunakan snapshot closing. Rincian bulan hanya ditampilkan bila sumber masih identik.';
        }

        try {
            $computed = $this->reconciliation->calculate($cycle, true);
        } catch (ValidationException $e) {
            if ($snapshot === null) {
                return ['status' => 'unavailable', 'notice' => 'Data sumber belum dapat dihitung. Periksa rekonsiliasi dan nominal sumber.',
                    'currency' => null, 'blocker_count' => null, 'rows' => []];
            }
            // An invalid current source must not prevent reading a valid frozen report.
            $computed = null;
        }
        if ($snapshot !== null) {
            $report = $snapshot;
            if ($computed && hash_equals($closing->source_hash, $computed['source_hash']) && $computed['report']['blocker_count'] === 0) {
                $months = $computed['monitoring']['months'];
                $plans = $computed['monitoring']['plans'];
            } else {
                $notice .= ' Sumber saat ini berubah; rincian bulanan tidak ditampilkan.';
            }
        } else {
            $report = $computed['report'];
            $months = $computed['monitoring']['months'];
            $plans = $computed['monitoring']['plans'];
            $budgetAvailable = $computed['monitoring']['budget_available'];
            $latest = DB::table('rka_reconciliation_runs')->where('organization_id', $cycle->organization_id)
                ->where('cycle_id', $cycle->id)->latest('version')->first();
            if ($latest && $latest->status === 'verified' && $latest->verified_by &&
                (int) $latest->verified_by !== (int) $latest->prepared_by && $report['blocker_count'] === 0 &&
                hash_equals($latest->source_hash, $computed['source_hash'])) {
                $status = 'verified';
                $notice = 'Sumber cocok dengan rekonsiliasi terverifikasi. Periode belum closing.';
            }
        }

        $sharingIncluded = ($report['profile']['sharing_already_in_expense'] ?? false) === true;
        $split = BudgetSummaryService::separatesInvestment($report['profile'] ?? null);
        if ($split) $notice .= ' Pagu beban tidak mencakup investasi. Pagu investasi ditampilkan terpisah; realisasi investasi belum dihitung dari jurnal neraca.';
        $rows = [];
        foreach ($report['unit_managerial'] ?? [] as $index => $unit) {
            $planIncome = $budgetAvailable ? $unit['plan_income'] : null;
            $planExpense = $budgetAvailable
                ? bcadd($unit['plan_expense'], $sharingIncluded ? '0.00' : $unit['plan_sharing'], 2)
                : null;
            $income = $expense = null;
            $detail = [];
            $plan = $plans[$index] ?? null;
            $actualMonths = $months[$index] ?? [];
            $plannedMonths = $plan['months'] ?? [];
            $periods = array_unique(array_merge(array_keys($actualMonths), array_keys($plannedMonths)));
            sort($periods);
            foreach ($periods as $period) {
                $actual = $actualMonths[$period] ?? null;
                $target = $plannedMonths[$period] ?? null;
                if ($actual !== null) {
                    $income = bcadd($income ?? '0.00', $actual['income'], 2);
                    $expense = bcadd($expense ?? '0.00', $actual['expense'], 2);
                }
                $detail[] = [
                    'month' => $period,
                    'income' => $actual['income'] ?? null, 'expense' => $actual['expense'] ?? null,
                    'balance' => $actual === null ? null : bcsub($actual['income'], $actual['expense'], 2),
                    'plan_income' => $target['income'] ?? null, 'plan_expense' => $target['expense'] ?? null,
                    'variance_expense' => ($target['expense'] ?? null) !== null && $actual !== null
                        ? bcsub($target['expense'], $actual['expense'], 2) : null,
                    'activity_count' => $target['activity_count'] ?? 0, 'activities' => $target['activities'] ?? [],
                ];
            }
            // For closed periods keep the exact signed annual report, even if monthly data is unavailable.
            if ($snapshot !== null) {
                $income = bcadd($unit['income'], $unit['internal_income'], 2);
                $expense = bcadd($unit['expense'], $unit['internal_expense'], 2);
            }
            $rows[] = [
                'unit' => $unit['unit'],
                'plan_income' => $planIncome, 'plan_expense' => $planExpense,
                'actual_income' => $income, 'actual_expense' => $expense,
                'remaining' => $planExpense !== null && $expense !== null ? bcsub($planExpense, $expense, 2) : null,
                'actual_balance' => $income !== null && $expense !== null ? bcsub($income, $expense, 2) : null,
                'months' => $detail,
                'missing_period_lines' => array_sum($plan['missing'] ?? []),
                'sharing_unscheduled' => $plan['sharing_unscheduled'] ?? false,
            ] + ($split ? ['plan_investment'=>$budgetAvailable ? ($unit['plan_investment'] ?? null) : null] : []);
        }
        return ['status' => $status, 'notice' => $notice, 'currency' => $report['currency'],
            'blocker_count' => $report['blocker_count'], 'rows' => $rows, 'investment_separated'=>$split];
    }
}
