<?php

namespace Tests\Feature;

use App\Filament\Resources\{AkunResource, PermissionResource, RkaCategoryResource, RoleResource, SettingResource, UnitResource, UserResource};
use App\Models\{Akun, RkaCategory, RkaEntry, Role, Setting, Unit, User};
use App\Services\MasterSpreadsheetService;
use App\Support\{LegacyRkaAccess, RkaEntryAccess, StandardPermissions};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\{Spreadsheet, IOFactory};
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MasterSpreadsheetTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutVite();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(Role::findOrCreate('superadmin','web'));
        $this->actingAs($this->admin);
    }

    private function file(array $rows, bool $formula = false): UploadedFile
    {
        $book = new Spreadsheet();
        foreach ($rows as $r=>$row) foreach ($row as $c=>$value) {
            $book->getActiveSheet()->setCellValueExplicit([$c+1,$r+1],(string)$value,DataType::TYPE_STRING);
        }
        if ($formula) $book->getActiveSheet()->setCellValue('A2','=1+2');
        $path = tempnam(sys_get_temp_dir(),'rka-master-');
        try {
            IOFactory::createWriter($book,'Xlsx')->save($path);
            return UploadedFile::fake()->createWithContent('master.xlsx',file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function exported(string $type, $query = null, bool $template = false): UploadedFile
    {
        $response = app(MasterSpreadsheetService::class)->download($type,$query,$template);
        ob_start();
        try {
            $response->sendContent();
            return UploadedFile::fake()->createWithContent('master.xlsx',(string)ob_get_contents());
        } finally { ob_end_clean(); }
    }

    private function reject(callable $action, string $message): void
    {
        try { $action(); $this->fail('Unsafe spreadsheet accepted'); }
        catch (ValidationException $e) {
            $this->assertStringContainsString($message,implode(' ',collect($e->errors())->flatten()->all()));
        }
    }

    public function test_role_catalog_sync_and_superadmin_priority_preserve_business_locks(): void
    {
        $finance = Role::findOrCreate('admin-keuangan','web');
        $custom = Permission::findOrCreate('Keep:Finance','web');
        $finance->givePermissionTo($custom);
        StandardPermissions::sync();
        StandardPermissions::sync();
        $this->assertSame([$custom->id],$finance->fresh()->permissions->pluck('id')->all());
        $this->admin->assignRole($finance);
        $this->get('/admin/roles')->assertOk()->assertSee('Peran Workspace RKA')->assertSee('Pemilik Organisasi')
            ->assertSee('admin-keuangan');
        $this->assertTrue(RkaEntryAccess::canWrite());
        $this->assertTrue(LegacyRkaAccess::canWrite($this->admin));
        Setting::initializeDefaults();
        Setting::findOrFail(1)->update(['valbool'=>true]);
        $this->assertFalse(RkaEntryAccess::canWrite());
        $this->assertFalse(LegacyRkaAccess::canWrite($this->admin));
        $this->actingAs(User::factory()->create()->assignRole($finance));
        $this->assertFalse(RkaEntryAccess::canWrite());
    }

    public function test_master_templates_exports_and_imports_roundtrip_without_overwriting(): void
    {
        $service = app(MasterSpreadsheetService::class);
        StandardPermissions::sync();
        Setting::initializeDefaults();
        $cases = [
            'unit'=>[['nama','keterangan'],['SD QA','Unit demo']],
            'akun'=>[['nama','keterangan'],['00123','Akun contoh']],
            'category'=>[['code','name','direction','calculation_mode','document_prefix','sort_order','is_active'],
                ['qa','Kategori QA','expense','manual','QA','8','1']],
            'permission'=>[['name'],['Keep:QA']],
            'role'=>[['name','permissions'],['qa-role','Keep:QA']],
            'user'=>[['email','name','unit','roles','password'],
                ['qa@example.test','QA user','SD QA','qa-role','qa-user-password']],
        ];
        foreach ($cases as $type=>$rows) {
            $result = $service->import($type,$this->file($rows));
            $this->assertSame(['created'=>1,'updated'=>0,'skipped'=>0],$result,$type);
            $export = $this->exported($type);
            $this->assertSame(0,$service->import($type,$export)['created'],$type);
            $templateFile = $this->exported($type,null,true);
            $template = IOFactory::load($templateFile->getRealPath());
            try {
                $this->assertSame($rows[0],$template->getActiveSheet()->toArray()[0],$type);
            } finally { $template->disconnectWorksheets(); }
        }
        $user = User::where('email','qa@example.test')->sole();
        $this->assertTrue(Hash::check('qa-user-password',$user->password));
        $this->assertTrue($user->hasRole('qa-role'));
        $exportFile = $this->exported('user');
        $export = IOFactory::load($exportFile->getRealPath());
        try {
            foreach (array_slice($export->getActiveSheet()->toArray(),1) as $row) $this->assertEmpty($row[4]);
        } finally { $export->disconnectWorksheets(); }
        $this->assertSame(1,$service->import('setting',$this->file([['id','nama','valbool','value'],
            ['1','Kunci Anggaran','1','']]))['updated']);
        $this->assertTrue(Setting::flag(1));
        $this->assertSame(0,$service->import('setting',$this->exported('setting'))['updated']);
        $this->assertTrue(Akun::where('nama','00123')->exists());
    }

    public function test_rejects_conflicts_formulas_privileged_user_import_and_unauthorized_actions(): void
    {
        $service = app(MasterSpreadsheetService::class);
        Unit::create(['nama'=>'Existing','keterangan'=>'Do not overwrite']);
        $this->reject(fn ()=>$service->import('unit',$this->file([
            ['nama','keterangan'],['New','Test'],['Existing','Changed'],
        ])),'Baris 3');
        $this->assertFalse(Unit::where('nama','New')->exists());
        $this->assertSame('Do not overwrite',Unit::where('nama','Existing')->sole()->keterangan);
        $this->reject(fn ()=>$service->import('unit',$this->file([['nama','keterangan'],['X','']],true)),'rumus');
        $this->reject(fn ()=>$service->import('user',$this->file([
            ['email','name','unit','roles','password'],['other@example.test','Other','','superadmin','test-password-12'],
        ])),'superadmin');
        $this->assertFalse(User::where('email','other@example.test')->exists());
        $this->actingAs(User::factory()->create());
        $this->assertFalse($service->canImport('user'));
        try {
            $service->import('user',$this->file([['email','name','unit','roles','password'],['other@example.test','Other','','','test-password-12']]));
            $this->fail('Unauthorized import');
        } catch (HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
    }

    public function test_each_master_menu_displays_consistent_actions_and_unit_import_executes(): void
    {
        foreach ([AkunResource::class,PermissionResource::class,RkaCategoryResource::class,RoleResource::class,
            SettingResource::class,UnitResource::class,UserResource::class] as $resource) {
            Livewire::test($resource::getPages()['index']->getPage())
                ->assertSee('Ekspor XLSX')->assertSee('Template XLSX')->assertSee('Impor XLSX');
        }
        Livewire::test(UnitResource::getPages()['index']->getPage())
            ->callAction('importXlsx',data:['file'=>$this->file([['nama','keterangan'],['Import UI','QA']])])
            ->assertHasNoActionErrors();
        $this->assertTrue(Unit::where('nama','Import UI')->exists());
        Livewire::test(UnitResource::getPages()['index']->getPage())
            ->callAction('exportXlsx')->assertFileDownloaded('unit.xlsx');
        Livewire::test(UnitResource::getPages()['index']->getPage())
            ->callAction('templateXlsx')->assertFileDownloaded('template-unit.xlsx');

    }
}
