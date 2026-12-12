<?php

namespace App\Filament\Concerns;

use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** Shared authoring actions; all financial writes use the same scoped services. */
trait InteractsWithBudgetDrafts
{
    public string $lineName = '';
    public string $lineAccountCode = '';
    public string $lineGroup = '';
    public string $lineSubgroup = '';
    public string $lineMeasure = '';
    public string $lineCalculationMode = 'manual';
    public string $lineQuantity = '';
    public string $lineUnitPrice = '';
    public string $lineCategory = 'operational';
    public string $lineAmount = '';
    public array $linePeriods = [];
    public string $lineActivityMode = 'none';
    public array $lineActivityMonths = [];
    public ?int $lineUnitId = null;
    #[Locked]
    public ?int $editBudgetDraftId = null;
    #[Locked]
    public string $editBudgetDraftHash = '';
    public string $budgetDraftSearch = '';
    public $budgetFile = null;
    public ?int $budgetImportUnitId = null;
    #[Locked]
    public array $budgetImportPreview = [];
    public string $budgetImportFormat = 'standard';
    #[Locked]
    public array $detailInspection = [];
    public array $detailMapping = [];
    public bool $acceptDetailMixed = false;


    private function nativeBudgetAllowed(): bool
    {
        return $this->organizationId && $this->cycleId && $this->access()->hasRole(
            $this->cycle()->organization_id,(int)auth()->id(),['owner','admin','finance','unit_manager']);
    }

    private function nativeBudgetFinance(): bool
    {
        return $this->nativeBudgetAllowed() && $this->access()->hasRole(
            $this->cycle()->organization_id,(int)auth()->id(),['owner','admin','finance']);
    }

    public function budgetDraftForm(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        return $schema->components([
            \Filament\Forms\Components\TextInput::make('lineName')->label('Nama anggaran')->placeholder('Nama anggaran')
                ->id('budget-draft-name')->required()->maxLength(180)->columnSpanFull(),
            ...($this->nativeBudgetFinance()?[
                \Filament\Forms\Components\TextInput::make('lineCategory')->label('Kategori anggaran')->placeholder('Kategori anggaran')
                    ->required()->visible(fn()=>!$this->editBudgetDraftId),
            ]:[
                \Filament\Forms\Components\Select::make('lineCategory')->label('Kategori anggaran')->options(function () {
                    $p=\App\Services\RkaPlatform\BudgetSummaryService::profileFor($this->cycle())??[];
                    $codes=array_merge($p['income_categories']??[],$p['expense_categories']??[]);
                    return array_combine($codes,$codes);
                })->placeholder('Pilih kategori')->required()->visible(fn()=>!$this->editBudgetDraftId),
            ]),
            \Filament\Forms\Components\Select::make('lineCalculationMode')->label('Cara menghitung')->options([
                'manual'=>'Nominal langsung','quantity_price'=>'Volume × harga satuan',
            ])->selectablePlaceholder(false)->required()->live(),
            \Filament\Forms\Components\TextInput::make('lineMeasure')->label('Satuan')->placeholder('Paket')
                ->visible(fn()=>$this->lineCalculationMode==='quantity_price'),
            \Filament\Forms\Components\TextInput::make('lineQuantity')->label('Volume')->inputMode('decimal')->live(onBlur:true)
                ->visible(fn()=>$this->lineCalculationMode==='quantity_price'),
            \Filament\Forms\Components\TextInput::make('lineUnitPrice')->label('Harga satuan')->inputMode('decimal')->live(onBlur:true)
                ->visible(fn()=>$this->lineCalculationMode==='quantity_price'),
            \Filament\Forms\Components\TextInput::make('lineAmount')->label('Nominal')->placeholder('Nominal')->numeric()->minValue(0)->step('0.01')
                ->visible(fn()=>$this->lineCalculationMode!=='quantity_price'),
            \Filament\Forms\Components\Select::make('lineUnitId')->label('Unit anggaran')->placeholder('Tanpa unit')
                ->options(fn()=>\App\Models\RkaPlatform\Unit::where('organization_id',$this->cycle()->organization_id)->where('active',true)->orderBy('name')->pluck('name','id')->all())
                ->visible(fn()=>$this->nativeBudgetFinance() && !$this->editBudgetDraftId),
        ])->columns(2)->hidden(fn()=>!$this->nativeBudgetAllowed());
    }

    public function budgetAccountForm(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        return $schema->components([
            \Filament\Forms\Components\TextInput::make('lineAccountCode')->label('Kode akun'),
            \Filament\Forms\Components\TextInput::make('lineGroup')->label('Kelompok'),
            \Filament\Forms\Components\TextInput::make('lineSubgroup')->label('Subkelompok')->helperText('Pisahkan tingkat tambahan dengan / (spasi di kedua sisi), misalnya Gedung / Lantai 3.'),
        ])->columns(3)->hidden(fn()=>!$this->nativeBudgetAllowed());
    }

