<?php

namespace App\Services;

use App\Filament\Resources;
use App\Models\{Akun, Role, RkaCategory, Setting, Unit, User};
use App\Support\SystemAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Hash, Validator};
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Explicit columns only. Imports create records, never silently overwrite master/access data. */
class MasterSpreadsheetService
{
    private const TYPES = [
        'unit'=>[Resources\UnitResource::class,Unit::class,['nama','keterangan']],
        'akun'=>[Resources\AkunResource::class,Akun::class,['nama','keterangan']],
        'category'=>[Resources\RkaCategoryResource::class,RkaCategory::class,['code','name','direction','calculation_mode','document_prefix','sort_order','is_active']],
        'permission'=>[Resources\PermissionResource::class,Permission::class,['name']],
        'role'=>[Resources\RoleResource::class,Role::class,['name','permissions']],
        'user'=>[Resources\UserResource::class,User::class,['email','name','unit','roles','password']],
        'setting'=>[Resources\SettingResource::class,Setting::class,['id','nama','valbool','value']],
    ];
    private function definition(string $type): array
    {
        return self::TYPES[$type] ?? abort(404);
    }

    public function canExport(string $type): bool
    {
        [$resource] = $this->definition($type);
        return $resource::canViewAny();
    }

    public function canImport(string $type): bool
    {
        [$resource] = $this->definition($type);
        // Bulk account/role/setting changes are reserved for the system administrator.
        if (in_array($type,['user','role','permission','setting','category'],true) && !SystemAccess::allowed()) return false;
        if ($type==='akun' && Setting::flag(2)) return false;
        return $resource::canCreate();
    }

    public function download(string $type, ?Builder $query = null, bool $template = false): StreamedResponse
    {
        [$resource,$model,$headers] = $this->definition($type);
        abort_unless($template ? $this->canImport($type) : $this->canExport($type),403);
        $rows = [];
        if (!$template) {
            $records = (clone ($query ?? $resource::getEloquentQuery()))->limit(5001)->get();
            if ($records->count()>5000) $this->fail('Ekspor maksimal 5.000 baris. Persempit filter.');
            foreach ($records as $record) {
                abort_unless($resource::canView($record),403);
                $rows[] = $this->row($type,$record);
            }
        }
        return app(LegacyExportService::class)->download(compact('headers','rows'),[
            'filename'=>($template?'template-':'').$type,'format'=>'xlsx',
        ]);
    }

    private function row(string $type, $record): array
    {
        return match ($type) {
            'role'=>[$record->name,$this->names($record->permissions()->pluck('name')->all())],
            'user'=>[$record->email,$record->name,Unit::find($record->unit_id)?->nama ?? '',
                SystemAccess::allowed() ? $this->names($record->roles()->where('guard_name',$this->guard())->pluck('name')->all()) : '',''],
            'category'=>[$record->code,$record->name,$record->direction,$record->calculation_mode,
                $record->document_prefix,(string)$record->sort_order,$record->is_active?'1':'0'],
            'setting'=>[(string)$record->id,$record->nama,$record->valbool?'1':'0',(string)$record->value],
            default=>array_map(fn ($key)=>(string)$record->$key,$this->definition($type)[2]),
        };
    }

    private function guard(): string { return config('filament.auth.guard','web'); }

    private function names(array $names): string
    {
        sort($names,SORT_STRING);
        return implode(';',$names);
    }

    private function parseNames(string $names): array
    {
        return array_values(array_unique(array_filter(array_map('trim',explode(';',$names)),fn ($v)=>$v!=='')));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file'=>$message]);
    }

    public function import(string $type, UploadedFile $file): array
    {
        abort_unless($this->canImport($type),403);
        [,,$headers] = $this->definition($type);
        $rows = app(XlsxExchange::class)->read($file,$headers,null,5000,$type==='akun'?['nama']:[]);
        $result = DB::transaction(function () use ($type,$headers,$rows) {
            $result = ['created'=>0,'updated'=>0,'skipped'=>0];
            $seen = [];
            foreach ($rows as $number=>$row) {
                try {
                    // Case insensitive within a workbook, including database collations.
                    $key = mb_strtolower((string)reset($row));
                    if (isset($seen[$key])) $this->fail('Identitas berulang dalam berkas.');
                    $seen[$key] = true;
                    $result[$this->apply($type,$row)]++;
                } catch (ValidationException $e) {
                    $this->fail('Baris '.$number.': '.collect($e->errors())->flatten()->first());
                }
            }
            return $result;
        });
        if (in_array($type,['permission','role','user'],true)) app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        return $result;
    }

