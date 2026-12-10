<?php

namespace App\Services\RkaPlatform;

use App\Models\{RkaCategory, Unit as LegacyUnit, User};
use App\Models\RkaPlatform\{BudgetLine, Cycle, Organization, Unit};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Adopt master data once; no synchronization and no guessed organization membership. */
class LegacyMasterSetup
{
    public function __construct(private TenantAccess $access,private AuditTrail $audit) {}

    private function authorize(int $org,int $actor,array $roles): void
    {
        if (!User::findOrFail($actor)->roles()->where('name','superadmin')
            ->where('guard_name',config('filament.auth.guard','web'))->exists()) throw new AuthorizationException();
        $this->access->requireRole($org,$actor,$roles);
    }

    public function adoptUnit(int $org,int $actor,int $sourceId,?int $targetId): Unit
    {
        $this->authorize($org,$actor,['owner','admin']);
        return DB::transaction(function () use ($org,$actor,$sourceId,$targetId) {
            Organization::whereKey($org)->lockForUpdate()->firstOrFail();
            $source=LegacyUnit::whereKey($sourceId)->lockForUpdate()->firstOrFail();
            $linked=Unit::where('attributes->legacy_unit_id',$sourceId)->get();
            $mapped=DB::table(LegacyBudgetCutover::TABLE)->where('source_unit_id',$sourceId)->get(['organization_id','target_unit_id']);
            $known=$linked->pluck('id')->concat($mapped->pluck('target_unit_id'))->unique()->values();
            if ($known->count()>1 || $linked->contains(fn($u)=>(int)$u->organization_id!==$org)
                || $mapped->contains(fn($m)=>(int)$m->organization_id!==$org)) {
                $this->fail('Unit lama mempunyai pemetaan berbeda atau organisasi lain. Periksa cutover; jangan membuat salinan baru.');
            }
            if ($known->isNotEmpty()) {
                if ($targetId!==null && $targetId!==(int)$known->first()) $this->fail('Unit lama sudah terhubung ke unit Workspace lain.');
                $targetId=(int)$known->first();
            }
            if ($targetId!==null) {
                $unit=Unit::where('organization_id',$org)->where('active',true)->lockForUpdate()->findOrFail($targetId);
                $attributes=$unit->attributes??[];
                if (isset($attributes['legacy_unit_id']) && (int)$attributes['legacy_unit_id']!==$sourceId
                    || DB::table(LegacyBudgetCutover::TABLE)->where('target_unit_id',$unit->id)->where('source_unit_id','!=',$sourceId)->exists()) {
                    $this->fail('Unit tujuan sudah digunakan oleh unit lama yang berbeda.');
                }
                if ((int)($attributes['legacy_unit_id']??0)===$sourceId) return $unit;
                $unit->update(['attributes'=>array_merge($attributes,['legacy_unit_id'=>$sourceId])]);
            } else {
                $name=trim((string)$source->nama);
                if ($name==='' || mb_strlen($name)>160) $this->fail('Nama unit sumber tidak valid. Pilih unit Workspace yang benar.');
                $code=substr(Str::slug($name),0,50) ?: 'unit-'.$sourceId;
                if (Unit::where('organization_id',$org)->where(fn($q)=>$q->where('code',$code)->orWhereRaw('LOWER(name) = ?',[mb_strtolower($name)]))->exists()) {
                    $this->fail('Unit dengan nama atau kode sama sudah tersedia. Pilih unit existing, jangan membuat duplikat.');
                }
                $unit=Unit::create(['organization_id'=>$org,'code'=>$code,'name'=>$name,'attributes'=>['legacy_unit_id'=>$sourceId]]);
            }
            $this->audit->record($org,$actor,'unit.legacy_adopted','unit',$unit->id,['source_unit_id'=>$sourceId]);
            return $unit;
        });
    }

    /** Only prepare editable fields on an unused cycle; save via existing profile validation. */
    public function categoryDefaults(Cycle $cycle,int $actor): array
    {
        $this->authorize($cycle->organization_id,$actor,['owner','admin','finance']);
        $cycle=Cycle::where('organization_id',$cycle->organization_id)->findOrFail($cycle->id);
        $current=BudgetSummaryService::profileFor($cycle);
        if ($cycle->status!=='draft' || ($current['income_categories']??[]) || ($current['expense_categories']??[])
            || BudgetLine::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)->exists()) {
            throw ValidationException::withMessages(['budgetProfileJson'=>'Gunakan kategori lama hanya untuk menyiapkan siklus yang belum memiliki kategori atau anggaran.']);
        }
        $categories=RkaCategory::where('is_active',true)->orderBy('sort_order')->orderBy('id')->get();
        $profile=['income_categories'=>$categories->where('direction','income')->pluck('code')->values()->all(),
            'expense_categories'=>$categories->where('direction','expense')->pluck('code')->values()->all()];
        app(BudgetSummaryService::class)->validateProfile($profile);
        // Leave investment and sharing policy for explicit finance confirmation.
        return $profile;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['legacyMasterUnitId'=>$message]);
    }
}
