<?php

namespace App\Services\RkaPlatform;

use App\Models\{RkaCategory, RkaEntry, Setting, Unit as LegacyUnit, User};
use App\Models\RkaPlatform\{AuditEvent, BudgetLine, Cycle, Unit};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** Inspect all active legacy scopes before retiring the old authoring interface. */
class LegacyTransition
{
    private mixed $request = null;
    private ?bool $archived = null;

    public function __construct(private TenantAccess $access, private AuditTrail $audit) {}

    private function authorize(int $orgId, int $actor): void
    {
        if (!User::findOrFail($actor)->roles()->where('name','superadmin')
            ->where('guard_name',config('filament.auth.guard','web'))->exists()) {
            throw new AuthorizationException('Transisi RKA lama hanya untuk superadmin.');
        }
        $this->access->requireRole($orgId,$actor,['owner','admin','finance']);
    }

    public function report(int $orgId, int $actor): array
    {
        $this->authorize($orgId,$actor);
        return $this->inventory();
    }

    private function inventory(): array
    {
        $units=LegacyUnit::pluck('nama','id');
        $categories=RkaCategory::pluck('name','id');
        $cutovers=DB::table(LegacyBudgetCutover::TABLE)->get()->keyBy(fn($c)=>$c->source_unit_id.':'.$c->source_category_id);
        $scopes=RkaEntry::query()->select('unit_nama','category_id')
            ->selectRaw('COUNT(*) AS row_count')->groupBy('unit_nama','category_id')
            ->orderBy('unit_nama')->orderBy('category_id')->get();
        $counts=['pending'=>0,'review'=>0,'blocked'=>0,'verified'=>0];
        $rows=[];
        foreach ($scopes as $scope) {
            $raw=(string)$scope->unit_nama;
            $unit=(int)$raw;
            $category=(int)$scope->category_id;
            $key=$unit.':'.$category;
            $cutover=$cutovers->get($key);
            $status='pending';
            $reason='Belum dipindahkan.';
            if ($unit<1 || $raw!==(string)$unit || !$units->has($unit) || !$categories->has($category)) {
                $status='blocked';
                $reason='Unit atau kategori sumber tidak valid.';
            } elseif ($cutover) {
                [$status,$reason]=$this->verifyScope($cutover,$raw,$category);
            }
            $counts[$status]++;
            $rows[]=['source_unit'=>$unit,'source_category'=>$category,
                'unit'=>$units->get($unit,'ID tidak valid: '.$raw),'category'=>$categories->get($category,'Kategori tidak valid'),
                'rows'=>(int)$scope->row_count,'status'=>$status,'reason'=>$reason];
        }
        // A cutover with missing source rows must never be treated as an empty successful migration.
        $keys=$scopes->map(fn($s)=>(string)$s->unit_nama.':'.$s->category_id)->all();
        foreach ($cutovers->except($keys) as $key=>$cutover) {
            $counts['blocked']++;
            $rows[]=['source_unit'=>(int)$cutover->source_unit_id,'source_category'=>(int)$cutover->source_category_id,
                'unit'=>$units->get($cutover->source_unit_id,'Unit tidak tersedia'),'category'=>$categories->get($cutover->source_category_id,'Kategori tidak tersedia'),
                'rows'=>0,'status'=>'blocked','reason'=>'Sumber cutover tidak ditemukan. Periksa arsip.'];
        }
        // Put unresolved scopes first without changing the complete inventory fingerprint.
        $fingerprint=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $priority=['blocked'=>0,'pending'=>1,'review'=>2,'verified'=>3];
        usort($rows,fn($a,$b)=>$priority[$a['status']]<=>$priority[$b['status']]);
        return ['counts'=>$counts,'scope_count'=>count($rows),'ready'=>$counts['pending']+$counts['review']+$counts['blocked']===0,
            'rows'=>array_slice($rows,0,100),'fingerprint'=>$fingerprint,
            'coverage_hash'=>$this->coverageHash($keys,$cutovers->keys()->all()),'locked'=>Setting::flag(1)];
    }

