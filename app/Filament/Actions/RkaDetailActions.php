<?php

namespace App\Filament\Actions;

use App\Services\LegacyRkaDetailExchange;
use App\Support\RkaEntryAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\{FileUpload,Hidden,Placeholder,Repeater,Select,Toggle};
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Validation\ValidationException;
use Filament\Schemas\Components\Utilities\{Get,Set};
use Illuminate\Http\UploadedFile;

class RkaDetailActions
{
    public static function actions(): array
    {
        return [
            Action::make('exportDetail')->label('Ekspor Detail XLSX')->icon('heroicon-o-arrow-down-tray')
                ->visible(fn ()=>RkaEntryAccess::canViewAny() && app(LegacyRkaDetailExchange::class)->exportUnits()!==[])
                ->modalDescription('Ekspor seluruh hierarki yang dapat Anda baca pada satu unit. Untuk ekspor filter/kolom bebas gunakan Ekspor biasa.')
                ->schema([Select::make('unit')->label('Unit')->options(fn ()=>app(LegacyRkaDetailExchange::class)->exportUnits())->required()->native()])
                ->action(fn (array $data)=>app(LegacyRkaDetailExchange::class)->export((int)$data['unit'])),
            Action::make('templateDetail')->label('Template Detail')->icon('heroicon-o-document-arrow-down')
                ->visible(fn ()=>app(LegacyRkaDetailExchange::class)->canImport())
                ->action(fn ()=>app(LegacyRkaDetailExchange::class)->template()),
            Action::make('importDetail')->label('Impor Detail XLSX')->icon('heroicon-o-arrow-up-tray')
                ->visible(fn ()=>app(LegacyRkaDetailExchange::class)->canImport())
                ->modalDescription('Impor awal anggaran legacy satu unit (tanpa tahun). Pilih kategori tujuan yang masih kosong; kode akun harus tersedia. Untuk anggaran bertahun gunakan Workspace.')
                ->steps([
                    Step::make('Unggah berkas')->schema([
                    Select::make('unit')->label('Unit tujuan')->options(fn ()=>RkaEntryAccess::writableUnits(null))->required()->native(),
                    FileUpload::make('file')->label('Berkas Detail XLSX')->required()->maxSize(10240)
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->storeFiles(false)->live(),
                    ])->afterValidation(function (Get $get,Set $set) {
                            $state = $get('file');
                            $file = is_array($state)?reset($state):$state;
                            $set('fingerprint',''); $set('summary',''); $set('mapping',[]); $set('mixed',false); $set('acceptMixed',false);
                            if (!$file instanceof UploadedFile) throw ValidationException::withMessages(['file'=>'Unggah berkas Detail terlebih dahulu.']);
                            $p = app(LegacyRkaDetailExchange::class)->preview($file);
                            $set('fingerprint',$p['fingerprint']);
                            $summary = $p['rows'].' baris · Rp '.\App\Support\RkaDecimal::display($p['total']);
                            if ($p['mixed']) {
                                $summary .= ' · '.count($p['mixed']).' induk bernominal langsung: '.collect($p['mixed'])->take(10)
                                    ->map(fn ($m)=>'baris '.$m['row'].' '.$m['name'].' Rp '.\App\Support\RkaDecimal::display($m['amount']))->implode('; ');
                            }
                            $set('summary',$summary);
                            $set('mixed',!empty($p['mixed']));
                            $set('mapping',array_map(fn ($g)=>['group_id'=>$g['id'],'label'=>$g['name'].' — Rp '.\App\Support\RkaDecimal::display($g['total']),
                                'category_id'=>null],$p['groups']));
                        }),
                    Step::make('Pratinjau dan pemetaan')->schema([
                    Hidden::make('fingerprint')->required(),
                    Hidden::make('summary')->dehydrated(false), Hidden::make('mixed')->dehydrated(false),
                    Placeholder::make('preview')->label('Pratinjau')->content(fn (Get $get)=>$get('summary') ?: 'Unggah berkas untuk melihat ringkasan.'),
                    Repeater::make('mapping')->label('Pemetaan kelompok file ke kategori RKA')->schema([
                        Hidden::make('group_id'),Hidden::make('label')->dehydrated(false),
                        Placeholder::make('group')->label('Kelompok sumber')->content(fn (Get $get)=>$get('label')),
                        Select::make('category_id')->label('Kategori tujuan')->required()->native()
                            ->options(fn (Get $get)=>RkaEntryAccess::writableCategories($get('../../unit')?(int)$get('../../unit'):null)),
                    ])->addable(false)->deletable(false)->reorderable(false)->defaultItems(0)->columns(2)->required(),
                    Toggle::make('acceptMixed')->label('Nominal langsung induk adalah tambahan tersendiri; pecah menjadi rincian anak')
                        ->visible(fn (Get $get)=>(bool)$get('mixed'))->default(false),
                    ]),
                ])->modifyWizardUsing(fn ($wizard) => $wizard->nextAction(fn (Action $action) => $action->label('Periksa pratinjau')->disabled(function (Get $get) {
                    $file = $get('file');
                    return !((is_array($file)?reset($file):$file) instanceof UploadedFile);
                })))
                ->action(function ($livewire,array $data) {
                    $r = app(LegacyRkaDetailExchange::class)->import($data['file'],(int)$data['unit'],$data['mapping'],
                        (bool)($data['acceptMixed']??false),$data['fingerprint']);
                    $livewire->resetTable();
                    Notification::make()->success()->title($r['created'].' baris RKA dibuat.')->body('Total Rp '.\App\Support\RkaDecimal::display($r['total']))->send();
                }),
        ];
    }
}
