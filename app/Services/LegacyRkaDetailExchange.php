<?php

namespace App\Services;

use App\Models\{Akun,RkaCategory,RkaEntry,Setting,Unit};
use App\Services\RkaPlatform\LegacyBudgetCutover;
use App\Support\{RkaDecimal,RkaEntryAccess,SystemAccess};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LegacyRkaDetailExchange
{
    public function canImport(): bool
    {
        // Legacy account assignments are reserved for superadmin; do not bypass them via XLSX.
        return SystemAccess::allowed() && RkaEntryAccess::canCreate();
    }

    public function preview(UploadedFile $file): array
    {
        abort_unless($this->canImport(),403);
        $data = app(RkaDetailWorkbook::class)->read($file,true);
        $data['missing_accounts']=$this->accounts($data['nodes'],false)['missing'];
        $data['account_mode_auto']=Setting::flag(2) && collect($data['nodes'])->contains(fn($node)=>$node['account']!=='');
        unset($data['nodes']);
        return $data;
    }

    public function import(UploadedFile $file,int $unit,array $mapping,bool $acceptMixed,string $expected,bool $acceptRounding=false,bool $createAccounts=false,array $expectedMissing=[]): array
    {
        abort_unless($this->canImport(),403);
        $data = app(RkaDetailWorkbook::class)->read($file,true);
        if (!hash_equals($data['fingerprint'],$expected)) $this->fail('Berkas berubah. Buka pratinjau kembali.');
        if ($data['mixed'] && !$acceptMixed) $this->fail('Konfirmasikan nominal langsung pada baris induk setelah memeriksa pratinjau.');
        if ($data['rounding_count'] && !$acceptRounding) $this->fail('Konfirmasikan pembulatan nominal bulanan ke dua desimal.');
        $groups = array_column($data['groups'],'id');
        $selected = [];
        foreach ($mapping as $item) {
            $group = filter_var($item['group_id'] ?? null,FILTER_VALIDATE_INT);
            $category = filter_var($item['category_id'] ?? null,FILTER_VALIDATE_INT);
            if (!$group || !$category || isset($selected[$group])) $this->fail('Pemetaan kategori tidak valid.');
            $selected[$group] = $category;
        }
        if (array_diff($groups,array_keys($selected)) || array_diff(array_keys($selected),$groups) ||
            count(array_unique($selected))!==count($selected)) $this->fail('Petakan setiap kelompok ke satu kategori berbeda.');
        return DB::transaction(function () use ($unit,$data,$selected,$createAccounts,$expectedMissing) {
            abort_unless($this->canImport(),403);
            // Same lock order as model writes and archive finalization.
            $settings=Setting::whereIn('id',[1,2])->orderBy('id')->sharedLock()->get()->keyBy('id');
            if ($settings->get(1)?->valbool) $this->fail('Anggaran RKA lama dikunci.');
            $categories = RkaCategory::whereIn('id',array_values($selected))->where('is_active',true)
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($categories->count()!==count($selected) || !Unit::whereKey($unit)->lockForUpdate()->first()) {
                $this->fail('Unit atau kategori tujuan tidak tersedia.');
            }
            foreach ($categories as $category) {
                LegacyBudgetCutover::assertWritable($category->id,$unit);
                if (RkaEntry::where('category_id',$category->id)->where('unit_nama',(string)$unit)->lockForUpdate()->first(['id'])) {
                    $this->fail('Kategori '.$category->name.' pada unit tujuan sudah berisi anggaran. Impor awal tidak menimpa atau menggandakan data.');
                }
            }
            $accountData=$this->accounts($data['nodes'],true);
            $accounts=$accountData['ids'];
            if ($settings->get(2)?->valbool && ($accounts || $accountData['missing'])) {
                $this->fail('Nonaktifkan Nomor Akun Otomatis melalui Setting sebelum mengimpor kode akun Detail.');
            }
            if ($accountData['missing'] && !$createAccounts) $this->fail('Kode akun belum tersedia. Konfirmasi penambahan akun yang ditampilkan pada pratinjau, atau siapkan master Akun terlebih dahulu.');
            if ($createAccounts && array_diff($accountData['missing'],$expectedMissing)) $this->fail('Master akun berubah sejak pratinjau. Periksa kembali sebelum membuat akun baru.');
            foreach ($accountData['missing'] as $code) {
                if (Akun::where('nama',$code)->lockForUpdate()->first()) $this->fail('Kode akun bertabrakan atau master berubah. Periksa kembali.');
                $accounts[$code]=Akun::create(['nama'=>$code])->id;
            }
            $ids = [];
            $count = 0;
            foreach ($data['nodes'] as $id=>$node) {
                $category = $categories[$selected[$node['group']]];
                $entry = $this->create($node,$unit,$category,$ids[$node['parent']] ?? null,
                    $accounts[$node['account']] ?? null,$node['is_parent']);
                $ids[$id] = $entry->id;
                $count++;
                if ($node['is_parent'] && $node['amount']!=='0.00') {
                    $node['name'] .= ' (Anggaran langsung)';
                    $this->create($node,$unit,$category,$entry->id,$accounts[$node['account']] ?? null,false);
                    $count++;
                }
            }
            return ['created'=>$count,'total'=>$data['total'],'direct'=>count($data['mixed']),'accounts_created'=>count($accountData['missing']),'rounded_cells'=>$data['rounding_count']];
        });
    }

    private function accounts(array $nodes,bool $lock): array
    {
        $codes=array_values(array_unique(array_filter(array_column($nodes,'account'),fn($c)=>$c!=='')));
        if (count(array_unique(array_map('mb_strtolower',$codes)))!==count($codes)) $this->fail('Kode akun berbeda hanya dalam huruf besar/kecil. Periksa berkas.');
        $ids=[]; $missing=[];
        foreach ($codes as $code) {
            $query=Akun::where('nama',$code);
            if ($lock) $query->lockForUpdate();
            $matches=$query->limit(2)->get();
            if ($matches->count()>1 || ($matches->count()===1 && (string)$matches->first()->nama!==$code)) {
                $this->fail('Kode akun '.$code.' ambigu atau berbeda penulisan pada master. Periksa Akun Lama.');
            }
            if ($matches->isEmpty()) $missing[]=$code;
            else $ids[$code]=$matches->first()->id;
        }
        sort($missing,SORT_STRING);
        return compact('ids','missing');
    }

    private function create(array $node,int $unit,RkaCategory $category,?int $parent,?int $account,bool $isParent): RkaEntry
    {
        $fields = ['category_id'=>$category->id,'unit_nama'=>(string)$unit,'parent_id'=>$parent,
            'uraian'=>$node['name'],'nomor_akun'=>$account === null?null:(string)$account,
            'is_parent'=>$isParent,'is_detail'=>!$isParent];
        if (!$isParent) {
            $fields += array_combine(RkaEntry::MONTHS,array_values($node['months']));
            $fields += $category->calculation_mode==='manual'?['total'=>$node['amount']]:
                ['volume'=>'1','harga_satuan'=>$node['amount']];
        }
        return RkaEntry::create($fields);
    }

    public function exportUnits(): array
    {
        abort_unless(RkaEntryAccess::canViewAny(),403);
        $ids = RkaEntryAccess::scope(RkaEntry::query())->distinct()->pluck('unit_nama');
        return Unit::whereIn('id',$ids)->orderBy('nama')->pluck('nama','id')->all();
    }

    public function template(): StreamedResponse
    {
        abort_unless(SystemAccess::allowed() && RkaEntryAccess::canViewAny(),403);
        $rows=[[1,0,'','ANGGARAN UNIT',...array_fill(0,12,'')]];
        $next=2;
        foreach (RkaCategory::where('is_active',true)->orderBy('sort_order')->orderBy('id')->get() as $category) {
            $group=$next++;
            $rows[]=[$group,1,'',$category->name,...array_fill(0,12,'')];
            $rows[]=[$next++,$group,'','Rincian '.$category->name,...array_fill(0,12,0)];
        }
        return $this->download($rows,'template-rka-detail');
    }

    public function export(int $unit): StreamedResponse
    {
        abort_unless(RkaEntryAccess::canViewAny() && array_key_exists($unit,$this->exportUnits()),403);
        $records = RkaEntryAccess::scope(RkaEntry::query())->where('unit_nama',(string)$unit)
            ->with('category')->orderBy('id')->limit(5001)->get();
        if ($records->count()>4999) $this->fail('Terlalu banyak baris untuk satu file Detail.');
        $unitName = Unit::findOrFail($unit)->nama;
        $accountNames = Akun::pluck('nama','id');
        $rows = [[1,0,'','ANGGARAN UNIT '.$unitName,...array_fill(0,12,'')]];
        $next = 2;
        foreach ($records->groupBy('category_id') as $categoryId=>$entries) {
            $roots = $entries->whereNull('parent_id')->values();
            $children = $entries->whereNotNull('parent_id')->groupBy('parent_id');
            $visited = [];
            $walk = function (RkaEntry $entry,int $parent,int $depth) use (&$walk,&$rows,&$next,&$visited,$children,$accountNames): void {
                if ($depth>90 || isset($visited[$entry->id])) $this->fail('Hierarki RKA tidak valid.');
                $visited[$entry->id] = true;
                $id = $next++;
                $descendants = $children->get($entry->id,collect());
                $amount = RkaDecimal::stored($entry->total);
                $months = array_map(fn ($month)=>RkaDecimal::stored($entry->$month),RkaEntry::MONTHS);
                if ($entry->is_parent) {
                    foreach (['total',...RkaEntry::MONTHS] as $field) {
                        $sum = $descendants->reduce(fn ($sum,$child)=>bcadd($sum,RkaDecimal::stored($child->$field),2),'0.00');
                        if ($sum!==RkaDecimal::stored($entry->$field)) $this->fail('Subtotal RKA #'.$entry->id.' tidak sesuai rincian.');
                    }
                    if ($descendants->isEmpty()) $this->fail('Induk kosong #'.$entry->id.' tidak dapat dipertukarkan sebagai Detail.');
                } else {
                    if ($descendants->isNotEmpty()) $this->fail('Rincian RKA mempunyai anak yang tidak valid.');
                    $sum = array_reduce($months,fn ($sum,$month)=>bcadd($sum,$month,2),'0.00');
                    if ($sum!==$amount) $this->fail('Rencana bulanan RKA #'.$entry->id.' tidak sama dengan total tahunan. Koreksi atau gunakan ekspor laporan biasa.');
                }
                $account = $entry->nomor_akun === null || $entry->nomor_akun===''?'':($accountNames[$entry->nomor_akun] ?? null);
                if ($account===null) $this->fail('Akun RKA #'.$entry->id.' belum terhubung ke master. Gunakan ekspor laporan untuk memeriksa data lama.');
                $rows[] = [$id,$parent,$account,$entry->uraian,...($entry->is_parent?array_fill(0,12,''):
                    array_map(fn ($value)=>strlen(ltrim(str_replace('.','',$value),'0'))<=15?(float)$value:$value,$months))];
                foreach ($descendants as $child) $walk($child,$id,$depth+1);
            };
            if ($roots->count()===1 && $roots->first()->is_parent) {
                $walk($roots->first(),1,1);
            } else {
                $group = $next++;
                $rows[] = [$group,1,'',$entries->first()->category->name,...array_fill(0,12,'')];
                foreach ($roots as $root) $walk($root,$group,2);
            }
            if (count($visited)!==$entries->count()) $this->fail('Hierarki RKA tidak utuh; gunakan ekspor laporan untuk memeriksa data lama.');
        }
        if (count($rows)>5000) $this->fail('Terlalu banyak baris untuk satu file Detail.');
        return $this->download($rows,'rka-detail-unit-'.$unit);
    }

    private function download(array $rows,string $name): StreamedResponse
    {
        return app(LegacyExportService::class)->download(['headers'=>RkaDetailWorkbook::headers(),'rows'=>$rows],
            ['filename'=>$name,'format'=>'xlsx','sheet_name'=>'Detail']);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file'=>$message]);
    }
}
