<?php

namespace App\Services\RkaPlatform;

use App\Support\RkaDecimal;
use Illuminate\Validation\ValidationException;

/** Optional calculation and presentation detail. Only the leaf amount is financial. */
class BudgetDetail
{
    public static function amount(string $mode, string $manual, string $quantity, string $price): string
    {
        if ($mode === 'manual') return RkaDecimal::input($manual, 'lineAmount');
        if ($mode !== 'quantity_price') {
            throw ValidationException::withMessages(['lineCalculationMode' => 'Pilih cara perhitungan anggaran.']);
        }
        return RkaDecimal::round(bcmul(
            RkaDecimal::input($quantity, 'lineQuantity', 4),
            RkaDecimal::input($price, 'lineUnitPrice', 4), 8
        ));
    }

    public static function build(array $input, string $amount): array
    {
        $group = trim($input['lineGroup'] ?? '');
        $subgroup = trim($input['lineSubgroup'] ?? '');
        if ($subgroup !== '' && $group === '') {
            throw ValidationException::withMessages(['lineSubgroup' => 'Isi kelompok sebelum subkelompok.']);
        }
        $detail = array_filter([
            'group' => $group, 'subgroup' => $subgroup, 'measure' => $input['lineCalculationMode'] === 'quantity_price' ? trim($input['lineMeasure'] ?? '') : '',
        ], fn ($value) => $value !== '');
        if ($input['lineCalculationMode'] === 'quantity_price') {
            $detail += [
                'quantity' => RkaDecimal::input($input['lineQuantity'], 'lineQuantity', 4),
                'unit_price' => RkaDecimal::input($input['lineUnitPrice'], 'lineUnitPrice', 4),
                'calculated_amount' => $amount,
            ];
        }
        return $detail;
    }

    /** The Detail workbook already encodes deeper parents in subgroup with ' / '. */
    public static function path(?array $metadata): array
    {
        $detail=$metadata['budget_detail']??[];
        if (!is_array($detail)) return [];
        $group=is_string($detail['group']??null)?$detail['group']:'';
        $subgroup=is_string($detail['subgroup']??null)?$detail['subgroup']:'';
        $path=$group!==''?[$group]:[];
        if ($subgroup!=='') {
            $parts=explode(' / ',$subgroup);
            // Keep malformed historic labels readable without silently dropping data.
            $path=array_merge($path,in_array('',array_map('trim',$parts),true)?[$subgroup]:$parts);
        }
        return $path;
    }

    /** A formal nominal revision must never display obsolete volume × price as the current amount. */
    public static function effective(?array $metadata, string $amount): array
    {
        $detail = $metadata['budget_detail'] ?? [];
        if (!is_array($detail)) $detail = [];
        $result = [];
        foreach (['group', 'subgroup', 'measure'] as $key) {
            $result[$key] = is_string($detail[$key] ?? null) ? $detail[$key] : '';
        }
        $result += ['quantity' => '', 'unit_price' => '', 'calculation' => 'Nominal langsung'];
        if (is_string($detail['quantity'] ?? null) && is_string($detail['unit_price'] ?? null)
            && is_string($detail['calculated_amount'] ?? null)) {
            try {
                $calculated = self::amount('quantity_price', '', (string) $detail['quantity'], (string) $detail['unit_price']);
                if ($calculated === $detail['calculated_amount'] && bccomp($calculated, $amount, 2) === 0) {
                    $result['quantity'] = $detail['quantity'];
                    $result['unit_price'] = $detail['unit_price'];
                    $result['calculation'] = 'Volume × harga';
                } else {
                    $result['calculation'] = 'Nominal revisi';
                }
            } catch (ValidationException) {
                $result['calculation'] = 'Rincian perhitungan tidak valid';
            }
        }
        return $result;
    }
}
