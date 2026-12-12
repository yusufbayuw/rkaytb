<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{BudgetLine,Cycle};

/** Presentation totals over the visible rows; incomplete plans are not zero. */
class BudgetTableTotals
{
    public static function key(BudgetLine $line,array $path=[]): string
    {
        return json_encode([$line->unit_id,$line->category,...$path],JSON_THROW_ON_ERROR);
    }

    public static function keys(BudgetLine $line): array
    {
        $keys=[self::key($line)];
        $prefix=[];
        foreach (BudgetDetail::path($line->metadata) as $part) {
            $prefix[]=$part;
            $keys[]=self::key($line,$prefix);
        }
        return $keys;
    }

    /** Render only the ancestors of the visible leaves. No financial parent records. */
    public static function displayRows(iterable $lines): array
    {
        $roots=[];
        foreach ($lines as $line) {
            $key=self::key($line);
            if (!isset($roots[$key])) $roots[$key]=['reference'=>$line,'path'=>[],'children'=>[],'lines'=>[]];
            $current=&$roots[$key];
            $path=[];
            foreach (BudgetDetail::path($line->metadata) as $part) {
                $path[]=$part;
                $key=self::key($line,$path);
                if (!isset($current['children'][$key])) {
                    $current['children'][$key]=['reference'=>$line,'path'=>$path,'children'=>[],'lines'=>[]];
                }
                $current=&$current['children'][$key];
            }
            $current['lines'][]=$line;
            unset($current);
        }
        $rows=[];
        $walk=function(array $node) use (&$walk,&$rows) {
            $rows[]=['type'=>'group','reference'=>$node['reference'],'path'=>$node['path']];
            foreach ($node['lines'] as $line) $rows[]=['type'=>'line','reference'=>$line,'path'=>$node['path']];
            foreach ($node['children'] as $child) $walk($child);
        };
        foreach ($roots as $root) $walk($root);
        return $rows;
    }

    /** Full filtered subtotals, keeping only the groups that appear on this page. */
    public static function grouped(Cycle $cycle,iterable $lines,iterable $visible,bool $withMonths=true): array
    {
        $months=array_fill_keys(array_keys(BudgetPeriodPlan::months($cycle)),'0.00');
        $totals=[];
        foreach ($visible as $line) foreach (self::keys($line) as $key) {
            $totals[$key]=['amount'=>'0.00','months'=>$withMonths?$months:null];
        }
        if (!$totals) return [];
        foreach ($lines as $line) {
            $keys=array_intersect_key(array_fill_keys(self::keys($line),true),$totals);
            if (!$keys) continue;
            $plan=$withMonths?BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount):null;
            foreach ($keys as $key=>$_) {
                $totals[$key]['amount']=bcadd($totals[$key]['amount'],$line->amount,2);
                if ($plan===null) $totals[$key]['months']=null;
                elseif ($totals[$key]['months']!==null) foreach ($months as $month=>$zero) {
                    $totals[$key]['months'][$month]=bcadd($totals[$key]['months'][$month],$plan[$month]??'0.00',2);
                }
            }
        }
        return $totals;
    }

    public static function visible(Cycle $cycle,iterable $lines): array
    {
        $months=array_fill_keys(array_keys(BudgetPeriodPlan::months($cycle)),'0.00');
        $complete=true;
        $amount='0.00';
        foreach ($lines as $line) {
            $amount=bcadd($amount,$line->amount,2);
            $plan=BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount);
            if ($plan===null) {
                $complete=false;
                continue;
            }
            foreach ($months as $month=>$value) $months[$month]=bcadd($value,$plan[$month]??'0.00',2);
        }
        return ['amount'=>$amount,'months'=>$complete?$months:null];
    }
}
