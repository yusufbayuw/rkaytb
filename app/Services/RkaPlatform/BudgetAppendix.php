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
        $scopes = [];
        foreach ($groups as $unitKey => $categories) {
            foreach ($categories as $category => $groupRows) {
                $start = count($rows);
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
                                ($d['calculation'] ?? 'Nominal langsung').(!empty($snapshot['is_draft']) ? ' · '.($b['approval_status'] ?? 'Belum disetujui') : ''),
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
                for ($i = $start; $i < count($rows); $i++) $scopes[$i] = [$unitKey, $category];
            }
        }
        return [
            'headers' => ['Unit', 'Kategori', 'Kelompok', 'Subkelompok', 'Jenis baris', 'Akun',
                'Uraian', 'Satuan', 'Volume', 'Harga satuan', 'Nominal', !empty($snapshot['is_draft']) ? 'Perhitungan / persetujuan' : 'Perhitungan', 'Status rencana', ...$months],
            'rows' => $rows, 'scopes'=>$scopes, 'money_columns' => [10, ...array_keys(array_fill(13, count($months), true))],
        ];
    }

    /** Same appendix projection as Excel, split into readable financial and month tables. */
    public function printGroups(array $snapshot): array
    {
        $table = $this->table($snapshot);
        if (!$table || !$table['rows']) return [];
        $groups = [];
        $unitCodes = array_column($snapshot['units'] ?? [], 'code', 'id');
        foreach ($table['rows'] as $i => $row) {
            $key = json_encode($table['scopes'][$i], JSON_THROW_ON_ERROR);
            $code = $unitCodes[$table['scopes'][$i][0]] ?? '';
            $groups[$key]['title'] = ($code !== '' ? $code.' · ' : '').$row[0].' — '.$row[1];
            $groups[$key]['rows'][] = [$i + 1, $row];
        }
        $result = [];
        foreach ($groups as $group) {
            $tables = [[
                'title' => 'Rincian dan subtotal anggaran',
                'headers' => ['No.','Kelompok / subkelompok','Akun','Uraian','Satuan','Volume','Harga satuan','Nominal',!empty($snapshot['is_draft']) ? 'Perhitungan / persetujuan' : 'Perhitungan'],
                'rows' => array_map(fn ($item) => [
                    $item[0], implode(' / ', array_filter([$item[1][2], $item[1][3]], fn ($v) => $v !== '')),
                    $item[1][5], $item[1][6], $item[1][7], $item[1][8], $item[1][9], $item[1][10], $item[1][11],
                ], $group['rows']),
                'subtotal_rows' => array_keys(array_filter($group['rows'], fn ($item) => $item[1][4] !== 'Rincian')),
                'money_columns' => [7], 'decimal_columns' => [5=>4,6=>4],
                'widths' => [4,14,8,23,6,9,12,15,9],
            ]];
            $months = array_slice($table['headers'], 13);
            foreach (array_chunk($months, 4, true) as $chunk) {
                $columns = array_map(fn ($i) => $i+13, array_keys($chunk));
                $count = count($columns);
                $tables[] = [
                    'title' => 'Rencana bulanan · '.reset($chunk).' s.d. '.end($chunk),
                    'headers' => ['No.','Uraian','Status rencana', ...array_values($chunk)],
                    'rows' => array_map(fn ($item) => [$item[0], $item[1][6], $item[1][12],
                        ...array_map(fn ($col) => $item[1][$col], $columns)], $group['rows']),
                    'subtotal_rows' => $tables[0]['subtotal_rows'],
                    'money_columns' => range(3, 2+$count),
                    'widths' => [4,20,10,...array_fill(0, $count, 66/$count)],
                ];
            }
            $result[] = ['title'=>$group['title'], 'tables'=>$tables];
        }
        return $result;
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
