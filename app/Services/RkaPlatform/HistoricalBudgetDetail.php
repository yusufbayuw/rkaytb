<?php

namespace App\Services\RkaPlatform;

/** Compact projections from frozen leaf amounts. Never join past data by display name. */
class HistoricalBudgetDetail
{
    private const METRICS = [
        'income'=>'Pendapatan','direct_expense'=>'Beban langsung','sharing'=>'Sharing Budget',
        'expense'=>'Beban setelah sharing','surplus'=>'Surplus','investment'=>'Investasi',
    ];
    private const TYPES = ['income'=>'Pendapatan','expense'=>'Beban','investment'=>'Investasi'];

    public function project(array $source): ?array
    {
        $report = $source['financial_report'] ?? [];
        $profile = $report['profile'] ?? [];
        $split = BudgetSummaryService::separatesInvestment($profile);
        if (!is_array($source['units'] ?? null) || !is_array($source['budgets'] ?? null) ||
            !is_array($source['shared_pools'] ?? null) || !is_bool($profile['sharing_already_in_expense'] ?? null) ||
            count($source['budgets']) !== ($report['budget_count'] ?? null)) return null;

        $names = ['none'=>'Tanpa unit'];
        foreach ($source['units'] as $unit) {
            if (!is_array($unit) || !is_int($unit['id'] ?? null) || $unit['id'] < 1 || isset($names[$unit['id']]) ||
                !is_string($unit['name'] ?? null) || !is_string($unit['code'] ?? '')) return null;
            $names[$unit['id']] = $this->label($unit['id'],$unit['code'] ?? '',$unit['name']);
        }
        $empty = ['income'=>'0.00','direct_expense'=>'0.00','sharing'=>'0.00','expense'=>'0.00','surplus'=>'0.00']
            + ($split ? ['investment'=>'0.00'] : []);
        $units = $categories = [];
        foreach ($source['budgets'] as $line) {
            if (!is_array($line) || !array_key_exists('unit_id',$line)) return null;
            $id = $line['unit_id'] ?? 'none';
            $code = $line['category'] ?? null;
            $amount = $this->amount($line['amount'] ?? null);
            if (!isset($names[$id]) || !is_string($code) || $amount === null) return null;
            $kind = in_array($code,$profile['income_categories'],true) ? 'income'
                : (in_array($code,$profile['expense_categories'],true)
                    ? (BudgetSummaryService::isInvestment($profile,$code) ? 'investment' : 'expense') : null);
            if (!$kind) return null;
            $field = $kind === 'expense' ? 'direct_expense' : $kind;
            $units[$id] ??= $empty;
            $units[$id][$field] = bcadd($units[$id][$field],$amount,2);
            $categories[$kind][$code][$id] = bcadd($categories[$kind][$code][$id] ?? '0.00',$amount,2);
        }
        foreach ($source['shared_pools'] as $pool) {
            if (!is_array($pool)) return null;
            $poolAmount = $this->amount($pool['amount'] ?? null);
            if (!is_array($pool['allocations'] ?? null) || !$pool['allocations'] || $poolAmount === null) return null;
            $sum = '0.00';
            foreach ($pool['allocations'] as $id=>$amount) {
                $amount = $this->amount($amount);
                if ($id === 'none' || !isset($names[$id]) || $amount === null) return null;
                $units[$id] ??= $empty;
                $units[$id]['sharing'] = bcadd($units[$id]['sharing'],$amount,2);
                $sum = bcadd($sum,$amount,2);
            }
            if (bccomp($sum,$poolAmount,2)!==0) return null;
        }
        $totals = $empty;
        foreach ($units as &$row) {
            $row['expense'] = bcadd($row['direct_expense'],$profile['sharing_already_in_expense'] ? '0.00' : $row['sharing'],2);
            $row['surplus'] = bcsub($row['income'],$row['expense'],2);
            foreach ($row as $metric=>$amount) $totals[$metric] = bcadd($totals[$metric],$amount,2);
        }
        unset($row);
        foreach ($totals as $metric=>$amount) {
            if (!$this->decimal($report['consolidated'][$metric] ?? null) ||
                bccomp($amount,$report['consolidated'][$metric],2)!==0) return null;
        }
        // Newer frozen reports also contain per-unit identifiers; validate each leaf projection.
        $primary = $report['unit_managerial'] ?? [];
        if (is_array($primary) && is_array($primary[0] ?? null) && array_key_exists('unit_id',$primary[0])) {
            $seen = [];
            $fields = ['income'=>'plan_income','direct_expense'=>'plan_expense','sharing'=>'plan_sharing','surplus'=>'plan_surplus']
                + ($split ? ['investment'=>'plan_investment'] : []);
            foreach ($primary as $row) {
                if (!is_array($row) || !array_key_exists('unit_id',$row)) return null;
                $id = $row['unit_id'] ?? 'none';
                if (!isset($names[$id]) || isset($seen[$id])) return null;
                $seen[$id] = true;
                foreach ($fields as $metric=>$field) {
                    if (!$this->decimal($row[$field] ?? null) ||
                        bccomp($units[$id][$metric] ?? '0.00',$row[$field],2)!==0) return null;
                }
            }
            foreach (array_keys($units) as $id) if (!isset($seen[$id])) return null;
        }
        return ['names'=>$names,'units'=>$units,'categories'=>$categories];
    }