    public function budgetPeriodForm(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        return $schema->components(function () {
            if (!$this->nativeBudgetAllowed()) return [];
            $fields=[];
            foreach (\App\Services\RkaPlatform\BudgetPeriodPlan::months($this->cycle()) as $month=>$label) {
                $fields[]=\Filament\Forms\Components\TextInput::make('linePeriods.'.$month)->label($label)
                    ->id('line-period-'.$month)->inputMode('decimal')->maxLength(18)->placeholder('0');
            }
            return $fields;
        })->columns(['default'=>2,'sm'=>3,'lg'=>4]);
    }

    public function budgetActivityForm(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        return $schema->components([
            \Filament\Forms\Components\Select::make('lineActivityMode')->label('Jadwal kegiatan')->options([
                'none'=>'Tidak ditetapkan','budget'=>'Salin bulan alokasi anggaran saat simpan','explicit'=>'Pilih bulan pelaksanaan',
            ])->selectablePlaceholder(false)->required()->live(),
            \Filament\Forms\Components\CheckboxList::make('lineActivityMonths')->label('Bulan pelaksanaan')
                ->options(fn()=>collect(\App\Services\RkaPlatform\BudgetPeriodPlan::months($this->cycle()))->mapWithKeys(fn($label,$month)=>[$month=>'Kegiatan '.$month])->all())
                ->columns(['default'=>2,'sm'=>3,'lg'=>4])->visible(fn()=>$this->lineActivityMode==='explicit'),
        ])->hidden(fn()=>!$this->nativeBudgetAllowed());
    }

    public function addBudget(): void
    {
        $this->resetValidation();
        $cycle = $this->cycle();
        $finance = $this->access()->hasRole($cycle->organization_id, (int)auth()->id(), ['owner','admin','finance']);
        $service = app(\App\Services\RkaPlatform\BudgetDraftService::class);
        $input = [
            'lineName' => $this->lineName, 'lineCategory' => $this->lineCategory,
            'lineUnitId' => $this->lineUnitId, 'lineAccountCode' => $this->lineAccountCode,
            'lineGroup' => $this->lineGroup, 'lineSubgroup' => $this->lineSubgroup, 'lineMeasure' => $this->lineMeasure,
            'lineCalculationMode' => $this->lineCalculationMode, 'lineAmount' => $this->lineAmount,
            'lineQuantity' => $this->lineQuantity, 'lineUnitPrice' => $this->lineUnitPrice, 'linePeriods' => $this->linePeriods,
            'lineActivityMode'=>$this->lineActivityMode,'lineActivityMonths'=>$this->lineActivityMonths,
        ];
        $editing = $this->editBudgetDraftId !== null;
        if ($editing) {
            $service->update($cycle, (int) auth()->id(), $this->editBudgetDraftId, $this->editBudgetDraftHash, $input);
            $this->cancelBudgetDraftEdit();
        } else {
            $service->create($cycle, (int) auth()->id(), $input);
            $this->reset('lineName', 'lineAmount', 'linePeriods', 'lineActivityMode', 'lineActivityMonths', 'lineAccountCode', 'lineQuantity', 'lineUnitPrice');
        }
        // Finance refreshes the draft reconciliation; unit submissions stay draft until finance approval.
        if ($finance) $this->prepareFinancialDraft();
        \Filament\Notifications\Notification::make()->success()->title($editing ? 'Koreksi draf disimpan.' : 'Baris anggaran draft dibuat.')->send();
    }

    public function beginBudgetDraftEdit(int $id): void
    {
        $cycle = $this->cycle();
        $line = app(\App\Services\RkaPlatform\BudgetDraftService::class)->editable($cycle, (int) auth()->id(), $id);
        $detail = \App\Services\RkaPlatform\BudgetDetail::effective($line->metadata, $line->amount);
        $this->editBudgetDraftId = (int) $line->id;
        $this->editBudgetDraftHash = \App\Services\RkaPlatform\BudgetDraftService::fingerprint($line);
        $this->lineName = $line->name;
        $this->lineCategory = $line->category;
        $this->lineUnitId = $line->unit_id;
        $this->lineAccountCode = $line->account_code ?? '';
        $this->lineGroup = $detail['group'];
        $this->lineSubgroup = $detail['subgroup'];
        $this->lineMeasure = $detail['measure'];
        $this->lineCalculationMode = $detail['quantity'] === '' ? 'manual' : 'quantity_price';
        $this->lineQuantity = $detail['quantity'];
        $this->lineUnitPrice = $detail['unit_price'];
        $this->lineAmount = $line->amount;
        $this->linePeriods = \App\Services\RkaPlatform\BudgetPeriodPlan::read($cycle, $line->period_amounts, $line->amount) ?? ($line->period_amounts ?? []);
        $raw = $line->metadata[\App\Services\RkaPlatform\BudgetActivityPlan::KEY] ?? null;
        $this->lineActivityMode = $raw === null ? 'none' : 'explicit';
        $this->lineActivityMonths = \App\Services\RkaPlatform\BudgetActivityPlan::read($cycle,$raw) ?? [];

        $this->resetValidation();
        $this->dispatch('rka-budget-draft-editing');
    }

