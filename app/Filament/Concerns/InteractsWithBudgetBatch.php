<?php

namespace App\Filament\Concerns;

use App\Models\RkaPlatform\{BudgetLine,Cycle};
use App\Services\RkaPlatform\{BudgetActivityPlan,BudgetDetail,BudgetDraftService,BudgetPeriodPlan,BudgetTableTotals};
use App\Support\RkaDecimal;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\{DB,Validator};
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** Bounded edit session over the selected existing drafts, not a second data source. */
trait InteractsWithBudgetBatch
{
    public array $batchSelected=[];
    #[Locked]
    public array $batchIds=[];
    #[Locked]
    public array $batchSnapshots=[];
    public array $batchRows=[];
    public string $batchPaste='';
    #[Locked]
    public bool $sheetMode=false;
    #[Locked]
    public int $sheetSequence=0;
    private const SHEET_LIMIT=100;

    private function assertCanOpenSheet(): void
    {
        abort_unless($this->budgetView==='monthly' && !$this->monthlyEditId && !$this->authorOpen
            && !$this->batchSnapshots && !$this->reviewMode,422);
    }

    private function visibleSheetLines(Cycle $cycle)
    {
        $last=max(1,(int)ceil($this->query($cycle)->count()/$this->budgetPageSize));
        return collect(BudgetTableTotals::displayRows($this->pageLines($cycle,$last)))
            ->where('type','line')->pluck('reference');
    }

    private function sheetSnapshot(BudgetLine $line): array
    {
        $d=BudgetDetail::effective($line->metadata,$line->amount);
        return ['hash'=>BudgetDraftService::fingerprint($line),'name'=>$line->name,'unit'=>$line->unit_id,
            'category'=>$line->category,'group'=>$d['group'],'subgroup'=>$d['subgroup']];
    }