    public function compare(string $scope,string $period,array $books,array $current,bool $comparable): array
    {
        $first = $books['first']['detail'] ?? null;
        $latest = $books['latest']['detail'] ?? null;
        $revised = ($books['latest']['version'] ?? 0)>1;
        if (!$first && !$latest) return [];
        $names = ($current['names'] ?? []) + ($latest['names'] ?? []) + ($first['names'] ?? []);
        $unitIds = $this->keys($first['units'] ?? [],$latest['units'] ?? [],$current['units']);
        $units = [];
        foreach ($unitIds as $id) {
            foreach (self::METRICS as $metric=>$label) {
                $a = $first['units'][$id][$metric] ?? '';
                $b = $revised ? ($latest['units'][$id][$metric] ?? '') : '';
                $now = $current['units'][$id][$metric] ?? '';
                if ($a === '' && $b === '' && $now === '') continue;
                $units[] = [$names[$id],$label,$a,$b,$now,
                    $this->growth($now,$latest['units'][$id][$metric] ?? '',$comparable)];
            }
        }
        $components = $subtotals = [];
        foreach (self::TYPES as $kind=>$label) {
            $codes = $this->keys($first['categories'][$kind] ?? [],$latest['categories'][$kind] ?? [],$current['categories'][$kind] ?? []);
            foreach ($codes as $code) {
                $old = $first['categories'][$kind][$code] ?? [];
                $last = $latest['categories'][$kind][$code] ?? [];
                $new = $current['categories'][$kind][$code] ?? [];
                $total = function (array $rows): string {
                    if (!$rows) return '';
                    return array_reduce($rows,fn ($sum,$amount) => bcadd($sum,$amount,2),'0.00');
                };
                $subtotal = $total($new);
                $category = $label.' · '.$code;
                $subtotals[] = count($components);
                $components[] = ['Subtotal organisasi',$category,$total($old),$revised ? $total($last) : '',$subtotal,
                    $this->growth($subtotal,$total($last),$comparable)];
                foreach ($this->keys($old,$last,$new) as $id) {
                    $now = $new[$id] ?? '';
                    $components[] = [$names[$id],$category,$old[$id] ?? '',$revised ? ($last[$id] ?? '') : '',$now,
                        $this->growth($now,$last[$id] ?? '',$comparable)];
                }
            }
        }
        $suffix = $scope === 'revision' ? 'Versi' : 'Tahun';
        $tables = [];
        foreach ([
            'units'=>['Perbandingan anggaran per unit '.$period,'Unit Antar '.$suffix,$units,[]],
            'categories'=>['Perbandingan kategori dan unit '.$period.' (subtotal tidak dijumlah ulang)','Kategori Antar '.$suffix,$components,$subtotals],
        ] as $key=>[$title,$sheet,$rows,$subtotalRows]) {
            if (!$rows) continue;
            $tables['history_'.$scope.'_'.$key] = [
                'title'=>$title,'sheet'=>$sheet,'headers'=>['Unit','Komponen','RKA v1','Revisi terakhir','Rencana kini','Perubahan (%)'],
                'rows'=>$rows,'money_columns'=>[2,3,4],'decimal_columns'=>[5=>2],'subtotal_rows'=>$subtotalRows,'detail_history'=>true,
            ];
        }
        return $tables;
    }

