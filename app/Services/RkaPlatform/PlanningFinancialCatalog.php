<?php

namespace App\Services\RkaPlatform;

use Illuminate\Validation\ValidationException;

/** Fixed, white-label projections of one planning source. No inferred accounting classifications. */
class PlanningFinancialCatalog
{
    public function build(array $source): array
    {
        $report = $source['financial_report'];
        $profile = $report['profile'];
        $total = $report['consolidated'];
        $included = $profile['sharing_already_in_expense'];
        $split = BudgetSummaryService::separatesInvestment($profile);
        $units = [];
        foreach ($source['units'] as $unit) {
            if (!($unit['active'] ?? true)) continue;
            $units[(string)$unit['id']] = (($unit['code'] ?? '') !== '' ? $unit['code'].' · ' : '').$unit['name'];
        }
        $units['none'] = 'Tanpa unit';
        $category = ['income'=>[], 'expense'=>[], 'investment'=>[]];
        $components = ['income'=>[], 'expense'=>[], 'investment'=>[]];
        $byUnit = [];
        $count = 0;
        $empty = fn () => ['income'=>'0.00','expense'=>'0.00','sharing'=>'0.00','excluded'=>'0.00','investment'=>'0.00','count'=>0];
        foreach ($source['budgets'] as $line) {
            $unit = (string)($line['unit_id'] ?? 'none');
            $code = $line['category'];
            if (!isset($units[$unit])) $this->fail();
            $kind = in_array($code, $profile['income_categories'], true) ? 'income'
                : (in_array($code, $profile['expense_categories'], true)
                    ? (BudgetSummaryService::isInvestment($profile,$code) ? 'investment' : 'expense') : null);
            if ($kind === null) $this->fail();
            $amount = (string)$line['amount'];
            $byUnit[$unit] ??= $empty();
            $byUnit[$unit][$kind] = bcadd($byUnit[$unit][$kind], $amount, 2);
            $byUnit[$unit]['count']++;
            if ($kind === 'income' && in_array($code, $profile['excluded_income_categories'] ?? [], true)) {
                $byUnit[$unit]['excluded'] = bcadd($byUnit[$unit]['excluded'], $amount, 2);
            }
            $category[$kind][$code] = bcadd($category[$kind][$code] ?? '0.00', $amount, 2);
            $group = $kind === 'income' ? (string)($line['detail']['group'] ?? '') : '';
            $components[$kind][$unit][$code][$group] = bcadd($components[$kind][$unit][$code][$group] ?? '0.00', $amount, 2);
            $count++;
        }
        foreach ($source['shared_pools'] as $pool) {
            foreach ($pool['allocations'] as $unit => $amount) {
                if (!isset($units[$unit]) || $unit === 'none') $this->fail();
                $byUnit[$unit] ??= $empty();
                $byUnit[$unit]['sharing'] = bcadd($byUnit[$unit]['sharing'], (string)$amount, 2);
            }
        }
        $primary = [];
        foreach ($report['unit_managerial'] as $row) $primary[(string)($row['unit_id'] ?? 'none')] = $row;
        $sum = $empty();
        $ratios = $sharing = $surplus = [];
        $detailIncome = $detailExpense = $detailInvestment = $investmentBalance = [];
        foreach ($units as $unit => $name) {
            // Do not imply an untouched unit has submitted a zero budget.
            $row = $byUnit[$unit] ?? $empty();
            foreach (['income'=>'plan_income','expense'=>'plan_expense','sharing'=>'plan_sharing','excluded'=>'plan_excluded_income', ...($split ? ['investment'=>'plan_investment'] : [])] as $key=>$field) {
                if (!isset($primary[$unit][$field]) || bccomp($row[$key],$primary[$unit][$field],2) !== 0) $this->fail();
            }
            if (!isset($byUnit[$unit])) continue;
            foreach (['income','expense','sharing','excluded','investment'] as $key) $sum[$key] = bcadd($sum[$key], $row[$key], 2);
            $cost = bcadd($row['expense'], $included ? '0.00' : $row['sharing'], 2);
            $net = bcsub($row['income'], $cost, 2);
            $ratios[] = [$name, $this->percent($cost, $row['income']), $this->percent($net, $row['income'])];
            if (bccomp($row['sharing'], '0', 2) !== 0) {
                $sharing[] = [$name,$row['sharing'],$this->percent($row['sharing'],$total['sharing']),
                    $this->percent($row['sharing'],$row['income'])];
            }
            $surplus[] = [$name,$net,$row['excluded'],bcsub($net,$row['excluded'],2)];
            if ($split) {
                $balance = bcsub($net,$row['investment'],2);
                if (bccomp($balance,$primary[$unit]['plan_balance_after_investment'],2) !== 0 ||
                    bccomp(bcadd($cost,$row['investment'],2),$primary[$unit]['plan_total_spending'],2) !== 0) $this->fail();
                $investmentBalance[] = [$name,$net,$row['investment'],$balance];
            }
            foreach (['income','expense','investment'] as $kind) {
                $groups = $components[$kind][$unit] ?? [];
                ksort($groups, SORT_STRING);
                foreach ($groups as $code=>$items) {
                    ksort($items, SORT_STRING);
                    foreach ($items as $group=>$amount) {
                        if ($kind === 'income') $detailIncome[] = [$name,(string)$code,$group !== '' ? (string)$group : 'Tanpa kelompok',$amount];
                        elseif ($kind === 'expense') $detailExpense[] = [$name,(string)$code,$amount];
                        else $detailInvestment[] = [$name,(string)$code,$amount];
                    }
                }
            }
        }
        // Verify all leaf projections against the primary financial report before review/publication.
        foreach (['income'=>'income','expense'=>'direct_expense','sharing'=>'sharing','excluded'=>'excluded_income', ...($split ? ['investment'=>'investment'] : [])] as $key=>$expected) {
            if (bccomp($sum[$key],$total[$expected],2) !== 0) $this->fail();
        }
        $cost = bcadd($sum['expense'],$included ? '0.00' : $sum['sharing'],2);
        $net = bcsub($sum['income'],$cost,2);
        if ($count !== $report['budget_count'] || bccomp($cost,$total['expense'],2) !== 0 ||
            bccomp($net,$total['surplus'],2) !== 0 ||
            bccomp(bcsub($net,$sum['excluded'],2),$total['surplus_without_excluded_income'],2) !== 0) $this->fail();

        if ($split && (bccomp(bcadd($cost,$sum['investment'],2),$total['total_spending'],2) !== 0 ||
            bccomp(bcsub($net,$sum['investment'],2),$total['balance_after_investment'],2) !== 0)) $this->fail();

        $categoryRows = function (string $kind) use ($category,$sum) {
            $rows = [];
            $values = $category[$kind];
            ksort($values,SORT_STRING);
            foreach ($values as $code=>$value) $rows[] = [(string)$code,$value,$this->percent($value,$sum[$kind])];
            $rows[] = ['Total',$sum[$kind],$this->percent($sum[$kind],$sum[$kind])];
            return $rows;
        };
        $detailIncome[] = ['Total','','',$sum['income']];
        $detailExpense[] = ['Total','',$sum['expense']];
        $sharing[] = ['Total',$sum['sharing'],$this->percent($sum['sharing'],$sum['sharing']),$this->percent($sum['sharing'],$sum['income'])];
        $surplus[] = ['Total',$net,$sum['excluded'],bcsub($net,$sum['excluded'],2)];
        $ratios[] = ['Total',$this->percent($cost,$sum['income']),$this->percent($net,$sum['income'])];

        $catalog = [
            'income_categories'=>$this->table('Pendapatan per komponen','Komponen Pendapatan',
                ['Kategori pendapatan','Anggaran','Proporsi (%)'],$categoryRows('income'),[1],[2=>2]),
            'expense_categories'=>$this->table($split ? 'Beban langsung tanpa investasi per komponen' : 'Beban langsung per komponen','Komponen Beban',
                ['Kategori beban','Anggaran','Proporsi (%)'],$categoryRows('expense'),[1],[2=>2]),
            'income_units'=>$this->table('Prognosa pendapatan berdasarkan anggaran','Pendapatan per Unit',
                ['Unit','Kategori','Kelompok','Anggaran'],$detailIncome,[3]),
            'expense_units'=>$this->table($split ? 'Anggaran beban tanpa investasi per unit dan komponen' : 'Anggaran beban langsung per unit dan komponen','Beban per Unit',
                ['Unit','Kategori beban','Anggaran'],$detailExpense,[2]),
            'surplus_units'=>$this->table('Surplus dengan dan tanpa pendapatan pengecualian','Surplus per Unit',
                ['Unit',$split ? 'Surplus sebelum investasi' : 'Surplus rencana','Pendapatan pengecualian','Surplus tanpa pengecualian'],$surplus,[1,2,3]),
            'ratios'=>$this->table($split ? 'Rasio beban tanpa investasi dan margin surplus rencana' : 'Rasio anggaran rencana (bukan CIR operasional terverifikasi)','Rasio Rencana',
                ['Unit',$split ? 'Beban tanpa investasi / pendapatan (%)' : 'Beban rencana / pendapatan (%)','Margin surplus (%)'],$ratios,[],[1=>2,2=>2]),
            'sharing_units'=>$this->table('Sharing Budget per unit','Sharing per Unit',
                ['Unit','Alokasi','Proporsi alokasi (%)','Alokasi / pendapatan (%)'],$sharing,[1],[2=>2,3=>2]),
        ];
        if ($split) {
            $detailInvestment[] = ['Total','',$sum['investment']];
            $investmentBalance[] = ['Total',$net,$sum['investment'],bcsub($net,$sum['investment'],2)];
            $catalog['investment_categories'] = $this->table('Anggaran investasi per komponen','Komponen Investasi',
                ['Kategori investasi','Anggaran','Proporsi (%)'],$categoryRows('investment'),[1],[2=>2]);
            $catalog['investment_units'] = $this->table('Anggaran investasi per unit dan komponen','Investasi per Unit',
                ['Unit','Kategori investasi','Anggaran'],$detailInvestment,[2]);
            $catalog['investment_balance'] = $this->table('Selisih anggaran setelah investasi (bukan saldo kas)','Setelah Investasi',
                ['Unit','Surplus sebelum investasi','Investasi','Selisih setelah investasi'],$investmentBalance,[1,2,3]);
        }
        return $catalog;
    }

    private function table(string $title,string $sheet,array $headers,array $rows,array $money,array $decimal=[]): array
    {
        return ['title'=>$title,'sheet'=>$sheet,'headers'=>$headers,'rows'=>$rows,'money_columns'=>$money,
            'decimal_columns'=>$decimal,'subtotal_rows'=>[count($rows)-1]];
    }

    private function percent(string $numerator,string $denominator): string
    {
        if (bccomp($denominator,'0',2) === 0) return '';
        $value = bcdiv(bcmul($numerator,'100',2),$denominator,3);
        // Round half away from zero, not binary floating point.
        return bcadd($value,bccomp($value,'0',3)<0 ? '-0.005' : '0.005',2);
    }

    private function fail(): never
    {
        throw ValidationException::withMessages(['book'=>'Rekap komponen anggaran tidak konsisten dengan sumber keuangan.']);
    }
}