    private function apply(string $type, array $row): string
    {
        [$resource,$model] = $this->definition($type);
        $rules = match ($type) {
            'unit','akun'=>['nama'=>'required|string|max:255','keterangan'=>'nullable|string|max:255'],
            'permission'=>['name'=>'required|string|max:255'],
            'role'=>['name'=>'required|string|max:255','permissions'=>'nullable|string|max:16000'],
            'user'=>['email'=>'required|email|max:255','name'=>'required|string|max:255','unit'=>'nullable|string|max:255',
                'roles'=>'nullable|string|max:16000','password'=>'nullable|string|max:72'],
            'category'=>['code'=>'required|alpha_dash|max:80','name'=>'required|string|max:255','direction'=>'required|in:income,expense',
                'calculation_mode'=>'required|in:quantity_price,manual','document_prefix'=>'required|alpha_dash|max:20',
                'sort_order'=>'required|integer|min:0|max:2147483647','is_active'=>'required|in:0,1'],
            'setting'=>['id'=>'required|integer|min:1','nama'=>'required|string|max:255','valbool'=>'required|in:0,1','value'=>'nullable|string|max:255'],
        };
        Validator::make($row,$rules)->validate();
        $key = array_key_first($row);
        $query = $model::where($key,$row[$key]);
        if (in_array($type,['permission','role'],true)) $query->where('guard_name',$this->guard());
        $matches = $query->lockForUpdate()->limit(2)->get();
        if ($matches->count()>1) $this->fail('Identitas tidak unik di database.');
        $record = $matches->first();
        if ($type==='role') {
            $names = $this->parseNames($row['permissions']);
            AccessManagement::validatePermissions($names);
            $row['permissions'] = $this->names($names);
        }
        if ($type==='user') {
            $names = $this->parseNames($row['roles']);
            $roles = Role::where('guard_name',$this->guard())->whereIn('name',$names)->get();
            if ($roles->count()!==count($names)) $this->fail('Role global tidak tersedia.');
            $row['roles'] = $this->names($names);
            $units = $row['unit']!=='' ? Unit::where('nama',$row['unit'])->limit(2)->get() : collect();
            if ($row['unit']!=='' && $units->count()!==1) $this->fail('Nama unit tidak ditemukan atau ambigu.');
        }
        if ($record) {
            abort_unless($resource::canView($record),403);
            if ($type==='setting') {
                abort_unless($resource::canEdit($record),403);
                if ($row['nama']!==$record->nama) $this->fail('Nama pengaturan tidak boleh diubah.');
                $record->fill(['valbool'=>$row['valbool']==='1','value'=>$row['value']===''?null:$row['value']]);
                if (!$record->isDirty()) return 'skipped';
                $record->save();
                return 'updated';
            }
            if ($this->row($type,$record)===array_values($row)) return 'skipped';
            $this->fail('Data sudah ada dengan isi berbeda. Ubah melalui menu yang bersangkutan.');
        }
        if ($type==='setting') $this->fail('Pengaturan tidak ditemukan. Impor hanya memperbarui pengaturan yang ada.');
        if ($type==='role' || $type==='permission') {
            $record = $model::create(['name'=>$row['name'],'guard_name'=>$this->guard()]);
            if ($type==='role') {
                $record->syncPermissions($names);
                AccessManagement::auditAssignment($record,[],$names,'permissions');
            }
        } elseif ($type==='user') {
            if (strlen($row['password'])<12) $this->fail('Pengguna baru membutuhkan password minimal 12 karakter.');
            if (in_array('superadmin',$names,true)) $this->fail('Role superadmin hanya diberikan melalui UI, bukan impor.');
            $record = User::create(['email'=>$row['email'],'name'=>$row['name'],'unit_id'=>$units->first()?->id,
                'password'=>Hash::make($row['password'])]);
            AccessManagement::syncRoles($record,$roles->pluck('id')->all());
        } elseif ($type==='category') {
            if (RkaCategory::where('document_prefix',$row['document_prefix'])->exists()) $this->fail('Awalan dokumen sudah digunakan.');
            RkaCategory::create($row);
        } else {
            $model::create(['nama'=>$row['nama'],'keterangan'=>$row['keterangan']===''?null:$row['keterangan']]);
        }
        return 'created';
    }
}
