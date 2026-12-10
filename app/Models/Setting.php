<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = ['valbool' => 'boolean'];

    public static function flag(int $id): bool
    {
        return app(\App\Support\LegacySettings::class)->flag($id);
    }

    protected static function booted(): void
    {
        $clear = function (self $setting): void {
            app(\App\Support\LegacySettings::class)->clear();
            if ((int)$setting->id===1) app(\App\Services\RkaPlatform\LegacyTransition::class)->clear();
        };
        static::saved($clear);
        static::deleted($clear);
    }

    public static function initializeDefaults(): void
    {
        foreach ([1 => 'Kunci Anggaran', 2 => 'Nomor Akun Otomatis'] as $id => $name) {
            static::firstOrCreate(['id' => $id], ['nama' => $name, 'valbool' => false]);
        }
    }
}
