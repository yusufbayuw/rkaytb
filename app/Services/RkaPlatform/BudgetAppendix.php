<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\Cycle;

/** Pure projection of frozen leaf lines. Subtotals are presentation rows, never ledger entries. */
class BudgetAppendix
{
    public function table(array $snapshot): ?array
    {
        if (($snapshot['reporting_schema_version'] ?? 1) < 4) return null;
        $period = $snapshot['financial_report']['period'] ?? [];
        if (count($period) !== 2) return null;
        $cycle = new Cycle(['starts_on' => $period[0], 'ends_on' => $period[1]]);
        $months = array_keys(BudgetPeriodPlan::months($cycle));
        $names = array_column($snapshot['units'] ?? [], 'name', 'id');
        $groups = [];
        foreach ($snapshot['budgets'] ?? [] as $budget) {
            $detail = $budget['detail'] ?? [];
            $unit = $names[$budget['unit_id'] ?? ''] ?? 'Tanpa unit';
            $category = $budget['category'];
            $group = $detail['group'] ?? '';
            $subgroup = $detail['subgroup'] ?? '';
            $groups[(string) ($budget['unit_id'] ?? 'none')][$category][$group][$subgroup][] = [
                'unit' => $unit, 'budget' => $budget, 'detail' => $detail,
                'schedule' => BudgetPeriodPlan::read($cycle, $budget['period_amounts'] ?? null, (string) $budget['amount']),
            ];
        }
        $rows = [];
        foreach ($groups as $categories) {
            foreach ($categories as $category => $groupRows) {
                $categoryLeaves = [];
                foreach ($groupRows as $group => $subgroups) {
                    $groupLeaves = [];
                    foreach ($subgroups as $subgroup => $leaves) {
                        foreach ($leaves as $leaf) {
                            $b = $leaf['budget'];
                            $d = $leaf['detail'];
                            $schedule = $leaf['schedule'];
                            $rows[] = [
                                $leaf['unit'], $category, $group, $subgroup, 'Rincian',
                                $b['account_code'] ?? '', $b['name'], $d['measure'] ?? '',
                                $d['quantity'] ?? '', $d['unit_price'] ?? '', $b['amount'],
                                $d['calculation'] ?? 'Nominal langsung',
                                $schedule !== null ? 'Lengkap' :
                                    (BudgetPeriodPlan::hasSchedule($b['period_amounts'] ?? null) ? 'Tidak valid' : 'Belum tersedia'),
                                ...array_map(fn ($month) => $schedule[$month] ?? '', $months),
                            ];
                        }
                        if ($subgroup !== '') $rows[] = $this->subtotal($leaves, $category, $group, $subgroup, 'Subtotal subkelompok', $months);
                        $groupLeaves = array_merge($groupLeaves, $leaves);
                    }
                    if ($group !== '') $rows[] = $this->subtotal($groupLeaves, $category, $group, '', 'Subtotal kelompok', $months);
                    $categoryLeaves = array_merge($categoryLeaves, $groupLeaves);
                }
                $rows[] = $this->subtotal($categoryLeaves, $category, '', '', 'Subtotal kategori', $months);
            }
        }
        return [
            'headers' => ['Unit', 'Kategori', 'Kelompok', 'Subkelompok', 'Jenis baris', 'Akun',
                'Uraian', 'Satuan', 'Volume', 'Harga satuan', 'Nominal', 'Perhitungan', 'Status rencana', ...$months],
            'rows' => $rows, 'money_columns' => [10, ...array_keys(array_fill(13, count($months), true))],
        ];
    }

    private function subtotal(array $leaves, string $category, string $group, string $subgroup, string $kind, array $months): array
    {
        $total = '0.00';
        $monthly = array_fill_keys($months, '0.00');
        $complete = true;
        foreach ($leaves as $leaf) {
            $total = bcadd($total, (string) $leaf['budget']['amount'], 2);
            if ($leaf['schedule'] === null) {
                $complete = false;
                continue;
            }
            foreach ($months as $month) $monthly[$month] = bcadd($monthly[$month], $leaf['schedule'][$month], 2);
        }
        return [
            $leaves[0]['unit'], $category, $group, $subgroup, $kind, '', $kind, '', '', '', $total, '',
            $complete ? 'Lengkap' : 'Sebagian belum tersedia/valid',
            ...($complete ? array_values($monthly) : array_fill(0, count($months), '')),
        ];
    }
}
