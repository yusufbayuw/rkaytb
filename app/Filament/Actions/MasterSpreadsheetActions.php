<?php

namespace App\Filament\Actions;

use App\Services\MasterSpreadsheetService;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;

class MasterSpreadsheetActions
{
    public static function for(string $type): array
    {
        return [
            Action::make('exportXlsx')->label('Ekspor XLSX')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn () => app(MasterSpreadsheetService::class)->canExport($type))
                ->action(fn ($livewire) => app(MasterSpreadsheetService::class)->download($type,$livewire->getFilteredSortedTableQuery())),
            Action::make('templateXlsx')->label('Template XLSX')->icon('heroicon-o-document-arrow-down')
                ->visible(fn () => app(MasterSpreadsheetService::class)->canImport($type))
                ->action(fn () => app(MasterSpreadsheetService::class)->download($type,null,true)),
            Action::make('importXlsx')->label('Impor XLSX')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn () => app(MasterSpreadsheetService::class)->canImport($type))
                ->modalDescription(match ($type) {
                    'setting'=>'Perbarui nilai pengaturan existing berdasarkan ID. Periksa nilai sebelum menyimpan.',
                    'user'=>'Tambah pengguna baru. Isi password minimal 12 karakter hanya untuk pengguna baru. Password existing tidak diekspor atau diubah. Pisahkan nama role global dengan titik koma.',
                    'role'=>'Tambah role global baru; pisahkan permission dengan titik koma. Role organisasi tetap dikelola melalui Workspace RKA.',
                    default=>'Tambah data baru dari template. Data identik dilewati. Jika ada konflik atau kesalahan, seluruh impor dibatalkan.',
                })
                ->schema([FileUpload::make('file')->label('Berkas XLSX')->required()->maxSize(10240)
                    ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->storeFiles(false)])
                ->action(function ($livewire,array $data) use ($type) {
                    $result = app(MasterSpreadsheetService::class)->import($type,$data['file']);
                    $livewire->resetTable();
                    Notification::make()->success()->title($result['created'].' dibuat, '.$result['updated'].' diperbarui, '.$result['skipped'].' identik dilewati.')->send();
                }),
        ];
    }
}
