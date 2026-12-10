<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\Cycle;

/** Presentation totals over the visible rows; incomplete plans are not zero. */
class BudgetTableTotals
{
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
