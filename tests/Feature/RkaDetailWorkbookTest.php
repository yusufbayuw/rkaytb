<?php

namespace Tests\Feature;

use App\Filament\Resources\RkaResource;
use App\Models\{Akun,RkaCategory,RkaEntry,Role,Setting,Unit,User};
use App\Services\{LegacyRkaDetailExchange,RkaDetailWorkbook};
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\{Spreadsheet,IOFactory};
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;

class RkaDetailWorkbookTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutVite();
        $this->admin = User::factory()->create()->assignRole(Role::findOrCreate('superadmin','web'));
        $this->actingAs($this->admin);
    }

    private function file(array $rows,bool $formula=false): UploadedFile
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('Detail');
        foreach ([RkaDetailWorkbook::headers(),...$rows] as $r=>$row) foreach ($row as $c=>$value) {
            $sheet->setCellValueExplicit([$c+1,$r+1],$value ?? '',is_int($value)||is_float($value)?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
        }
        if ($formula) $sheet->setCellValue('E4','=1+2');
        $path = tempnam(sys_get_temp_dir(),'rka-detail-');
        try {
            IOFactory::createWriter($book,'Xlsx')->save($path);
            return UploadedFile::fake()->createWithContent('detail.xlsx',file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function fixture(): array
    {
        return [
            [1,0,'','RKA QA'],
            [2,1,'','Kelompok QA A'],
            [3,2,'00123','Induk dengan nominal', '10.50','20.25'],
            [4,3,'00123','Anak', '5.00','15.00'],
            [5,1,'','Kelompok QA B'],
            [6,5,'00123','Rincian kedua', '8.25','12.25'],
        ];
    }

    private function mapping(array $preview): array
    {
        return [
            ['group_id'=>$preview['groups'][0]['id'],'category_id'=>RkaCategory::where('code','maintenance')->value('id')],
            ['group_id'=>$preview['groups'][1]['id'],'category_id'=>RkaCategory::where('code','salary')->value('id')],
        ];
    }

    private function reject(callable $action,string $message): void
    {
        try { $action(); $this->fail('Unsafe import accepted'); }
        catch (ValidationException $e) { $this->assertStringContainsString($message,implode(' ',collect($e->errors())->flatten()->all())); }
    }

    private function bytes($response): UploadedFile
    {
        ob_start();
        try {
            $response->sendContent();
            return UploadedFile::fake()->createWithContent('detail.xlsx',(string)ob_get_contents());
        } finally { ob_end_clean(); }
    }

    public function test_preview_and_import_preserve_tree_and_mixed_parent_amount_then_export_reimport(): void
    {
        $service = app(LegacyRkaDetailExchange::class);
        $unit = Unit::create(['nama'=>'Unit QA A']);
        $target = Unit::create(['nama'=>'Unit QA B']);
        $account = Akun::create(['nama'=>'00123']);
        $file = $this->file($this->fixture());
        $p = $service->preview($file);
        $this->assertSame(6,$p['rows']);
        $this->assertSame('71.25',$p['total']);
        $this->assertSame('30.75',$p['mixed'][0]['amount']);
        $this->assertSame(0,RkaEntry::count());
        $mapping = $this->mapping($p);
        $this->reject(fn ()=>$service->import($file,$unit->id,$mapping,false,$p['fingerprint']),'Konfirmasikan');
        $this->assertSame(0,RkaEntry::count());
        $result = $service->import($file,$unit->id,$mapping,true,$p['fingerprint']);
        $this->assertSame(['created'=>6,'total'=>'71.25','direct'=>1],$result);
        $parent = RkaEntry::where('uraian','Induk dengan nominal')->sole();
        $direct = RkaEntry::where('uraian','Induk dengan nominal (Anggaran langsung)')->sole();
        $this->assertSame($parent->id,$direct->parent_id);
        $this->assertSame('50.75',$parent->total);
        $this->assertSame('30.75',$direct->total);
        $this->assertSame((string)$account->id,$direct->nomor_akun);
        $this->assertSame('10.50',$direct->januari);
        $this->assertSame('20.25',$direct->februari);
        $this->assertSame('20.50',RkaEntry::where('uraian','Rincian kedua')->sole()->total);
        $this->reject(fn ()=>$service->import($file,$unit->id,$mapping,true,$p['fingerprint']),'sudah berisi');
        $this->assertSame(6,RkaEntry::count());

        $exported = $this->bytes($service->export($unit->id));
        $re = app(RkaDetailWorkbook::class)->read($exported);
        $this->assertSame('71.25',$re['total']);
        $this->assertSame([], $re['mixed']);
        $this->assertSame(7,$re['rows']);
        $this->assertSame('00123',collect($re['nodes'])->firstWhere('name','Anak')['account']);
        $this->assertSame('15.00',collect($re['nodes'])->firstWhere('name','Anak')['months'][2]);
        $this->assertSame(6,$service->import($exported,$target->id,$this->mapping($re),false,$re['fingerprint'])['created']);
        $this->assertSame(12,RkaEntry::count());
        $this->assertSame('50.75',RkaEntry::where('unit_nama',$target->id)->where('uraian','Induk dengan nominal')->sole()->total);

        $this->actingAs(User::factory()->create(['unit_id'=>$unit->id]));
        $this->assertFalse($service->canImport());
        $this->assertSame([$unit->id=>$unit->nama],$service->exportUnits());
        $this->assertSame('71.25',app(RkaDetailWorkbook::class)->read($this->bytes($service->export($unit->id)))['total']);
    }

    public function test_rejects_orphans_duplicates_cycles_formulas_invalid_money_unmapped_accounts_and_stale_uploads(): void
    {
        $service = app(LegacyRkaDetailExchange::class);
        $unit = Unit::create(['nama'=>'Unit QA']);
        $rows = $this->fixture();
        foreach ([
            [[7,999,'00123','Orphan','1'],'hierarki'],
            [[7,8,'00123','Cycle','1'],'hierarki'],
            [[3,2,'00123','Duplicate','1'],'ID berulang'],
            [[7,2,'00123','Negative','-1'],'nominal tidak valid'],
        ] as [$row,$message]) {
            $this->reject(fn ()=>$service->preview($this->file([...$rows,$row])),$message);
        }
        $this->reject(fn ()=>$service->preview($this->file($rows,true)),'rumus');
        $file = $this->file($rows);
        $p = $service->preview($file);
        $mapping = $this->mapping($p);
        $this->reject(fn ()=>$service->import($file,$unit->id,$mapping,true,'wrong'),'Berkas berubah');
        $this->reject(fn ()=>$service->import($file,$unit->id,$mapping,true,$p['fingerprint']),'belum tersedia');
        $this->assertSame(0,RkaEntry::count());
        $this->reject(fn ()=>$service->import($file,$unit->id,[$mapping[0]],true,$p['fingerprint']),'Petakan setiap');
        $this->assertSame(0,RkaEntry::count());
    }

    public function test_template_and_filament_actions_are_available_and_lock_preserved(): void
    {
        $service = app(LegacyRkaDetailExchange::class);
        $unit = Unit::create(['nama'=>'Unit QA']);
        Akun::create(['nama'=>'00123']);
        $template = $this->bytes($service->template());
        $this->assertSame(3,app(RkaDetailWorkbook::class)->read($template)['rows']);
        $file = $this->file($this->fixture());
        $p = $service->preview($file);
        $page = RkaResource::getPages()['index']->getPage();
        Livewire::test($page)->assertSee('Impor Detail XLSX')->assertSee('Template Detail')
            ->callAction('templateDetail')->assertFileDownloaded('template-rka-detail.xlsx');
        Livewire::test($page)
            ->callAction('importDetail',data:['unit'=>$unit->id,'file'=>$file,'mapping'=>$this->mapping($p),
                'acceptMixed'=>true,'fingerprint'=>$p['fingerprint'],'mixed'=>true])
            ->assertHasNoActionErrors();
        $this->assertSame(6,RkaEntry::count());
        Livewire::test($page)->assertSee('Ekspor Detail XLSX')->callAction('exportDetail',data:['unit'=>$unit->id])
            ->assertFileDownloaded('rka-detail-unit-'.$unit->id.'.xlsx');
        Setting::initializeDefaults();
        Setting::findOrFail(1)->update(['valbool'=>true]);
        $this->assertFalse($service->canImport());
        $this->assertTrue(RkaResource::canViewAny());
    }
}
