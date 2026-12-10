<?php

namespace App\Filament\Concerns;

use App\Services\RkaPlatform\LegacyTransition;
use Illuminate\Database\Eloquent\Model;

trait LegacyMasterResource
{
    public static function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && !app(LegacyTransition::class)->archived();
    }

    public static function canCreate(): bool
    {
        return !app(LegacyTransition::class)->archived() && parent::canCreate();
    }

    public static function canEdit(Model $record): bool
    {
        return !app(LegacyTransition::class)->archived() && parent::canEdit($record);
    }

    public static function canDelete(Model $record): bool
    {
        return !app(LegacyTransition::class)->archived() && parent::canDelete($record);
    }

    public static function canDeleteAny(): bool
    {
        return !app(LegacyTransition::class)->archived() && parent::canDeleteAny();
    }
}
