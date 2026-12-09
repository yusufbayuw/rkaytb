<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\Cycle;
use App\Support\RkaDecimal;
use Illuminate\Validation\ValidationException;

/** Optional month allocations on the existing budget line; no separate activity records. */
class BudgetPeriodPlan
{
    public static function months(Cycle $cycle): array
    {
        $month = $cycle->starts_on->copy()->startOfMonth();
        $end = $cycle->ends_on->copy()->startOfMonth();
        $months = [];
        while ($month->lte($end)) {
            if (count($months) === 24) return [];
            $months[$month->format('Y-m')] = $month->locale('id')->translatedFormat('M Y');
            $month->addMonth();
        }
        return $months;
    }

    public static function normalize(Cycle $cycle, ?array $inputs, string $amount): ?array
    {
        if (!$inputs) return null;
        $months = self::months($cycle);
        $values = [];
        $sum = '0.00';
        $hasValue = false;
        foreach ($inputs as $key => $value) {
            $period = (string) $key;
            // Support existing month-number keys only when the entire cycle is in one calendar year.
            if ($cycle->starts_on->year === $cycle->ends_on->year && preg_match('/^(?:[1-9]|1[0-2])$/D', $period)) {
                $period = sprintf('%04d-%02d', $cycle->starts_on->year, (int) $period);
            }
            if (!array_key_exists($period, $months) || array_key_exists($period, $values) ||
                (!is_string($value) && !is_int($value) && !is_float($value) && $value !== null)) {
                throw ValidationException::withMessages(['linePeriods' => 'Bulan rencana tidak valid atau duplikat.']);
            }
            $blank = $value === null || trim((string) $value) === '';
            $hasValue = $hasValue || !$blank;
            $values[$period] = $blank ? '0.00' : RkaDecimal::input($value, 'linePeriods');
            $sum = bcadd($sum, $values[$period], 2);
        }
        if (!$hasValue) return null;
        if (bccomp($sum, RkaDecimal::input($amount, 'linePeriods'), 2) !== 0) {
            throw ValidationException::withMessages(['linePeriods' => 'Total rencana bulanan harus sama dengan nominal anggaran.']);
        }
        // Omitted months are zero only when the explicit allocation fully accounts for the line total.
        return array_replace(array_fill_keys(array_keys($months), '0.00'), $values);
    }

    public static function read(Cycle $cycle, mixed $inputs, string $amount): ?array
    {
        if (!is_array($inputs)) return null;
        try {
            return self::normalize($cycle, $inputs, $amount);
        } catch (ValidationException) {
            // Historical data is never silently repaired or assumed to be a complete plan.
            return null;
        }
    }

    public static function hasSchedule(mixed $periods): bool
    {
        return $periods !== null && $periods !== [];
    }

    /** Derive the proposed annual total from the explicitly edited schedule. */
    public static function revision(Cycle $cycle, mixed $inputs): array
    {
        if (!is_array($inputs) || !$inputs || count($inputs) > 24) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Isi rencana bulanan yang diusulkan.']);
        }
        $total = '0.00';
        foreach ($inputs as $value) {
            if (!is_string($value) && !is_int($value) && !is_float($value) && $value !== null) {
                throw ValidationException::withMessages(['budgetSimulation' => 'Nominal rencana bulanan tidak valid.']);
            }
            if ($value !== null && trim((string) $value) !== '') {
                $total = bcadd($total, RkaDecimal::input($value, 'budgetSimulation'), 2);
            }
        }
        try {
            $plan = self::normalize($cycle, $inputs, $total);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Periksa bulan dan nominal rencana yang diusulkan.']);
        }
        if ($plan === null) {
            throw ValidationException::withMessages(['budgetSimulation' => 'Isi rencana yang diusulkan; gunakan angka 0 untuk alokasi nol.']);
        }
        return ['amount' => $total, 'periods' => $plan];
    }

    /** Aggregate only the approved, mapped lines already loaded by reconciliation. */
    public static function summarize(Cycle $cycle, iterable $budgets, array $units, array $profile): array
    {
        $plans = [];
        foreach ($units as $key => $unit) {
            $plans[$key] = [
                'counts' => ['income' => 0, 'expense' => 0],
                'missing' => ['income' => 0, 'expense' => 0],
                'months' => [],
                'sharing_unscheduled' => !($profile['sharing_already_in_expense'] ?? false)
                    && bccomp($unit['plan_sharing'], '0', 2) !== 0,
            ];
        }
        foreach ($budgets as $budget) {
            $key = $budget->unit_id ?? 'unassigned';
            if ($budget->status !== 'approved' || !isset($plans[$key])) continue;
            // Expense monitoring compares the P&L budget, not purchases of capital assets.
            if (BudgetSummaryService::isInvestment($profile,$budget->category)) continue;
            $kind = in_array($budget->category, $profile['income_categories'], true) ? 'income'
                : (in_array($budget->category, $profile['expense_categories'], true) ? 'expense' : null);
            if ($kind === null) continue;
            $periods = self::read($cycle, $budget->period_amounts, $budget->amount);
            if ($periods === null && bccomp($budget->amount, '0', 2) === 0) continue;
            $plans[$key]['counts'][$kind]++;
            if ($periods === null) {
                $plans[$key]['missing'][$kind]++;
                continue;
            }
            foreach ($periods as $period => $amount) {
                $plans[$key]['months'][$period] ??= [
                    'income' => '0.00', 'expense' => '0.00', 'activity_count' => 0, 'activities' => [],
                ];
                $row = &$plans[$key]['months'][$period];
                $row[$kind] = bcadd($row[$kind], $amount, 2);
                if ($kind === 'expense' && bccomp($amount, '0', 2) > 0) {
                    $row['activity_count']++;
                    if (count($row['activities']) < 5) {
                        $row['activities'][] = ['name' => $budget->name, 'amount' => $amount];
                    }
                }
                unset($row);
            }
        }
        foreach ($plans as &$plan) {
            foreach (['income', 'expense'] as $kind) {
                $complete = $plan['counts'][$kind] > 0 && $plan['missing'][$kind] === 0
                    && ($kind !== 'expense' || !$plan['sharing_unscheduled']);
                foreach ($plan['months'] as &$month) {
                    if (!$complete) $month[$kind] = null;
                }
                unset($month);
            }
            ksort($plan['months']);
        }
        unset($plan);
        return array_values($plans);
    }

}
