<?php

namespace App\Filament\Pages;

use App\Filament\Resources\RkaResource;
use App\Models\{RkaCategory,RkaEntry,Unit};
use App\Services\LegacyRkaDetailExchange;
use App\Support\RkaEntryAccess;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

class RkaLegacyImport extends Page
{
    use WithFileUploads;

    protected static bool $shouldRegisterNavigation = false;
    protected static ?string $title = 'Impor RKA Lama dari Excel';
    protected string $view = 'filament.pages.rka-legacy-import';

    public ?int $unitId = null;
    public $file = null;
    #[Locked]
    public array $preview = [];
    #[Locked]
    public ?int $previewUnit = null;
    public array $mapping = [];
    public bool $acceptMixed = false;
    public bool $acceptRounding = false;
    public bool $createAccounts = false;

    public static function canAccess(): bool
    {
        return app(LegacyRkaDetailExchange::class)->canImport();
    }

    private function service(): LegacyRkaDetailExchange { return app(LegacyRkaDetailExchange::class); }

    public function updatedUnitId(): void { $this->clearPreview(); }
    public function updatedFile(): void { $this->clearPreview(); }

    private function clearPreview(): void
    {
        $this->reset('preview','previewUnit','mapping','acceptMixed','acceptRounding','createAccounts');
        $this->resetValidation();
    }

    private function categories(): array
    {
        if (!$this->unitId) return [];
        $existing=RkaEntry::where('unit_nama',(string)$this->unitId)->distinct()->pluck('category_id')->all();
        return array_diff_key(RkaEntryAccess::writableCategories($this->unitId),array_fill_keys($existing,true));
    }

    public function inspect(): void
    {
        abort_unless(static::canAccess(),403);
        $this->clearPreview();
        $this->validate(['unitId'=>'required|integer|exists:units,id','file'=>'required|file|mimes:xlsx|max:10240']);
        $this->preview=$this->service()->preview($this->file);
        $this->previewUnit=$this->unitId;
        $categories=$this->categories();
        foreach ($this->preview['groups'] as $group) {
            $matches=array_keys(array_filter($categories,fn($name)=>mb_strtolower(trim($name))===mb_strtolower(trim($group['name']))));
            $this->mapping[$group['id']]=count($matches)===1?(int)$matches[0]:null;
        }
    }

    public function downloadTemplate()
    {
        return $this->service()->template();
    }

    // "commit" is reserved by Livewire 4 as an alias for its transport action.
    public function importDetailWorkbook(): void
    {
        abort_unless(static::canAccess(),403);
        $this->validate(['unitId'=>'required|integer|exists:units,id','file'=>'required|file|mimes:xlsx|max:10240']);
        if (!$this->preview || $this->previewUnit!==$this->unitId) {
            throw ValidationException::withMessages(['file'=>'Periksa ulang berkas dan unit tujuan sebelum mengimpor.']);
        }
        $mapping=[];
        foreach ($this->mapping as $id=>$category) $mapping[]=['group_id'=>$id,'category_id'=>$category];
        $result=$this->service()->import($this->file,$this->unitId,$mapping,$this->acceptMixed,
            $this->preview['fingerprint'],$this->acceptRounding,$this->createAccounts,$this->preview['missing_accounts']);
        $this->reset('file');
        $this->clearPreview();
        Notification::make()->success()->title($result['created'].' baris RKA dibuat.')
            ->body('Total Rp '.\App\Support\RkaDecimal::display($result['total']).' · '.$result['accounts_created'].' akun baru.')->send();
        $this->redirect(RkaResource::getUrl('index'));
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(),403);
        return ['units'=>Unit::orderBy('nama')->pluck('nama','id')->all(),'categories'=>$this->categories()];
    }
}
