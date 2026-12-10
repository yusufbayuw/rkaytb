<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{BudgetLine,Cycle};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Copy only approved prior-year source rows into an empty destination unit as new drafts. */
class BudgetYearCopy
{
    public function __construct(private BudgetDraftService $drafts,private AuditTrail $audit) {}

    public function copy(Cycle $target,int $actor,?int $unit): int
    {
        return DB::transaction(function () use ($target,$actor,$unit) {
            $target=Cycle::where('organization_id',$target->organization_id)->whereKey($target->id)->lockForUpdate()->firstOrFail();
            $scope=$this->drafts->scope($target,$actor,$unit,true);
            if (!DetailBudgetFormat::calendarYear($target)) $this->fail('Salin tahun lalu hanya tersedia untuk siklus Januari–Desember.');
            if (BudgetLine::where('organization_id',$target->organization_id)->where('cycle_id',$target->id)->where('unit_id',$scope['unit_id'])->exists()) {
                $this->fail('Unit tujuan sudah memiliki anggaran. Salin tahun lalu hanya untuk unit yang masih kosong.');
            }
            $sources=Cycle::where('organization_id',$target->organization_id)->where('year',$target->year-1)->limit(2)->lockForUpdate()->get();
            if ($sources->count()!==1 || !DetailBudgetFormat::calendarYear($sources->first())) $this->fail('Siklus tahun sebelumnya tidak tersedia atau periodenya berbeda.');
            $source=$sources->first();
            $lines=BudgetLine::where('organization_id',$source->organization_id)->where('cycle_id',$source->id)
                ->where('unit_id',$scope['unit_id'])->where('status','approved')->orderBy('id')->limit(501)->get();
            if (!$lines->count() || $lines->count()>500) $this->fail('Diperlukan 1–500 rincian tahun sebelumnya yang telah disetujui.');
            $rows=[];
            $mapMonth=fn(string $month)=>$target->year.substr($month,4);
            foreach ($lines as $line) {
                $periods=BudgetPeriodPlan::read($source,$line->period_amounts,$line->amount);
                if ($periods===null && BudgetPeriodPlan::hasSchedule($line->period_amounts)) $this->fail('Rencana bulanan sumber #'.$line->id.' tidak valid.');
                $mapped=[];
                foreach ($periods??[] as $month=>$amount) $mapped[$mapMonth($month)]=$amount;
                $rawActivity=$line->metadata[BudgetActivityPlan::KEY]??null;
                $activity=BudgetActivityPlan::read($source,$rawActivity);
                if ($rawActivity!==null && $activity===null) $this->fail('Jadwal kegiatan sumber #'.$line->id.' tidak valid.');
                $d=BudgetDetail::effective($line->metadata,$line->amount);
                $rows[$line->id]=$this->drafts->normalize($target,$scope,[
                    'lineName'=>$line->name,'lineCategory'=>$line->category,'lineAccountCode'=>$line->account_code,
                    'lineGroup'=>$d['group'],'lineSubgroup'=>$d['subgroup'],'lineMeasure'=>$d['measure'],
                    'lineCalculationMode'=>$d['quantity']===''?'manual':'quantity_price','lineAmount'=>$line->amount,
                    'lineQuantity'=>$d['quantity'],'lineUnitPrice'=>$d['unit_price'],'linePeriods'=>$mapped,
                    'lineActivityMode'=>$activity?'explicit':'none','lineActivityMonths'=>array_map($mapMonth,$activity??[]),
                ]);
            }
            foreach ($rows as $id=>$row) {
                $row['metadata']=($row['metadata']??[])+['copied_from_line_id'=>$id,'copied_from_cycle_id'=>$source->id];
                $new=BudgetLine::create($row+['organization_id'=>$target->organization_id,'cycle_id'=>$target->id,'created_by'=>$actor]);
                $this->audit->record($target->organization_id,$actor,'budget.created','budget_line',$new->id,['copied_from_line_id'=>$id]);
            }
            $this->audit->record($target->organization_id,$actor,'budget.copied','cycle',$target->id,
                ['source_cycle_id'=>$source->id,'unit_id'=>$scope['unit_id'],'row_count'=>count($rows)]);
            return count($rows);
        });
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['budgetCopy'=>$message]);
    }
}
