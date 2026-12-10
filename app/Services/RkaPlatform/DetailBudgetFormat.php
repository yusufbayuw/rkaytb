<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{BudgetLine,Cycle};
use App\Services\RkaDetailWorkbook;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Convert only leaf amounts, preserving paths and explicitly confirmed direct parent amounts. */
class DetailBudgetFormat
{
    public function __construct(private BudgetDraftService $drafts) {}

    public static function calendarYear(Cycle $cycle): bool
    {
        return $cycle->starts_on->format('Y-m-d')===$cycle->year.'-01-01'
            && $cycle->ends_on->format('Y-m-d')===$cycle->year.'-12-31';
    }

    private function read(Cycle $cycle, UploadedFile $file): array
    {
        if (!self::calendarYear($cycle)) $this->fail('Format Detail hanya untuk siklus Januari–Desember pada tahun yang sama. Gunakan template Anggaran untuk periode lain.');
        if ($file->getSize()>5*1024*1024) $this->fail('Gunakan berkas XLSX maksimal 5 MB.');
        try {
            return app(RkaDetailWorkbook::class)->read($file);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['budgetFile'=>collect($e->errors())->flatten()->all()]);
        }
    }

    public function inspect(Cycle $cycle,int $actor,?int $unitId,UploadedFile $file): array
    {
        $scope=$this->drafts->scope($cycle,$actor,$unitId,true);
        $data=$this->read($cycle,$file);
        $count=count(array_filter($data['nodes'],fn($n)=>!$n['is_parent'] || $n['amount']!=='0.00'));
        if ($count>500) $this->fail('Maksimal 500 rincian anggaran per impor.');
        return ['groups'=>$data['groups'],'mixed'=>$data['mixed'],'count'=>$count,'unit'=>$scope['unit'],'root'=>$data['root']['name']];
    }

    public function rows(Cycle $cycle,array $scope,UploadedFile $file,array $mapping,bool $acceptMixed): array
    {
        $data=$this->read($cycle,$file);
        if ($data['mixed'] && !$acceptMixed) $this->fail('Konfirmasikan nominal langsung induk. Jangan konfirmasi bila nominal tersebut merupakan subtotal.');
        $groups=array_column($data['groups'],'id');
        if (array_diff($groups,array_keys($mapping)) || array_diff(array_keys($mapping),$groups)) $this->fail('Petakan setiap kelompok sumber ke kategori tujuan.');
        foreach ($mapping as $category) {
            if (!is_string($category) || !in_array($category,$scope['categories'],true)) $this->fail('Pilih kategori tujuan yang telah ditetapkan keuangan.');
        }
        if (count(array_unique($mapping))!==count($groups)) $this->fail('Pilih kategori berbeda untuk setiap kelompok sumber.');
        // An ADM tree represents an initial set of budgets, not an update to existing rows.
        if (BudgetLine::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)
            ->where('unit_id',$scope['unit_id'])->whereIn('category',array_values($mapping))->exists()) {
            $this->fail('Kategori tujuan sudah memiliki anggaran. Gunakan koreksi draf atau revisi, bukan impor ulang Detail.');
        }
        $rows=[]; $paths=[]; $errors=[];
        foreach ($data['nodes'] as $id=>$node) {
            $path=$paths[$node['parent']]??[];
            if ($node['id']===$node['group']) $path=[];
            $paths[$id]=$node['id']===$node['group']?$path:[...$path,$node['name']];
            if ($node['is_parent'] && $node['amount']==='0.00') continue;
            $name=$node['name'].($node['is_parent']?' (Anggaran langsung)':'');
            // For arbitrary nesting, join remaining parent labels rather than silently dropping a level.
            if ($node['is_parent'] && $node['id']!==$node['group']) $path=$paths[$id];
            $group=array_shift($path)??'';
            $subgroup=implode(' / ',$path);
            try {
                $rows[]=$this->drafts->normalize($cycle,$scope,[
                    'lineName'=>$name,'lineCategory'=>$mapping[$node['group']],'lineAccountCode'=>$node['account'],
                    'lineGroup'=>$group,'lineSubgroup'=>$subgroup,'lineCalculationMode'=>'manual',
                    'lineAmount'=>$node['amount'],'linePeriods'=>array_combine(array_keys(BudgetPeriodPlan::months($cycle)),array_values($node['months'])),
                ]);
            } catch (ValidationException $e) {
                $errors[]='Baris '.$node['row'].': '.collect($e->errors())->flatten()->first();
            }
        }
        if ($errors) throw ValidationException::withMessages(['budgetFile'=>$errors]);
        if (!$rows || count($rows)>500) $this->fail('Maksimal 500 rincian anggaran per impor.');
        return $rows;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['budgetFile'=>$message]);
    }
}
