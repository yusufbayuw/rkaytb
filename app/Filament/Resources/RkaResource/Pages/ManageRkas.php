<?php

namespace App\Filament\Resources\RkaResource\Pages;

use App\Filament\Resources\RkaResource;
use App\Models\RkaCategory;
use App\Support\RkaEntryAccess;
use Filament\Actions;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ManageRkas extends ManageRecords
{
    use \Filament\Pages\Concerns\ExposesTableToWidgets;
    protected static string $resource = RkaResource::class;

    public function getSubheading(): string
    {
        return 'Data RKA lama tanpa siklus tahun. Susun anggaran baru di Anggaran RKA; pertahankan data lama sampai pemetaan terverifikasi.';
    }

    public function getTabs(): array
    {
        $tabs = ['all' => Tab::make('Semua')];
        foreach (RkaCategory::orderBy('sort_order')->orderBy('id')->get() as $category) {
            $tabs[(string) $category->id] = Tab::make($category->name.($category->is_active ? '' : ' (nonaktif)'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('category_id', $category->id));
        }
        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('templateDetail')->label('Template Detail XLSX')->icon('heroicon-o-document-arrow-down')
                ->visible(fn()=>\App\Support\SystemAccess::allowed() && RkaEntryAccess::canViewAny())
                ->action(fn()=>app(\App\Services\LegacyRkaDetailExchange::class)->template()),
            Actions\Action::make('importDetail')->label('Impor Detail XLSX')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn()=>\App\Filament\Pages\RkaLegacyImport::canAccess())
                ->url(fn()=>\App\Filament\Pages\RkaLegacyImport::getUrl()),
            Actions\Action::make('exportDetail')->label('Ekspor Detail XLSX')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn()=>RkaEntryAccess::canViewAny() && app(\App\Services\LegacyRkaDetailExchange::class)->exportUnits()!==[])
                ->schema([\Filament\Forms\Components\Select::make('unit')->label('Unit')->options(fn()=>app(\App\Services\LegacyRkaDetailExchange::class)->exportUnits())->required()])
                ->modalDescription('Ekspor seluruh hierarki yang dapat Anda baca pada unit ini, bukan filter tabel. Gunakan Ekspor biasa untuk laporan bebas.')
                ->action(fn(array $data)=>app(\App\Services\LegacyRkaDetailExchange::class)->export((int)$data['unit'])),
            Actions\Action::make('openWorkspaceBudget')->label('Buka Anggaran RKA')->icon('heroicon-o-table-cells')
                ->visible(fn()=>\App\Filament\Pages\RkaBudget::canAccess())->url(fn()=>\App\Filament\Pages\RkaBudget::getUrl()),
            Actions\Action::make('toggleEditMode')->label(fn () => auth()->user()->is_editmode ? 'Mode: Edit' : 'Mode: Normal')
                ->visible(fn () => RkaEntryAccess::canWrite())->action(function (): void {
                    abort_unless(RkaEntryAccess::canWrite(), 403);
                    $user = auth()->user(); $user->is_editmode = !$user->is_editmode; $user->save();
                    $this->resetTable();
                }),
            Actions\CreateAction::make()->label('Tambah RKA')->databaseTransaction()
                ->authorize(fn (): bool => RkaEntryAccess::canCreate(is_numeric($this->activeTab) ? (int) $this->activeTab : null))
                ->visible(fn () => RkaEntryAccess::canCreate(is_numeric($this->activeTab) ? (int) $this->activeTab : null)),
        ];
    }

    protected function getHeaderWidgets(): array { return [\App\Filament\Widgets\RkaOverview::class]; }
}
