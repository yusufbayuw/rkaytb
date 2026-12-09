<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\Cycle;
use Illuminate\Validation\ValidationException;

/** Explicit activity months, independent of the monetary allocation after save. */
class BudgetActivityPlan
{
    public const KEY = 'activity_months';

    public static function normalize(Cycle $cycle, string $mode, mixed $months, ?array $periods): ?array
    {
        if ($mode === 'none') return null;
        if ($mode === 'budget') {
            $months = array_keys(array_filter($periods ?? [],fn ($value) => bccomp($value,'0',2)>0));
        }
        if (!in_array($mode,['budget','explicit'],true) || !is_array($months) ||
            !array_is_list($months) || !$months || count($months)>24) {
            throw ValidationException::withMessages(['lineActivityMonths'=>'Pilih minimal satu bulan pelaksanaan kegiatan. Untuk menyalin bulan anggaran, isi alokasi bulanan lengkap terlebih dahulu.']);
        }
        $allowed = BudgetPeriodPlan::months($cycle);
        $seen = [];
        foreach ($months as $month) {
            if (!is_string($month) || !isset($allowed[$month]) || isset($seen[$month])) {
                throw ValidationException::withMessages(['lineActivityMonths'=>'Bulan pelaksanaan harus unik dan berada dalam siklus anggaran.']);
            }
            $seen[$month] = true;
        }
        return array_values(array_intersect(array_keys($allowed),$months));
    }

    public static function read(Cycle $cycle,mixed $months): ?array
    {
        if ($months === null) return null;
        try { return self::normalize($cycle,'explicit',$months,null); }
        catch (ValidationException) { return null; }
    }

    /** One optional spreadsheet cell; old templates remain valid. */
    public static function fromCell(string $cell): array
    {
        if (trim($cell)==='') return ['lineActivityMode'=>'none'];
        if (strtoupper(trim($cell))==='ANGGARAN') return ['lineActivityMode'=>'budget'];
        return ['lineActivityMode'=>'explicit','lineActivityMonths'=>array_map('trim',explode(',',$cell))];
    }
}