    /** New closing reports carry stable IDs and evidence of participation; old reports do not. */
    public function actuals(array $report,int $year,bool $attainment): ?array
    {
        $rows = [];
        $seen = [];
        $grossIncome = $grossExpense = '0.00';
        foreach ($report['unit_managerial'] ?? [] as $unit) {
            if (!is_array($unit) || !array_key_exists('unit_id',$unit) || !array_key_exists('unit_code',$unit) ||
                !is_int($unit['plan_rows'] ?? null) || $unit['plan_rows'] < 0 ||
                !is_int($unit['pnl_rows'] ?? null) || $unit['pnl_rows'] < 0) return null;
            $id = $unit['unit_id'] ?? 'none';
            if (($id !== 'none' && (!is_int($id) || $id<1)) || isset($seen[$id]) ||
                !is_string($unit['unit'] ?? null) || !is_string($unit['unit_code'])) return null;
            $seen[$id] = true;
            foreach (['income','internal_income','expense','internal_expense','actual_surplus','plan_income','plan_expense','plan_sharing','plan_surplus'] as $key) {
                if (!$this->decimal($unit[$key] ?? null)) return null;
            }
            $income = bcadd($unit['income'],$unit['internal_income'],2);
            $expense = bcadd($unit['expense'],$unit['internal_expense'],2);
            $grossIncome = bcadd($grossIncome,$income,2);
            $grossExpense = bcadd($grossExpense,$expense,2);
            if (bccomp(bcsub($income,$expense,2),$unit['actual_surplus'],2)!==0 ||
                (!$unit['pnl_rows'] && ($income !== '0.00' || $expense !== '0.00'))) return null;
            if (!$unit['plan_rows'] && !$unit['pnl_rows']) continue;
            $plan = $attainment && $unit['plan_rows'];
            $actual = $unit['pnl_rows'] > 0;
            $label = $id === 'none' ? 'Tanpa unit' : $this->label($id,$unit['unit_code'],$unit['unit']);
            $cost = $attainment ? bcadd($unit['plan_expense'],$report['profile']['sharing_already_in_expense'] ? '0.00' : $unit['plan_sharing'],2) : '';
            foreach ([
                ['Pendapatan',$unit['plan_income'],$income],
                ['Beban',$cost,$expense],
                ['Surplus',$unit['plan_surplus'],$unit['actual_surplus']],
            ] as [$metric,$target,$realized]) {
                $rows[] = [$label,$metric,$plan ? $target : '',$actual ? $realized : '',
                    $plan && $actual ? bcsub($realized,$target,2) : '',
                    $plan && $actual ? $this->ratio($realized,$target) : ''];
            }
        }
        foreach (['gross_income'=>$grossIncome,'gross_expense'=>$grossExpense] as $key=>$sum) {
            if (!$this->decimal($report['consolidated'][$key] ?? null) ||
                bccomp($sum,$report['consolidated'][$key],2)!==0) return null;
        }
        if (!$rows) return null;
        return [
            'title'=>'Realisasi manajerial per unit '.$year.' (termasuk transaksi internal)',
            'sheet'=>'Realisasi per Unit','headers'=>['Unit','Komponen','Pagu closing','Realisasi','Selisih aktual-rencana','Capaian (%)'],
            'rows'=>$rows,'money_columns'=>[2,3,4],'decimal_columns'=>[5=>2],'subtotal_rows'=>[],'detail_history'=>true,
        ];
    }

    private function label(int $id,string $code,string $name): string
    {
        return ($code !== '' ? $code.' · ' : '').$name.' (#'.$id.')';
    }

    private function keys(array ...$maps): array
    {
        $keys = array_keys(array_replace(...$maps));
        sort($keys,SORT_NATURAL);
        return $keys;
    }

    private function amount(mixed $amount): ?string
    {
        if (!is_string($amount) && !is_int($amount) && !is_float($amount)) return null;
        $value = trim((string)$amount);
        return preg_match('/^\d{1,15}(?:\.\d{1,2})?$/D',$value) ? bcadd($value,'0',2) : null;
    }

    private function decimal(mixed $amount): bool
    {
        return is_string($amount) && preg_match('/^-?\d{1,30}\.\d{2}$/D',$amount) === 1;
    }

    private function growth(string $now,string $base,bool $comparable): string
    {
        return $comparable && $this->decimal($now) && $this->decimal($base) ? $this->ratio(bcsub($now,$base,2),$base) : '';
    }

    private function ratio(string $numerator,string $denominator): string
    {
        if (bccomp($denominator,'0',2)<=0) return '';
        $value = bcdiv(bcmul($numerator,'100',2),$denominator,3);
        return bcadd($value,bccomp($value,'0',3)<0 ? '-0.005' : '0.005',2);
    }
}
