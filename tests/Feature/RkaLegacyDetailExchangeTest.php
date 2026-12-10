<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaLegacyImport;
use App\Filament\Resources\RkaResource;
use App\Models\{Akun, RkaCategory, RkaEntry, Role, Setting, Unit, User};
use App\Models\RkaPlatform\{BudgetLine, Cycle, Membership, Organization, Unit as WorkspaceUnit};
use App\Services\{LegacyRkaDetailExchange,RkaDetailWorkbook};
use App\Services\RkaPlatform\LegacyBudgetTransfer;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\{Spreadsheet,IOFactory};
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;

class RkaLegacyDetailExchangeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutVite();
        $this->admin=User::factory()->create()->assignRole(Role::findOrCreate('superadmin','web'));
        $this->actingAs($this->admin);
    }

    private function file(array $rows,bool $formula=false): UploadedFile
    {
        $book=new Spreadsheet();
        $sheet=$book->getActiveSheet()->setTitle('Detail');
        foreach ([['root','child','  ','URAIAN',...range(1,12)],...$rows] as $r=>$row) foreach ($row as $c=>$value) {
            $sheet->setCellValueExplicit([$c+1,$r+1],$value??'',is_int($value)||is_float($value)?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
        }
        if ($formula) $sheet->setCellValue('E4','=1+2');
        $path=tempnam(sys_get_temp_dir(),'rka-detail-');
        try {
            IOFactory::createWriter($book,'Xlsx')->save($path);
            return UploadedFile::fake()->createWithContent('detail.xlsx',file_get_contents($path));
        } finally { $book->disconnectWorksheets(); unlink($path); }
    }

    private function download($response): UploadedFile
    {
        ob_start();
        try {
            $response->sendContent();
            return UploadedFile::fake()->createWithContent('detail.xlsx',(string)ob_get_contents());
        } finally { ob_end_clean(); }
    }

    private function reject(callable $operation,string $message): void
    {
        try { $operation(); $this->fail('Unsafe exchange accepted'); }
        catch (ValidationException $e) { $this->assertStringContainsString($message,implode(' ',collect($e->errors())->flatten()->all())); }
    }

    private function fixture(): array
    {
        return [[1,'','','ANGGARAN UNIT QA'],[2,1,'','Maintenance'],[3,2,'0042','Induk QA','10.125','20.125'],
            [4,3,'0042','Anak QA','5.00','15.00'],[5,1,'','Gaji'],[6,5,'0007','Rincian gaji','8.25','12.25']];
    }

    private function mapping(): array
    {
        return [['group_id'=>2,'category_id'=>RkaCategory::where('code','maintenance')->value('id')],
            ['group_id'=>5,'category_id'=>RkaCategory::where('code','salary')->value('id')]];
    }

    public function test_import_preview_ui_confirmations_and_exact_export_roundtrip(): void
    {
        $service=app(LegacyRkaDetailExchange::class);
        $unit=Unit::create(['nama'=>'Unit QA']);
        $target=Unit::create(['nama'=>'Unit salinan']);
        $account=Akun::create(['nama'=>'0042']);
        $file=$this->file($this->fixture());
        $page=Livewire::test(RkaLegacyImport::class)->set('unitId',$unit->id)->set('file',$file)
            ->call('inspect')->assertHasNoErrors()->assertSet('preview.rounding_count',2)
            ->assertSet('preview.missing_accounts',['0007'])->assertSet('preview.total','70.76')
            ->assertSee('Baris induk dengan nominal sendiri');
        $mapping=$this->mapping();
        foreach($mapping as $item) $page->set('mapping.'.$item['group_id'],$item['category_id']);
        $this->assertSame(0,RkaEntry::count());
        $page->call('importDetailWorkbook')->assertHasErrors('file');
        $page->set('acceptMixed',true)->call('importDetailWorkbook')->assertHasErrors('file');
        $page->set('acceptRounding',true)->call('importDetailWorkbook')->assertHasErrors('file');
        $this->assertSame(0,RkaEntry::count());
        $this->assertSame(1,Akun::count());
        $page->set('createAccounts',true)->call('importDetailWorkbook')->assertHasNoErrors()->assertRedirect(RkaResource::getUrl('index'));
        $this->assertSame(6,RkaEntry::count());
        $this->assertSame(2,Akun::count());
        $direct=RkaEntry::where('uraian','Induk QA (Anggaran langsung)')->sole();
        $this->assertSame('30.26',$direct->total);
        $this->assertSame('10.13',$direct->januari);
        $this->assertSame((string)$account->id,$direct->nomor_akun);
        $this->assertSame('50.26',RkaEntry::where('uraian','Induk QA')->sole()->total);
        $this->assertSame('20.50',RkaEntry::where('uraian','Rincian gaji')->sole()->total);
        $this->assertSame(0,BudgetLine::count());
        $p=$service->preview($file);
        $this->reject(fn()=>$service->import($file,$unit->id,$mapping,true,$p['fingerprint'],true),'sudah berisi');
        $this->assertSame(6,RkaEntry::count());

        $exported=$this->download($service->export($unit->id));
        $parsed=app(RkaDetailWorkbook::class)->read($exported);
        $this->assertSame('70.76',$parsed['total']);
        $this->assertSame(7,$parsed['rows']);
        $this->assertSame([], $parsed['mixed']);
        $this->assertSame('0042',collect($parsed['nodes'])->firstWhere('name','Anak QA')['account']);
        $groupMapping=collect($parsed['groups'])->map(fn($g)=>['group_id'=>$g['id'],'category_id'=>RkaCategory::where('name',$g['name'])->sole()->id])->all();
        $this->assertSame(6,$service->import($exported,$target->id,$groupMapping,false,$parsed['fingerprint'])['created']);
        $this->assertSame(12,RkaEntry::count());
        $this->assertSame(2,Akun::count());
    }

    public function test_template_and_headers_use_existing_active_categories_and_respect_permissions(): void
    {
        $unit=Unit::create(['nama'=>'Unit QA']);
        $service=app(LegacyRkaDetailExchange::class);
        $template=$this->download($service->template());
        $p=app(RkaDetailWorkbook::class)->read($template);
        $this->assertSame(RkaCategory::where('is_active',true)->count(),count($p['groups']));
        $this->assertSame('0.00',$p['total']);
        $page=RkaResource::getPages()['index']->getPage();
        Livewire::test($page)->assertSee('Impor Detail XLSX')->assertSee('Template Detail XLSX')
            ->callAction('templateDetail')->assertFileDownloaded('template-rka-detail.xlsx');
        $this->get(RkaLegacyImport::getUrl())->assertOk();
        Setting::initializeDefaults();
        Setting::findOrFail(1)->update(['valbool'=>true]);
        $this->assertFalse($service->canImport());
        Livewire::test($page)->assertDontSee('Impor Detail XLSX')->assertSee('Template Detail XLSX');
        $this->get(RkaLegacyImport::getUrl())->assertForbidden();
        Setting::findOrFail(1)->update(['valbool'=>false]);
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        session()->invalidate();
        $this->actingAs(User::factory()->create(['unit_id'=>$unit->id]));
        $this->assertFalse($service->canImport());
        $this->get(RkaLegacyImport::getUrl())->assertForbidden();
    }

    public function test_rejects_bad_structure_formula_stale_preview_conflicting_accounts_and_auto_mode(): void
    {
        $unit=Unit::create(['nama'=>'QA']);
        $service=app(LegacyRkaDetailExchange::class);
        foreach ([[[7,999,'','Orphan','1'],'hierarki'],[[3,2,'','Duplicate','1'],'ID berulang'],
            [[7,2,'','Negatif','-1'],'nominal tidak valid']] as [$row,$message]) {
            $this->reject(fn()=>$service->preview($this->file([...$this->fixture(),$row])),$message);
        }
        $this->reject(fn()=>$service->preview($this->file($this->fixture(),true)),'rumus');
        $file=$this->file($this->fixture());
        $p=$service->preview($file);
        $this->reject(fn()=>$service->import($file,$unit->id,$this->mapping(),true,'wrong',true,true,$p['missing_accounts']),'Berkas berubah');
        $this->reject(fn()=>$service->import($file,$unit->id,$this->mapping(),true,$p['fingerprint'],true,true,[]),'Master akun berubah');
        Setting::initializeDefaults();
        Setting::findOrFail(2)->update(['valbool'=>true]);
        $this->assertTrue($service->preview($file)['account_mode_auto']);
        $this->reject(fn()=>$service->import($file,$unit->id,$this->mapping(),true,$p['fingerprint'],true,true,$p['missing_accounts']),'Nomor Akun Otomatis');
        Setting::findOrFail(2)->update(['valbool'=>false]);
        $rows=$this->fixture();
        $rows[2][2]='ABC';
        $rows[3][2]='abc';
        $this->reject(fn()=>$service->preview($this->file($rows)),'huruf besar/kecil');
        $this->assertSame(0,RkaEntry::count());
    }

    public function test_cutover_and_occupied_scope_cannot_be_bypassed_and_new_accounts_roll_back(): void
    {
        $unit=Unit::create(['nama'=>'QA']);
        $category=RkaCategory::where('code','maintenance')->sole();
        $org=Organization::create(['name'=>'QA','slug'=>'qa-detail']);
        $target=WorkspaceUnit::create(['organization_id'=>$org->id,'name'=>'QA','code'=>'QA']);
        Membership::create(['organization_id'=>$org->id,'user_id'=>$this->admin->id,'roles'=>['owner'],'active'=>true]);
        $cycle=Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2037','year'=>2037,'starts_on'=>'2037-01-01','ends_on'=>'2037-12-31',
            'settings'=>['budget_profile'=>['income_categories'=>['REV'],'expense_categories'=>['COST']]]]);
        $existing=RkaEntry::create(['unit_nama'=>(string)$unit->id,'category_id'=>$category->id,'uraian'=>'Existing','volume'=>'1','harga_satuan'=>'2','januari'=>'2']);
        $service=app(LegacyRkaDetailExchange::class);
        $file=$this->file($this->fixture());
        $p=$service->preview($file);
        $this->reject(fn()=>$service->import($file,$unit->id,$this->mapping(),true,$p['fingerprint'],true,true,$p['missing_accounts']),'sudah berisi');
        $this->assertSame(0,Akun::count());
        $transfer=app(LegacyBudgetTransfer::class);
        $t=$transfer->preview($cycle,$this->admin->id,$unit->id,$category->id,$target->id,'COST');
        $transfer->transfer($cycle,$this->admin->id,$unit->id,$category->id,$target->id,'COST',$t['fingerprint'],true);
        $this->reject(fn()=>$service->import($file,$unit->id,$this->mapping(),true,$p['fingerprint'],true,true,$p['missing_accounts']),'sudah dialihkan');
        $this->assertSame(1,RkaEntry::count());
        $this->assertSame('2.00',$existing->fresh()->total);
        $this->assertSame(0,Akun::count());
        $this->assertSame(1,BudgetLine::count());
    }

    public function test_reference_shape_284_rows_36_high_precision_cells_and_one_mixed_parent(): void
    {
        $unit=Unit::create(['nama'=>'Synthetic 284']);
        $categories=RkaCategory::where('direction','expense')->orderBy('id')->get()->take(5);
        $this->assertCount(5,$categories);
        $rows=[[1,0,'','QA Root']];
        $next=2; $mapping=[]; $parents=[];
        foreach($categories as $category) {
            $id=$next++;
            $rows[]=[$id,1,'',$category->name];
            $mapping[]=['group_id'=>$id,'category_id'=>$category->id];
            $parents[]=$id;
        }
        // 1 root + 5 categories + 32 subgroups = 38 parents. All other rows are leaves.
        $groups=[];
        for($i=0;$i<32;$i++) {
            $id=$next++;
            $groups[]=$id;
            $rows[]=[$id,$parents[$i%5],$i===0?'0001':'','QA Group '.$i,$i===0?7:0];
        }
        for($i=0;$i<246;$i++) {
            $amounts=$i<3?array_fill(0,12,12345.67891234567):[1];
            $rows[]=[$next++,$groups[$i%32],str_pad((string)(($i%54)+1),4,'0',STR_PAD_LEFT),'QA Leaf '.$i,...$amounts];
        }
        $file=$this->file($rows);
        $service=app(LegacyRkaDetailExchange::class);
        $p=$service->preview($file);
        $this->assertSame(284,$p['rows']);
        $this->assertSame(36,$p['rounding_count']);
        $this->assertCount(1,$p['mixed']);
        $this->assertCount(54,$p['missing_accounts']);
        $this->assertSame('444694.48',$p['total']);
        $this->reject(fn()=>app(RkaDetailWorkbook::class)->read($file),'Baris');
        $result=$service->import($file,$unit->id,$mapping,true,$p['fingerprint'],true,true,$p['missing_accounts']);
        $this->assertSame(284,$result['created']);
        $this->assertSame(54,$result['accounts_created']);
        $this->assertSame('444694.48',$result['total']);
        $this->assertSame(247,RkaEntry::where('is_parent',false)->count());
        $this->assertSame('444694.48',RkaEntry::whereNull('parent_id')->get()->reduce(fn($sum,$r)=>bcadd($sum,$r->total,2),'0.00'));
        $exported=$this->download($service->export($unit->id));
        $re=app(RkaDetailWorkbook::class)->read($exported);
        $this->assertSame($result['total'],$re['total']);
        $this->assertSame(285,$re['rows']);
    }
}