    public function cancelBudgetDraftEdit(): void
    {
        $this->reset('editBudgetDraftId','editBudgetDraftHash','lineName','lineCategory','lineUnitId','lineAmount','linePeriods','lineActivityMode','lineActivityMonths',
            'lineAccountCode','lineGroup','lineSubgroup','lineMeasure','lineCalculationMode','lineQuantity','lineUnitPrice');
        $this->resetValidation();
    }

    private function filterBudgetDraftList($query): void
    {
        $search = trim(mb_substr($this->budgetDraftSearch, 0, 180));
        if ($search !== '') {
            $query->where(fn ($q) => $q->where('name','like','%'.$search.'%')->orWhere('account_code','like','%'.$search.'%'));
        }
    }

    public function calculatedLineAmount(): ?string
    {
        if ($this->lineCalculationMode !== 'quantity_price') return null;
        try {
            return \App\Services\RkaPlatform\BudgetDetail::amount('quantity_price', '', $this->lineQuantity, $this->lineUnitPrice);
        } catch (ValidationException) {
            return null;
        }
    }

    public function updatedBudgetFile(): void
    {
        $this->clearBudgetImportPreview();
        $this->resetValidation('budgetFile');
    }

    public function updatedBudgetImportUnitId(): void
    {
        $this->clearBudgetImportPreview();
        $this->resetValidation();
    }

    public function updatedBudgetImportFormat(): void
    {
        $this->clearBudgetImportPreview();
        $this->reset('budgetFile');
        $this->resetValidation();
    }

    public function updatedDetailMapping(): void { $this->budgetImportPreview=[]; }
    public function updatedAcceptDetailMixed(): void { $this->budgetImportPreview=[]; }

    private function clearBudgetImportPreview(): void
    {
        $this->reset('budgetImportPreview','detailInspection','detailMapping','acceptDetailMixed');
    }

    public function inspectDetailImport(): void
    {
        $this->clearBudgetImportPreview();
        $this->resetValidation();
        $this->validate(['budgetFile'=>'required|file|mimes:xlsx|max:5120']);
        $this->detailInspection=app(\App\Services\RkaPlatform\DetailBudgetFormat::class)->inspect(
            $this->cycle(),(int)auth()->id(),$this->budgetImportUnitId,$this->budgetFile);
        $profile=\App\Services\RkaPlatform\BudgetSummaryService::profileFor($this->cycle())??[];
        $categories=array_merge($profile['income_categories']??[],$profile['expense_categories']??[]);
        foreach ($this->detailInspection['groups'] as $group) {
            $matches=array_values(array_filter($categories,fn($c)=>mb_strtolower($c)===mb_strtolower($group['name'])));
            $this->detailMapping[$group['id']]=count($matches)===1?$matches[0]:'';
        }
    }

    public function downloadBudgetTemplate()
    {
        return app(\App\Services\RkaPlatform\BudgetSpreadsheetImporter::class)
            ->template($this->cycle(), (int) auth()->id(), $this->budgetImportUnitId);
    }

    public function previewBudgetImport(): void
    {
        $this->budgetImportPreview = [];
        $this->resetValidation();
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance','unit_manager']);
        $this->validate(['budgetFile' => 'required|file|mimes:xlsx|max:5120']);
        $this->budgetImportPreview = app(\App\Services\RkaPlatform\BudgetSpreadsheetImporter::class)
            ->preview($cycle, (int) auth()->id(), $this->budgetImportUnitId, $this->budgetFile,
                $this->budgetImportFormat==='detail'?$this->detailMapping:null,$this->acceptDetailMixed);
    }

    public function commitBudgetImport(): void
    {
        $cycle = $this->cycle();
        $this->access()->requireRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance','unit_manager']);
        $this->resetValidation();
        $this->validate(['budgetFile' => 'required|file|mimes:xlsx|max:5120']);
        $count = app(\App\Services\RkaPlatform\BudgetSpreadsheetImporter::class)
            ->commit($cycle, (int) auth()->id(), $this->budgetImportUnitId, $this->budgetFile,
                $this->budgetImportPreview['fingerprint'] ?? '',
                $this->budgetImportFormat==='detail'?$this->detailMapping:null,$this->acceptDetailMixed);
        $this->reset('budgetFile');
        $this->clearBudgetImportPreview();
        if ($this->access()->hasRole($cycle->organization_id, (int) auth()->id(), ['owner','admin','finance'])) {
            $this->prepareFinancialDraft();
        }
        \Filament\Notifications\Notification::make()->success()->title($count.' rincian anggaran diimpor sebagai draf.')->send();
    }

}
