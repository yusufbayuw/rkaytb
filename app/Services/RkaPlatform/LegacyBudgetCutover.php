<?php

namespace App\Services\RkaPlatform;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One immutable handover for each legacy unit/category; no year is stored in legacy. */
class LegacyBudgetCutover
{
    public const TABLE = 'rka_legacy_cutovers';
    public const MESSAGE = 'Anggaran unit/kategori ini sudah dialihkan ke Workspace RKA. Data lama hanya dapat dibaca.';

    public static function locked(int $categoryId, mixed $unitId, bool $forUpdate = false): bool
    {
        $unit = trim((string) $unitId);
        // Canonicalize digit aliases so a forged leading zero cannot evade the guard.
        if (!ctype_digit($unit) || (int) $unit < 1) return false;
        $query = DB::table(self::TABLE)->where('source_category_id', $categoryId)->where('source_unit_id', (int) $unit);
        return ($forUpdate ? $query->lockForUpdate() : $query)->first(['id']) !== null;
    }

    /** Call under the same category lock held by transfer and ordinary legacy writes. */
    public static function assertWritable(int $categoryId, mixed $unitId): void
    {
        if (self::locked($categoryId, $unitId, true)) {
            throw ValidationException::withMessages(['unit_nama' => self::MESSAGE]);
        }
    }
}
