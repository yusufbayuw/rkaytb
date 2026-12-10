<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\InteractsWithBudgetDrafts;
use App\Models\RkaPlatform\{ApprovalRequest, BudgetLine, Cycle, Membership, Organization, Unit};
use App\Services\RkaPlatform\{BudgetActivityPlan, BudgetDetail, BudgetDraftService, BudgetPeriodPlan, BudgetSummaryService, FinancialApprovalService, FinancialReconciliationService, TenantAccess};
use App\Support\RkaDecimal;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

class RkaBudget extends Page implements \Filament\Tables\Contracts\HasTable
{
    use WithFileUploads, InteractsWithBudgetDrafts, \Filament\Tables\Concerns\InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';
    protected static ?string $navigationLabel = 'Anggaran';
    protected static string|\UnitEnum|null $navigationGroup = 'Rencana Kerja & Anggaran';
    protected static ?int $navigationSort = 1;
    protected static ?string $title = 'Anggaran RKA';
    protected string $view = 'filament.pages.rka-budget';

    private const ROLES = ['owner','admin','finance','unit_manager'];
    private const FINANCE = ['owner','admin','finance'];
    private const VIEWS = ['monthly','detail','summary'];
    private const PAGE_SIZE = 50;

    #[Locked]
    public ?int $organizationId = null;
    #[Locked]
    public ?int $cycleId = null;
    #[Locked]
    public string $budgetView = 'monthly';
    #[Locked]
    public int $budgetPage = 1;
    public string $unitFilter = 'all';
    public string $categoryFilter = '';
    public string $statusFilter = '';
    public bool $authorOpen = false;
    #[Locked]
    public string $authorMode = 'draft';
    #[Locked]
    public ?int $monthlyEditId = null;
    #[Locked]
    public string $monthlyFingerprint = '';
    public array $monthlyAmounts = [];
    public string $pasteMonths = '';

    private static function eligibleMemberships()
    {
        return Membership::where('user_id',auth()->id())->where('active',true)->get()
            ->filter(fn ($m)=>count(array_intersect($m->roles ?? [],self::ROLES))>0);
    }

    public static function canAccess(): bool
    {
        return auth()->check() && self::eligibleMemberships()->isNotEmpty();
    }

    public function mount(): void
    {
        $stored = session()->get('rka.budget.view.'.auth()->id(),'monthly');
        $this->budgetView = in_array($stored,self::VIEWS,true)?$stored:'monthly';
        $memberships=self::eligibleMemberships()->sortBy('organization_id');
        $context=session()->get('rka.budget.context.'.auth()->id(),[]);
        $requested=request()->integer('organization') ?: (int)($context['organization']??0);
        $membership=$memberships->firstWhere('organization_id',$requested)??$memberships->first();
        if (!$membership) return;
        $cycle=request()->integer('cycle') ?: ($requested===(int)$membership->organization_id?(int)($context['cycle']??0):0);
        $this->selectOrganization((int)$membership->organization_id);
        if ($cycle && Cycle::where('organization_id',$membership->organization_id)->whereKey($cycle)->exists()) {
            $this->selectCycle($cycle);
        }
    }

    private function access(): TenantAccess { return app(TenantAccess::class); }

    private function membership(): Membership
    {
        abort_unless($this->organizationId,403);
        $this->access()->requireRole($this->organizationId,(int)auth()->id(),self::ROLES);
        return $this->access()->membership($this->organizationId,(int)auth()->id());
    }

    private function cycle(): Cycle
    {
        $this->membership();
        return Cycle::where('organization_id',$this->organizationId)->findOrFail($this->cycleId);
    }

    private function isFinance(Membership $m): bool
    {
        return count(array_intersect($m->roles ?? [],self::FINANCE))>0;
    }

    private function prepareFinancialDraft(): void
    {
        try {
            app(FinancialReconciliationService::class)->prepareIfChanged($this->cycle(),(int)auth()->id());
        } catch (\Throwable $e) { report($e); }
    }

    public function selectOrganization(int $id): void
    {
        $this->access()->requireRole($id,(int)auth()->id(),self::ROLES);
        $this->organizationId = $id;
        $this->cycleId = Cycle::where('organization_id',$id)->orderByDesc('year')->value('id');
        $this->unitFilter = 'all';
        $this->clearContext();
        $this->rememberContext();
    }

    public function selectCycle(int $id): void
    {
        $this->membership();
        Cycle::where('organization_id',$this->organizationId)->findOrFail($id);
        $this->cycleId = $id;
        $this->clearContext();
        $this->rememberContext();
    }