    private function verifyScope(object $cutover,string $unit,int $category): array
    {
        $cycle=Cycle::where('organization_id',$cutover->organization_id)->find($cutover->cycle_id);
        $target=Unit::where('organization_id',$cutover->organization_id)->find($cutover->target_unit_id);
        if (!$cycle || !$target) return ['blocked','Organisasi/siklus/unit tujuan tidak konsisten.'];
        $leaves=RkaEntry::where('unit_nama',$unit)->where('category_id',$category)->where('is_parent',false)->get();
        if ($leaves->isEmpty()) return ['blocked','Sumber tidak mempunyai rincian.'];
        $lines=BudgetLine::where('organization_id',$cutover->organization_id)->where('cycle_id',$cutover->cycle_id)
            ->where('unit_id',$cutover->target_unit_id)->where('category',$cutover->target_category)
            ->where('metadata->legacy_scope',$unit.':'.$category)->get();
        $bySource=$lines->groupBy(fn($line)=>(string)($line->metadata['legacy_entry_id']??''));
        if ($leaves->count()!==$lines->count()) return ['blocked','Jumlah rincian sumber dan provenance tujuan berbeda.'];
        $waiting=false;
        foreach ($leaves as $leaf) {
            $matches=$bySource->get((string)$leaf->id,collect());
            $hash=hash('sha256',json_encode($leaf->getAttributes(),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            if ($matches->count()!==1 || ($matches->first()->metadata['legacy_source_hash']??'')!==$hash) {
                return ['blocked','Rincian sumber atau provenance tujuan berubah.'];
            }
            $line=$matches->first();
            if ($line->status!=='approved') $waiting=true;
            elseif (!$line->approved_by || !$line->approved_at || $line->isMaker((int)$line->approved_by)) {
                return ['blocked','Persetujuan independen tidak dapat diverifikasi.'];
            }
        }
        return $waiting?['review','Draf Workspace menunggu persetujuan.']:['verified','Rincian lengkap dan disetujui.'];
    }

    /** Reuse the existing global budget lock. Existing per-scope cutovers remain immutable. */
    public function archive(int $orgId,int $actor,string $expected,bool $confirmed): void
    {
        $this->authorize($orgId,$actor);
        DB::transaction(function () use ($orgId,$actor,$expected,$confirmed) {
            $setting=Setting::firstOrCreate(['id'=>1],['nama'=>'Kunci Anggaran','valbool'=>false]);
            $setting=Setting::whereKey($setting->id)->lockForUpdate()->firstOrFail();
            RkaCategory::query()->orderBy('id')->lockForUpdate()->get(['id']);
            $report=$this->inventory();
            if (!$confirmed || !$report['ready'] || $expected==='' || !hash_equals($expected,$report['fingerprint'])) {
                throw ValidationException::withMessages(['legacyArchive'=>'Periksa ulang semua cakupan dan konfirmasi. Seluruh rincian aktif harus selesai dipindahkan dan disetujui.']);
            }
            $setting->update(['valbool'=>true]);
            $previous=AuditEvent::where('action','legacy.archive_finalized')->latest('id')->first();
            if (!$setting->wasChanged('valbool') && ($previous?->payload['fingerprint']??null)===$report['fingerprint']
                && ($previous?->payload['coverage_hash']??null)===$report['coverage_hash']) return;
            $this->audit->record($orgId,$actor,'legacy.archive_finalized','organization',$orgId,
                ['scope_count'=>$report['scope_count'],'fingerprint'=>$report['fingerprint'],'coverage_hash'=>$report['coverage_hash']]);
        });
        $this->archived=null;
    }

    private function coverageHash(array $source,array $cutovers): string
    {
        sort($source,SORT_STRING);
        sort($cutovers,SORT_STRING);
        return hash('sha256',json_encode([$source,$cutovers],JSON_THROW_ON_ERROR));
    }

    public function clear(): void { $this->archived=null; }

    /** Navigation checks the last verified decision and unchanged coverage, not every leaf on each request. */
    public function archived(): bool
    {
        if (!Setting::flag(1) || !Schema::hasTable(LegacyBudgetCutover::TABLE)) return false;
        if ($this->request!==request()) { $this->request=request(); $this->archived=null; }
        if ($this->archived!==null) return $this->archived;
        $decision=AuditEvent::where('action','legacy.archive_finalized')->latest('id')->first();
        $expected=$decision?->payload['coverage_hash']??'';
        if ($expected==='') return $this->archived=false;
        $source=RkaEntry::query()->distinct()->get(['unit_nama','category_id'])
            ->map(fn($s)=>(string)$s->unit_nama.':'.$s->category_id)->all();
        $cutovers=DB::table(LegacyBudgetCutover::TABLE)->get(['source_unit_id','source_category_id'])
            ->map(fn($c)=>$c->source_unit_id.':'.$c->source_category_id)->all();
        return $this->archived=hash_equals($expected,$this->coverageHash($source,$cutovers));
    }
}
