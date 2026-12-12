<?php

namespace App\Filament\Concerns;

use App\Models\RkaPlatform\BudgetLine;
use App\Services\RkaPlatform\{BudgetDetail,BudgetDraftService,BudgetPeriodPlan,BudgetTableTotals};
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

    public function beginBatch(): void
    {
        abort_unless($this->budgetView==='monthly' && !$this->monthlyEditId && !$this->authorOpen
            && !$this->batchSnapshots && !$this->reviewMode,422);
        $selected=Validator::make(['selected'=>$this->batchSelected],[
            'selected'=>'required|array|min:1|max:20','selected.*'=>'required|integer|distinct|min:1',
        ])->validate()['selected'];
        $selected=array_map('intval',$selected);
        $cycle=$this->cycle();
        $last=max(1,(int)ceil($this->query($cycle)->count()/self::PAGE_SIZE));
        $visible=collect(BudgetTableTotals::displayRows($this->pageLines($cycle,$last)))
            ->where('type','line')->pluck('reference')->filter(fn($line)=>in_array($line->id,$selected,true));
        abort_unless($visible->count()===count($selected),404);
        $ids=[]; $snapshots=[]; $rows=[];
        foreach ($visible as $line) {
            $line=app(BudgetDraftService::class)->editable($cycle,(int)auth()->id(),$line->id);
            $plan=BudgetPeriodPlan::read($cycle,$line->period_amounts,$line->amount);
            if ($plan===null && BudgetPeriodPlan::hasSchedule($line->period_amounts)) {
                throw ValidationException::withMessages(['batchSelected'=>'Rencana lama pada '.$line->name.' tidak valid. Koreksi rincian tersebut terlebih dahulu.']);
            }
            $d=BudgetDetail::effective($line->metadata,$line->amount);
            $ids[]=$line->id;
            $snapshots[$line->id]=['hash'=>BudgetDraftService::fingerprint($line),'name'=>$line->name,'unit'=>$line->unit_id,'category'=>$line->category,'group'=>$d['group'],'subgroup'=>$d['subgroup']];
            $rows[$line->id]=['fields'=>[
                'lineName'=>$line->name,'lineAccountCode'=>$line->account_code??'',
                'lineGroup'=>$d['group'],'lineSubgroup'=>$d['subgroup'],'lineMeasure'=>$d['measure'],
                'lineCalculationMode'=>$d['quantity']!==''?'quantity_price':'manual','lineQuantity'=>$d['quantity'],
                'lineUnitPrice'=>$d['unit_price'],'lineAmount'=>$line->amount,
            ],'months'=>$plan??array_fill_keys(array_keys(BudgetPeriodPlan::months($cycle)),'')];
        }
        $this->batchIds=$ids;
        $this->batchSnapshots=$snapshots;
        $this->batchRows=$rows;
        $this->batchPaste='';
        $this->resetValidation();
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
                    $plans[$id][$month]=trim($values[$i])===''?'0.00':RkaDecimal::input(trim($values[$i]),'batchPaste');
                } catch (ValidationException) {
                    throw ValidationException::withMessages(['batchPaste'=>'Nominal baris '.($index+1).', bulan '.$month.' tidak valid. Gunakan angka tanpa pemisah ribuan.']);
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
                $fields=array_replace($row['fields'],['lineGroup'=>$this->batchSnapshots[$id]['group'],
                    'lineSubgroup'=>$this->batchSnapshots[$id]['subgroup']]);
                $inputs[$id]=$this->inlineInput($fields,$row['months']);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['batch'=>'Baris '.($i+1).' — '.collect($e->errors())->flatten()->first()]);
            }
        }
        // One transaction covers every row, including its existing maker-history audit.
        // Keep lock acquisition order deterministic; the existing service locks the cycle.
        DB::transaction(function () use ($cycle,$inputs,$ids) {
            $ordered=$ids;
            sort($ordered,SORT_NUMERIC);
            foreach ($ordered as $id) {
                try {
                    $line=$this->query($cycle)->findOrFail($id);
                    app(BudgetDraftService::class)->update($cycle,(int)auth()->id(),$id,
                        $this->batchSnapshots[$id]['hash'],$inputs[$id]+['lineCategory'=>$line->category]);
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
        $this->reset('batchSelected','batchIds','batchSnapshots','batchRows','batchPaste');
        $this->resetValidation();
    }
}
