<?php

namespace App\Filament\Resources\RoleResource\Pages;

class ManageRoles extends \BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles
{
    protected static string $resource = \App\Filament\Resources\RoleResource::class;
    public function getSubheading(): string
    {
        return 'Role global mengatur akses panel. Peran Workspace RKA diatur per organisasi: '.
            implode(', ', \App\Services\RkaPlatform\OrganizationRoleCatalog::BASE).'.';
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('organizationRoles')->label('Peran organisasi')
                ->icon('heroicon-o-users')->url(fn () => \App\Filament\Pages\RkaPlatformWorkspace::getUrl()),
            ...\App\Filament\Actions\MasterSpreadsheetActions::for('role'),
            ...parent::getHeaderActions(),
        ];
    }

}