    private function rememberContext(): void
    {
        session()->put('rka.budget.context.'.auth()->id(),['organization'=>$this->organizationId,'cycle'=>$this->cycleId]);
    }

    private function clearContext(): void
    {
        $this->cancelBudgetDraftEdit();
        $this->cancelMonthly();
        $this->reset('budgetFile','budgetImportPreview','budgetImportUnitId','detailInspection','detailMapping','acceptDetailMixed','budgetImportFormat','budgetDraftSearch','categoryFilter','statusFilter','budgetPage','authorOpen','authorMode');
        $this->resetValidation();
        $this->resetDetailTable();
    }

    public function setBudgetView(string $view): void
    {
        abort_unless(in_array($view,self::VIEWS,true),422);
        $this->budgetView = $view;
        session()->put('rka.budget.view.'.auth()->id(),$view);
        $this->cancelMonthly();
        $this->resetDetailTable();
    }

    public function updatedUnitFilter(): void
    {
        $this->clearContext();
    }
    public function updatedCategoryFilter(): void { $this->budgetPage=1; $this->cancelMonthly(); $this->resetDetailTable(); }
    public function updatedStatusFilter(): void { $this->budgetPage=1; $this->cancelMonthly(); $this->resetDetailTable(); }
    public function updatedBudgetDraftSearch(): void { $this->budgetPage=1; $this->cancelMonthly(); $this->resetDetailTable(); }

    private array $detailUnitNames = [];

    private function detailTableQuery()
    {
        if (!$this->cycleId || !$this->organizationId) return BudgetLine::query()->whereRaw('1=0');
        $member=$this->membership();
        if (!$this->isFinance($member) && !Unit::where('organization_id',$this->organizationId)
            ->whereKey($member->unit_id)->where('active',true)->exists()) {
            return BudgetLine::query()->whereRaw('1=0');
        }
        return $this->query($this->cycle());
    }

    private function canWriteDetail(): bool
    {
        if ($this->budgetView!=='detail' || !$this->cycleId || $this->authorOpen || $this->monthlyEditId) return false;
        $cycle=$this->cycle();
        return $cycle->status==='draft' && !ApprovalRequest::where('organization_id',$cycle->organization_id)
            ->where('subject_type','cycle')->where('subject_id',$cycle->id)->where('status','pending')->exists();
    }

    private function detailUnitLabel(BudgetLine $line): string
    {
        if (!$this->detailUnitNames) {
            $this->detailUnitNames=Unit::where('organization_id',$this->cycle()->organization_id)->pluck('name','id')->all();
        }
        return $this->detailUnitNames[$line->unit_id]??'Tanpa unit';
    }