    private function sheetRow(Cycle $cycle,BudgetLine $line): array
    {
        $plan=BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount);
        if ($plan===null && BudgetPeriodPlan::hasSchedule($line->period_amounts)) {
            throw ValidationException::withMessages(['batchSelected'=>'Rencana lama pada '.$line->name.' tidak valid. Koreksi rincian tersebut terlebih dahulu.']);
        }
        $d=BudgetDetail::effective($line->metadata,$line->amount);
        return ['fields'=>[
            'lineName'=>$line->name,'lineAccountCode'=>$line->account_code??'',
            'lineGroup'=>$d['group'],'lineSubgroup'=>$d['subgroup'],'lineMeasure'=>$d['measure'],
            'lineCalculationMode'=>$d['quantity']!==''?'quantity_price':'manual','lineQuantity'=>$d['quantity'],
            'lineUnitPrice'=>$d['unit_price'],'lineAmount'=>$line->amount,
        ],'months'=>$plan??array_fill_keys(array_keys(BudgetPeriodPlan::months($cycle)),'')];
    }

    private function loadExistingSheet(Cycle $cycle,iterable $lines): void
    {
        $ids=[]; $snapshots=[]; $rows=[];
        foreach ($lines as $line) {
            $line=app(BudgetDraftService::class)->editable($cycle,(int)auth()->id(),$line->id);
            $ids[]=$line->id;
            $snapshots[$line->id]=$this->sheetSnapshot($line);
            $rows[$line->id]=$this->sheetRow($cycle,$line);
        }
        $this->batchIds=$ids;
        $this->batchSnapshots=$snapshots;
        $this->batchRows=$rows;
        $this->batchPaste='';
        $this->resetValidation();
    }

    public function beginSheet(): void
    {
        $this->assertCanOpenSheet();
        $cycle=$this->cycle();
        $lines=$this->visibleSheetLines($cycle)->where('status','draft');
        if ($lines->isEmpty()) {
            $scope=$this->newSheetScope();
            $this->sheetMode=true;
            $this->appendNewSheetRow($scope);
            return;
        }
        $this->loadExistingSheet($cycle,$lines);
        $this->sheetMode=true;
    }

    private function newSheetScope(?string $reference=null): array
    {
        $cycle=$this->cycle();
        $member=$this->membership();
        if ($reference!==null) {
            abort_unless(isset($this->batchSnapshots[$reference]),404);
            $source=$this->batchSnapshots[$reference];
            $unit=$source['unit'];
            $category=$source['category'];
            $fields=Validator::make(['fields'=>$this->batchRows[$reference]['fields']??null],[
                'fields'=>'required|array','fields.lineGroup'=>'nullable|string|max:120','fields.lineSubgroup'=>'nullable|string|max:120',
            ])->validate()['fields'];
            $group=trim($fields['lineGroup']??'');
            $subgroup=trim($fields['lineSubgroup']??'');
        } else {
            if ($this->isFinance($member) && !ctype_digit($this->unitFilter) && $this->unitFilter!=='unassigned') {
                throw ValidationException::withMessages(['batch'=>'Pilih satu unit sebelum menambah baris, atau tambah dari baris yang sudah ada.']);
            }
            $unit=$this->isFinance($member)?(ctype_digit($this->unitFilter)?(int)$this->unitFilter:null):(int)$member->unit_id;
            $category=$this->categoryFilter;
            $group=$subgroup='';
        }
        $scope=app(BudgetDraftService::class)->scope($cycle,(int)auth()->id(),$unit);
        if ($category==='' || !in_array($category,$this->categoryOptions($cycle),true)
            || ($scope['restricted'] && !in_array($category,$scope['categories'],true))) {
            throw ValidationException::withMessages(['batch'=>'Pilih kategori anggaran yang valid sebelum menambah baris.']);
        }
        return compact('unit','category','group','subgroup');
    }

    private function appendNewSheetRow(array $scope,?array $row=null,array $activity=[]): void
    {
        abort_if(count($this->batchIds)>=self::SHEET_LIMIT,422);
        $id='new-'.(++$this->sheetSequence);
        $this->batchIds[]=$id;
        $this->batchSnapshots[$id]=$scope+['hash'=>null,'name'=>'','activity'=>$activity];
        $this->batchRows[$id]=$row??['fields'=>[
            'lineName'=>'','lineAccountCode'=>'','lineGroup'=>$scope['group'],'lineSubgroup'=>$scope['subgroup'],
            'lineCalculationMode'=>'manual','lineMeasure'=>'','lineQuantity'=>'','lineUnitPrice'=>'','lineAmount'=>'',
        ],'months'=>array_fill_keys(array_keys(BudgetPeriodPlan::months($this->cycle())),'')];
    }

    public function appendSheetRow(?string $reference=null): void
    {
        abort_unless($this->sheetMode && $this->batchSnapshots && !$this->reviewMode,403);
        $this->resetValidation();
        $this->appendNewSheetRow($this->newSheetScope($reference));
    }

    /** Reserve unsaved rows for a rectangular paste, using server-resolved source scope. */
    public function extendSheet(string $reference,int $count): bool
    {
        abort_unless($this->sheetMode && $this->batchSnapshots && !$this->reviewMode,403);
        if ($count<1 || count($this->batchIds)+$count>self::SHEET_LIMIT) {
            throw ValidationException::withMessages(['batch'=>'Maksimal 100 baris dalam satu sesi edit.']);
        }
        $scope=$this->newSheetScope($reference);
        $this->resetValidation();
        for ($i=0;$i<$count;$i++) $this->appendNewSheetRow($scope);
        return true;
    }

    public function discardSheetRow(string $id): void
    {
        abort_unless($this->sheetMode && isset($this->batchSnapshots[$id]) && $this->batchSnapshots[$id]['hash']===null,403);
        unset($this->batchRows[$id],$this->batchSnapshots[$id]);
        $this->batchIds=array_values(array_filter($this->batchIds,fn($key)=>$key!==$id));
        if (!$this->batchIds) $this->cancelBatch();
        $this->resetValidation();
    }

    /** Copy the complete source subtree, independent of page/search/status filter. Preview only. */
    public function duplicateSheetGroup(int $id,int $depth): void
    {
        $this->assertCanOpenSheet();
        $cycle=$this->cycle();
        $reference=$this->query($cycle)->findOrFail($id);
        $path=BudgetDetail::path($reference->metadata);
        abort_unless($depth>0 && $depth<=count($path),422);
        $prefix=array_slice($path,0,$depth);
        $scope=app(BudgetDraftService::class)->scope($cycle,(int)auth()->id(),$reference->unit_id);
        if ($scope['restricted'] && !in_array($reference->category,$scope['categories'],true)) {
            throw ValidationException::withMessages(['batch'=>'Kategori sumber tidak aktif.']);
        }
        $sources=[]; $siblings=[];
        foreach (BudgetLine::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)
            ->where('unit_id',$reference->unit_id)->where('category',$reference->category)->lazyById(250) as $line) {
            $p=BudgetDetail::path($line->metadata);
            if (count($p)>=$depth && array_slice($p,0,$depth-1)===array_slice($prefix,0,$depth-1)) $siblings[$p[$depth-1]]=true;
            if (array_slice($p,0,$depth)!==$prefix) continue;
            $sources[]=$line;
            if (count($sources)>self::SHEET_LIMIT) throw ValidationException::withMessages(['batch'=>'Kelompok melebihi 100 rincian. Gunakan ekspor/impor untuk kelompok yang lebih besar.']);
        }
        abort_unless($sources,404);
        $label=end($prefix);
        $copy=$label.' (Salinan)';
        for ($i=2;isset($siblings[$copy]);$i++) $copy=$label.' (Salinan '.$i.')';
        $copies=[];
        foreach ($sources as $line) {
            $row=$this->sheetRow($cycle,$line);
            $p=BudgetDetail::path($line->metadata);
            $p[$depth-1]=$copy;
            $group=array_shift($p)??'';
            $subgroup=implode(' / ',$p);
            if (mb_strlen($group)>120 || mb_strlen($subgroup)>120) throw ValidationException::withMessages(['batch'=>'Nama jalur salinan terlalu panjang. Pendekkan nama kelompok terlebih dahulu.']);
            $row['fields']['lineGroup']=$group;
            $row['fields']['lineSubgroup']=$subgroup;
            $raw=$line->metadata[BudgetActivityPlan::KEY]??null;
            $activity=BudgetActivityPlan::read($cycle,$raw);
            if ($raw!==null && $activity===null) throw ValidationException::withMessages(['batch'=>'Jadwal kegiatan sumber tidak valid.']);
            $copies[]=[['unit'=>$line->unit_id,'category'=>$line->category,'group'=>$group,'subgroup'=>$subgroup],$row,$activity??[]];
        }
        $this->sheetMode=true;
        $this->batchSelected=[];
        foreach ($copies as [$target,$row,$activity]) $this->appendNewSheetRow($target,$row,$activity);
        $this->resetValidation();
    }


    public function beginBatch(): void
    {
        $this->assertCanOpenSheet();
        $selected=Validator::make(['selected'=>$this->batchSelected],[
            'selected'=>'required|array|min:1|max:20','selected.*'=>'required|integer|distinct|min:1',
        ])->validate()['selected'];
        $selected=array_map('intval',$selected);
        $cycle=$this->cycle();
        $visible=$this->visibleSheetLines($cycle)->filter(fn($line)=>in_array($line->id,$selected,true));
        abort_unless($visible->count()===count($selected),404);
        $this->loadExistingSheet($cycle,$visible);
    }

    public function applyBatchPaste(): void
    {
        abort_unless($this->batchSnapshots,403);
        $this->resetValidation();
        $months=array_keys(BudgetPeriodPlan::months($this->cycle()));
        if (!$months || strlen($this->batchPaste)>30000) {
            throw ValidationException::withMessages(['batchPaste'=>'Gunakan blok bulan yang valid, maksimal 30 KB.']);
        }
        $rows=preg_split('/\r\n|\r|\n/',rtrim($this->batchPaste,"\r\n"));
        if (count($rows)!==count($this->batchIds)) {
            throw ValidationException::withMessages(['batchPaste'=>'Jumlah baris Excel harus sama dengan jumlah baris yang dipilih.']);
        }
        $plans=[];
        foreach ($this->batchIds as $index=>$id) {
            $values=explode("\t",$rows[$index]);
            if (count($values)!==count($months)) {
                throw ValidationException::withMessages(['batchPaste'=>'Baris '.($index+1).' harus berisi tepat '.count($months).' sel bulan.']);
            }
            foreach ($months as $i=>$month) {
                try {
                    $plans[$id][$month]=trim($values[$i])===''?'0.00':RkaDecimal::sheetInput(trim($values[$i]),'batchPaste');
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['batchPaste'=>'Nominal baris '.($index+1).', bulan '.$month.' tidak valid. Gunakan angka biasa atau format Indonesia.']);
                }
            }
        }
        foreach ($plans as $id=>$plan) $this->batchRows[$id]['months']=$plan;
        $this->batchPaste='';
    }

    public function saveBatch(): void
    {
        abort_unless($this->batchSnapshots && !$this->reviewMode,403);
        $this->resetValidation();
        $cycle=$this->cycle();
        $ids=$this->batchIds;
        if (count($this->batchRows)!==count($ids) || array_diff($ids,array_keys($this->batchRows))) {
            throw ValidationException::withMessages(['batch'=>'Pilihan baris berubah. Buka kembali edit beberapa baris.']);
        }
        $inputs=[];
        foreach ($ids as $i=>$id) {
            try {
                $row=Validator::make(['row'=>$this->batchRows[$id]],[
                    'row'=>'required|array','row.fields'=>'required|array','row.months'=>'present|array|max:24',
                ])->validate()['row'];
                $fields=$row['fields'];
                if (!$this->sheetMode) $fields=array_replace($fields,['lineGroup'=>$this->batchSnapshots[$id]['group'],
                    'lineSubgroup'=>$this->batchSnapshots[$id]['subgroup']]);
                foreach (['lineAmount'=>2,'lineQuantity'=>4,'lineUnitPrice'=>4] as $key=>$scale) {
                    if (array_key_exists($key,$fields)) $fields[$key]=RkaDecimal::sheetInput($fields[$key],$key,$scale);
                }
                $amounts=[];
                foreach ($row['months'] as $month=>$value) $amounts[$month]=RkaDecimal::sheetInput($value,'linePeriods');
                $inputs[$id]=$this->inlineInput($fields,$amounts);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['batch'=>'Baris '.($i+1).' — '.collect($e->errors())->flatten()->first()]);
            }
        }
        // One transaction covers every row, including its existing maker-history audit.
        // Keep lock acquisition order deterministic; the existing service locks the cycle.
        DB::transaction(function () use ($cycle,$inputs,$ids) {
            $ordered=array_values(array_filter($ids,fn($id)=>$this->batchSnapshots[$id]['hash']!==null));
            sort($ordered,SORT_NUMERIC);
            $ordered=array_merge($ordered,array_values(array_filter($ids,fn($id)=>$this->batchSnapshots[$id]['hash']===null)));
            foreach ($ordered as $id) {
                try {
                    $snapshot=$this->batchSnapshots[$id];
                    $service=app(BudgetDraftService::class);
                    if ($snapshot['hash']===null) {
                        abort_unless($this->sheetMode,403);
                        $input=$inputs[$id]+['lineUnitId'=>$snapshot['unit'],'lineCategory'=>$snapshot['category']];
                        if ($snapshot['activity']??[]) {
                            $input+=['lineActivityMode'=>'explicit','lineActivityMonths'=>$snapshot['activity']];
                        }
                        $service->create($cycle,(int)auth()->id(),$input);
                    } else {
                        $line=$this->query($cycle)->findOrFail($id);
                        $service->update($cycle,(int)auth()->id(),$id,$snapshot['hash'],$inputs[$id]+['lineCategory'=>$line->category]);
                    }
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['batch'=>'Baris '.(array_search($id,$ids,true)+1).' — '.collect($e->errors())->flatten()->first()]);
                }
            }
        });
        $count=count($ids);
        $this->cancelBatch();
        if ($this->isFinance($this->membership())) $this->prepareFinancialDraft();
        Notification::make()->success()->title($count.' baris anggaran disimpan sebagai draf.')->send();
    }

    public function cancelBatch(): void
    {
        $this->reset('batchSelected','batchIds','batchSnapshots','batchRows','batchPaste','sheetMode','sheetSequence');
        $this->resetValidation();
    }
}