    public function table(\Filament\Tables\Table $table): \Filament\Tables\Table
    {
        $detail=fn(BudgetLine $record)=>BudgetDetail::effective($record->metadata,$record->amount);
        return $table->query(fn()=>$this->detailTableQuery())
            ->heading('Tabel rincian anggaran')->description('Gunakan tampilan Bulanan untuk mengubah alokasi per bulan.')
            ->columns([
                \Filament\Tables\Columns\TextColumn::make('name')->label('Uraian')->searchable()->sortable()
                    ->description(fn(BudgetLine $record)=>implode(' · ',array_filter([$record->account_code,$detail($record)['group'],$detail($record)['subgroup']])))->wrap(),
                \Filament\Tables\Columns\TextColumn::make('unit_label')->label('Unit')->state(fn(BudgetLine $record)=>$this->detailUnitLabel($record)),
                \Filament\Tables\Columns\TextColumn::make('category')->label('Kategori')->sortable()->badge()->color('gray'),
                \Filament\Tables\Columns\TextColumn::make('measure')->label('Satuan')->state(fn(BudgetLine $record)=>$detail($record)['measure']?:'—'),
                \Filament\Tables\Columns\TextColumn::make('quantity')->label('Volume')->state(fn(BudgetLine $record)=>$detail($record)['quantity']?:'—'),
                \Filament\Tables\Columns\TextColumn::make('unit_price')->label('Harga satuan')->state(fn(BudgetLine $record)=>$detail($record)['unit_price']?:'—'),
                \Filament\Tables\Columns\TextColumn::make('amount')->label('Nominal tahunan')->sortable()->alignEnd()->formatStateUsing(fn($state)=>RkaDecimal::display($state)),
                \Filament\Tables\Columns\TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn($state)=>$state==='approved'?'Disetujui':'Draf')->color(fn($state)=>$state==='approved'?'success':'gray'),
            ])->defaultSort('id')->striped()->paginationPageOptions([10,25,50])->emptyStateHeading('Belum ada anggaran sesuai filter')
            ->recordActions([
                \Filament\Actions\Action::make('editDraft')->label('Koreksi rincian')->icon('heroicon-o-pencil-square')
                    ->visible(fn(BudgetLine $record)=>$this->canWriteDetail() && $record->status==='draft')
                    ->action(fn(BudgetLine $record)=>$this->editLine($record->id)),
                \Filament\Actions\Action::make('duplicateDraft')->label('Duplikat')->icon('heroicon-o-document-duplicate')
                    ->visible(fn()=>$this->canWriteDetail())->action(fn(BudgetLine $record)=>$this->duplicateLine($record->id)),
                \Filament\Actions\Action::make('approveDraft')->label('Setujui')->icon('heroicon-o-check-circle')->color('success')
                    ->visible(fn(BudgetLine $record)=>$this->canWriteDetail() && $this->isFinance($this->membership()) && $record->status==='draft' && !$record->isMaker((int)auth()->id()))
                    ->requiresConfirmation()->modalDescription('Setujui versi anggaran yang sedang ditinjau?')
                    ->schema([\Filament\Forms\Components\Hidden::make('fingerprint')->required()])
                    ->fillForm(fn(BudgetLine $record)=>['fingerprint'=>FinancialApprovalService::reviewFingerprint($record,$this->cycle())])
                    ->action(fn(BudgetLine $record,array $data)=>$this->approveLine($record->id,$data['fingerprint'])),
            ]);
    }

    private function resetDetailTable(): void
    {
        if (isset($this->table)) {
            $this->resetTableSearch();
            $this->resetPage();
            $this->flushCachedTableRecords();
        }
        $this->detailUnitNames=[];
    }

    private function query(Cycle $cycle)
    {
        $member = $this->membership();
        $query = BudgetLine::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id);
        if (!$this->isFinance($member)) {
            abort_unless($member->unit_id && Unit::where('organization_id',$cycle->organization_id)
                ->whereKey($member->unit_id)->where('active',true)->exists(),403);
            $query->where('unit_id',$member->unit_id);
        } elseif ($this->unitFilter==='unassigned') {
            $query->whereNull('unit_id');
        } elseif ($this->unitFilter!=='all') {
            abort_unless(ctype_digit($this->unitFilter) && Unit::where('organization_id',$cycle->organization_id)
                ->whereKey((int)$this->unitFilter)->exists(),403);
            $query->where('unit_id',(int)$this->unitFilter);
        }
        if ($this->categoryFilter!=='') $query->where('category',mb_substr($this->categoryFilter,0,80));
        if (in_array($this->statusFilter,['draft','approved'],true)) $query->where('status',$this->statusFilter);
        $this->filterBudgetDraftList($query);
        return $query;
    }

    public function changePage(int $delta): void
    {
        $last = max(1,(int)ceil($this->query($this->cycle())->count()/self::PAGE_SIZE));
        $this->budgetPage = min($last,max(1,$this->budgetPage+max(-1,min(1,$delta))));
        $this->cancelMonthly();
    }

    public function downloadBudgetExport(bool $detail=false)
    {
        $member=$this->membership();
        $unit=$this->isFinance($member)?(ctype_digit($this->unitFilter)?(int)$this->unitFilter:null):(int)$member->unit_id;
        return app(\App\Services\RkaPlatform\BudgetWorkbookExport::class)->download($this->cycle(),(int)auth()->id(),$unit,$detail);
    }

    public function copyPreviousYear(): void
    {
        $member=$this->membership();
        $unit=$this->isFinance($member)?(ctype_digit($this->unitFilter)?(int)$this->unitFilter:null):(int)$member->unit_id;
        $count=app(\App\Services\RkaPlatform\BudgetYearCopy::class)->copy($this->cycle(),(int)auth()->id(),$unit);
        if ($this->isFinance($member)) $this->prepareFinancialDraft();
        Notification::make()->success()->title($count.' rincian tahun lalu disalin sebagai draf.')->send();
    }

    public function openImport(): void
    {
        $this->openAuthor();
        $this->authorMode='import';
    }

    public function closeAuthor(): void
    {
        $this->cancelBudgetDraftEdit();
        $this->reset('budgetFile','budgetImportPreview','detailInspection','detailMapping','acceptDetailMixed','authorOpen','authorMode');
    }

    public function calculatedMonthlyAmount(): ?string
    {
        if (!$this->monthlyEditId) return null;
        try { return BudgetPeriodPlan::revision($this->cycle(),$this->monthlyAmounts)['amount']; }
        catch (ValidationException) { return null; }
    }

    public function openAuthor(): void
    {
        $cycle=$this->cycle();
        $member=$this->membership();
        $unitId=$this->isFinance($member)?(ctype_digit($this->unitFilter)?(int)$this->unitFilter:null):(int)$member->unit_id;
        app(BudgetDraftService::class)->scope($cycle,(int)auth()->id(),$unitId);
        $this->cancelBudgetDraftEdit();
        $this->cancelMonthly();
        $this->lineUnitId=$unitId;
        $this->budgetImportUnitId=$unitId;
        $this->authorMode='draft';
        $this->authorOpen=true;
    }

    public function editLine(int $id): void
    {
        $this->query($this->cycle())->findOrFail($id);
        $this->cancelMonthly();
        $this->beginBudgetDraftEdit($id);
        $this->authorMode='draft';
        $this->authorOpen=true;
    }

    public function beginMonthly(int $id): void
    {
        $cycle=$this->cycle();
        $this->query($cycle)->findOrFail($id);
        $line=app(BudgetDraftService::class)->editable($cycle,(int)auth()->id(),$id);
        $this->cancelBudgetDraftEdit();
        $this->closeAuthor();
        $this->monthlyEditId=$id;
        $this->monthlyFingerprint=BudgetDraftService::fingerprint($line);
        $this->monthlyAmounts=BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount)
            ?? array_fill_keys(array_keys(BudgetPeriodPlan::months($cycle)),'');
        $this->pasteMonths='';
        $this->resetValidation();
    }

    public function applyMonthPaste(): void
    {
        abort_unless($this->monthlyEditId,403);
        app(BudgetDraftService::class)->editable($this->cycle(),(int)auth()->id(),$this->monthlyEditId);
        $months=array_keys(BudgetPeriodPlan::months($this->cycle()));
        $values=preg_split('/\t|\r\n|\r|\n/',rtrim($this->pasteMonths,"\r\n"));
        if (count($values)!==count($months)) {
            throw ValidationException::withMessages(['monthlyAmounts'=>'Salin tepat '.count($months).' sel bulan dari satu baris Excel.']);
        }
        $normalized=[];
        foreach ($months as $i=>$month) $normalized[$month]=trim($values[$i])===''?'0':RkaDecimal::input(trim($values[$i]),'monthlyAmounts');
        $this->monthlyAmounts=$normalized;
        $this->pasteMonths='';
        $this->resetValidation('monthlyAmounts');
    }

    public function saveMonthly(): void
    {
        abort_unless($this->monthlyEditId,403);
        $cycle=$this->cycle();
        $service=app(BudgetDraftService::class);
        $line=$service->editable($cycle,(int)auth()->id(),$this->monthlyEditId);
        $plan=BudgetPeriodPlan::revision($cycle,$this->monthlyAmounts);
        $detail=BudgetDetail::effective($line->metadata,$line->amount);
        $quantityMode=$detail['quantity']!=='';
        if ($quantityMode && bccomp($plan['amount'],$line->amount,2)!==0) {
            throw ValidationException::withMessages(['monthlyAmounts'=>'Total berbeda dari volume × harga. Gunakan Koreksi rincian untuk mengubah dasar perhitungan.']);
        }
        $service->update($cycle,(int)auth()->id(),$line->id,$this->monthlyFingerprint,[
            'lineName'=>$line->name,'lineCategory'=>$line->category,'lineAccountCode'=>$line->account_code,
            'lineGroup'=>$detail['group'],'lineSubgroup'=>$detail['subgroup'],'lineMeasure'=>$detail['measure'],
            'lineCalculationMode'=>$quantityMode?'quantity_price':'manual',
            'lineAmount'=>$plan['amount'],'lineQuantity'=>$detail['quantity'],'lineUnitPrice'=>$detail['unit_price'],
            'linePeriods'=>$plan['periods'],
        ]);
        $this->cancelMonthly();
        if ($this->isFinance($this->membership())) $this->prepareFinancialDraft();
        Notification::make()->success()->title('Rencana bulanan disimpan sebagai draf.')->send();
    }

    public function cancelMonthly(): void
    {
        $this->reset('monthlyEditId','monthlyFingerprint','monthlyAmounts','pasteMonths');
        $this->resetValidation('monthlyAmounts');
    }

    public function approveLine(int $id,string $expected): void
    {
        $cycle=$this->cycle();
        $line=$this->query($cycle)->findOrFail($id);
        app(FinancialApprovalService::class)->approveBudget($line,(int)auth()->id(),$expected);
        $this->prepareFinancialDraft();
        Notification::make()->success()->title('Anggaran disetujui.')->send();
    }

    public function duplicateLine(int $id): void
    {
        $cycle=$this->cycle();
        $line=$this->query($cycle)->findOrFail($id);
        $this->openAuthor();
        $d=BudgetDetail::effective($line->metadata,$line->amount);
        $this->lineName=mb_substr($line->name,0,170).' (Salinan)';
        $this->lineCategory=$line->category;
        $this->lineUnitId=$line->unit_id;
        $this->lineAccountCode=$line->account_code??'';
        $this->lineGroup=$d['group'];
        $this->lineSubgroup=$d['subgroup'];
        $this->lineMeasure=$d['measure'];
        $this->lineCalculationMode=$d['quantity']===''?'manual':'quantity_price';
        $this->lineQuantity=$d['quantity'];
        $this->lineUnitPrice=$d['unit_price'];
        $this->lineAmount=$line->amount;
        $periods=BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount);
        if ($periods===null && BudgetPeriodPlan::hasSchedule($line->period_amounts)) {
            $this->authorOpen=false;
            throw ValidationException::withMessages(['budgetDraft'=>'Rencana lama tidak valid. Koreksi sebelum menduplikasi.']);
        }
        $this->linePeriods=$periods??[];
        $activity=BudgetActivityPlan::read($cycle,$line->metadata[BudgetActivityPlan::KEY]??null);
        $this->lineActivityMode=$activity?'explicit':'none';
        $this->lineActivityMonths=$activity??[];
    }

    protected function getViewData(): array
    {
        $orgs=Organization::whereIn('id',self::eligibleMemberships()->pluck('organization_id'))->orderBy('name')->get();
        $data=['organizations'=>$orgs,'cycles'=>collect(),'units'=>collect(),'org'=>null,'cycleCurrent'=>null,'isFinance'=>false,
            'canWrite'=>false,'budgetCategories'=>[],'months'=>[],'lines'=>collect(),'summary'=>[],'totalRows'=>0,'lastPage'=>1,'unitNames'=>[]];
        if (!$this->organizationId) return $data;
        $member=$this->membership();
        $finance=$this->isFinance($member);
        $data['org']=$orgs->firstWhere('id',$this->organizationId);
        $data['isFinance']=$finance;
        $data['cycles']=Cycle::where('organization_id',$this->organizationId)->orderByDesc('year')->get();
        $data['units']=Unit::where('organization_id',$this->organizationId)
            ->when(!$finance,fn($q)=>$q->whereKey($member->unit_id??0))->orderBy('name')->get();
        $data['unitNames']=$data['units']->pluck('name','id')->all();
        if (!$this->cycleId) return $data;
        $cycle=$data['cycleCurrent']=$this->cycle();
        $data['canWrite']=$cycle->status==='draft' && !ApprovalRequest::where('organization_id',$cycle->organization_id)
            ->where('subject_type','cycle')->where('subject_id',$cycle->id)->where('status','pending')->exists();
        $profile=BudgetSummaryService::profileFor($cycle)??[];
        $data['budgetCategories']=array_values(array_unique(array_merge($profile['income_categories']??[],$profile['expense_categories']??[])));
        $data['months']=BudgetPeriodPlan::months($cycle);
        if (!$finance && !$data['units']->where('active',true)->count()) return $data;
        $query=$this->query($cycle);
        $data['totalRows']=$query->count();
        $data['lastPage']=max(1,(int)ceil($data['totalRows']/self::PAGE_SIZE));
        // Subtotals are across the entire filtered selection, never just a page.
        if ($this->budgetView==='summary') {
            foreach ($query->cursor() as $line) {
                $key=json_encode([$line->category,$line->unit_id]);
                $row=$data['summary'][$key]??['category'=>$line->category,'unit'=>$line->unit_id,'count'=>0,'draft'=>'0.00','approved'=>'0.00','missing'=>0];
                $row['count']++;
                if (in_array($line->status,['draft','approved'],true)) $row[$line->status]=bcadd($row[$line->status],$line->amount,2);
                if (BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount)===null) $row['missing']++;
                $data['summary'][$key]=$row;
            }
            uasort($data['summary'],fn($a,$b)=>[$a['unit'],$a['category']]<=>[$b['unit'],$b['category']]);
        } elseif ($this->budgetView==='monthly') {
            $data['lines']=$query->orderBy('unit_id')->orderBy('category')->orderBy('metadata->budget_detail->group')
                ->orderBy('metadata->budget_detail->subgroup')->orderBy('id')
                ->forPage(min($this->budgetPage,$data['lastPage']),self::PAGE_SIZE)->get();
        }
        return $data;
    }
}
