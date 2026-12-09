<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaPlatformWorkspace;
use App\Models\RkaPlatform\{BudgetLine, Cycle, Membership, Organization, Unit};
use App\Models\User;
use App\Services\RkaPlatform\{BudgetSpreadsheetImporter, FinancialApprovalService, BudgetSummaryService};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\TestCase;

class RkaPlatformBudgetImportTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::create(['name' => 'Import fixture', 'slug' => 'import-fixture']);
        $a = Unit::create(['organization_id' => $org->id, 'name' => 'Unit A', 'code' => 'A']);
        $b = Unit::create(['organization_id' => $org->id, 'name' => 'Unit B', 'code' => 'B']);
        $cycle = Cycle::create(['organization_id' => $org->id, 'name' => 'RKA 2037', 'year' => 2037,
            'starts_on' => '2037-01-01', 'ends_on' => '2037-12-31',
            'settings' => ['budget_profile' => ['income_categories' => ['REV'], 'expense_categories' => ['COST']]]]);
        $manager = User::factory()->create();
        $finance = User::factory()->create();
        $guest = User::factory()->create();
        foreach ([[$manager,'unit_manager',$a->id],[$finance,'finance',null],[$guest,'contributor',$a->id]] as [$user,$role,$unit]) {
            Membership::create(['organization_id' => $org->id, 'user_id' => $user->id, 'roles' => [$role], 'unit_id' => $unit, 'active' => true]);
        }
        return compact('org','a','b','cycle','manager','finance','guest');
    }

    private function file(array $rows,bool $activity=false): UploadedFile
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Anggaran');
        $sheet->fromArray([['Kategori','Uraian','Akun','Kelompok','Subkelompok','Satuan','Volume','Harga satuan','Nominal',
            ...array_map(fn ($i) => sprintf('2037-%02d', $i), range(1,12)),...($activity ? ['Jadwal kegiatan'] : [])]], null, 'A1');
        foreach ($rows as $i => $row) {
            foreach ($row as $j => $value) {
                if ($value !== null) $sheet->setCellValueExplicit([$j+1,$i+2], (string)$value,
                    str_starts_with((string)$value,'=') ? DataType::TYPE_FORMULA : DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'budget-import-');
        try {
            (new XlsxWriter($book))->save($path);
            return UploadedFile::fake()->createWithContent('anggaran.xlsx', file_get_contents($path));
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    private function invalid(callable $callback, string $class = ValidationException::class): void
    {
        try {
            $callback();
            $this->fail('Import unexpectedly accepted.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);
        }
    }

    public function test_preview_and_atomic_import_reuse_draft_calculation_and_independent_approval(): void
    {
        extract($this->fixture());
        $svc = app(BudgetSpreadsheetImporter::class);
        $file = $this->file([
            ['COST','Market Day','0042','Program','Acara','paket','7','1.25','8.75','5','3.75'],
            ['REV','Pendapatan','0010','','','','','','12.50'],
        ]);
        $before = DB::table('rka_budget_lines')->count();
        $page = Livewire::actingAs($manager)->test(RkaPlatformWorkspace::class)
            ->set('budgetFile',$file)->call('previewBudgetImport')->assertHasNoErrors()
            ->assertSee('2 rincian untuk Unit A');
        $summary = $page->get('budgetImportPreview');
        $this->assertSame(['COST'=>'8.75','REV'=>'12.50'],$summary['totals']);
        $this->assertSame($before,BudgetLine::count());
        $this->invalid(fn () => $svc->commit($cycle,$manager->id,null,$file,''));
        $this->invalid(fn () => $svc->preview($cycle,$manager->id,$b->id,$file),AuthorizationException::class);
        $this->invalid(fn () => $svc->preview($cycle,$guest->id,null,$file),AuthorizationException::class);
        $changed = $this->file([['REV','Changed','0010','','','','','','5']]);
        $this->invalid(fn () => $svc->commit($cycle,$manager->id,null,$changed,$summary['fingerprint']));
        $this->assertSame($before,BudgetLine::count());
        $page->call('commitBudgetImport')->assertHasNoErrors()->assertSet('budgetImportPreview',[]);
        $this->assertSame(2,BudgetLine::count());
        $cost = BudgetLine::where('category','COST')->sole();
        $this->assertSame('0042',$cost->account_code);
        $this->assertSame('8.75',$cost->amount);
        $this->assertSame('5.00',$cost->period_amounts['2037-01']);
        $this->assertSame('7.0000',$cost->metadata['budget_detail']['quantity']);
        $this->assertSame('draft',$cost->status);
        $this->assertSame($a->id,$cost->unit_id);
        $this->invalid(fn () => $svc->preview($cycle,$finance->id,$a->id,$file));
        $this->invalid(fn () => app(FinancialApprovalService::class)->approveBudget($cost,$manager->id),AuthorizationException::class);
        foreach (BudgetLine::all() as $line) app(FinancialApprovalService::class)->approveBudget($line,$finance->id);
        $report = app(BudgetSummaryService::class)->preview($cycle,BudgetSummaryService::profileFor($cycle));
        $this->assertSame('8.75',$report['cost']);
        $this->assertSame('12.50',$report['income']);
        $cost->update(['amount'=>'9.00']);
        $this->invalid(fn () => $svc->preview($cycle,$finance->id,$a->id,$this->file([
            ['COST','Market Day','0042','Program','Acara','paket','7','1.25','8.75','5','3.75'],
        ])));
        $this->assertSame(2,BudgetLine::count());
    }

    public function test_invalid_rows_duplicate_rows_and_scope_changes_never_write_partial_drafts(): void
    {
        extract($this->fixture());
        $svc = app(BudgetSpreadsheetImporter::class);
        $valid = ['COST','A','0001','','','','','','10'];
        foreach ([
            [$valid,['COST','Wrong monthly','','','','','','','10','9']],
            [$valid,['UNKNOWN','Unknown category','','','','','','','10']],
            [$valid,['COST','Mismatch','','','','','2','5','11']],
            [$valid,['COST','Formula','','','','','','','=1+1']],
            [$valid,$valid],
        ] as $rows) {
            $this->invalid(fn () => $svc->preview($cycle,$manager->id,null,$this->file($rows)));
            $this->assertSame(0,BudgetLine::count());
        }
        $file = $this->file([$valid]);
        $summary = $svc->preview($cycle,$finance->id,$a->id,$file);
        $this->invalid(fn () => $svc->commit($cycle,$finance->id,$b->id,$file,$summary['fingerprint']));
        $cycle->update(['status'=>'closed']);
        $this->invalid(fn () => $svc->commit($cycle,$finance->id,$a->id,$file,$summary['fingerprint']));
        $this->assertSame(0,BudgetLine::count());
    }

    public function test_import_reports_all_invalid_rows_in_one_preview_without_partial_writes(): void
    {
        extract($this->fixture());
        $svc = app(BudgetSpreadsheetImporter::class);
        $valid = ['COST','Valid line','0001','','','','','','10'];
        $clean = $this->file([$valid]);
        $summary = $svc->preview($cycle,$manager->id,null,$clean);
        $bad = $this->file([
            $valid,
            ['COST','Wrong monthly','','','','','','','10','9'],
            ['UNKNOWN','Wrong category','','','','','','','10'],
            ['COST','Formula','','','','','','','=1+1'],
            ['COST','Mismatch','','','','','2','5','11'],
        ]);
        $expected = [
            'Baris 3: Total rencana bulanan harus sama dengan nominal anggaran.',
            'Baris 4: Pilih kategori anggaran yang telah ditetapkan keuangan.',
            'Baris 5: Gunakan nilai, bukan rumus/error Excel.',
            'Baris 6: Nominal tidak sama dengan volume × harga satuan.',
        ];
        $before = DB::table('rka_audit_events')->count();
        foreach ([
            fn () => $svc->preview($cycle,$manager->id,null,$bad),
            fn () => $svc->commit($cycle,$manager->id,null,$bad,$summary['fingerprint']),
            fn () => $svc->preview($cycle,$finance->id,$a->id,$bad),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Invalid import must be rejected.');
            } catch (ValidationException $e) {
                $this->assertSame($expected,$e->errors()['budgetFile']);
            }
        }
        $page = Livewire::actingAs($manager)->test(RkaPlatformWorkspace::class)
            ->set('budgetFile',$clean)->call('previewBudgetImport')->assertHasNoErrors()
            ->set('budgetFile',$bad)->call('previewBudgetImport')->assertHasErrors(['budgetFile'])
            ->assertSet('budgetImportPreview',[])
            ->assertSee('4 baris perlu diperbaiki. Tidak ada rincian yang diimpor.');
        foreach ($expected as $message) $page->assertSee($message);
        $this->assertSame(0,BudgetLine::count());
        $this->assertSame($before,DB::table('rka_audit_events')->count());
        $page->set('budgetFile',$clean)->call('previewBudgetImport')->assertHasNoErrors()
            ->call('commitBudgetImport')->assertHasNoErrors();
        $this->assertSame(1,BudgetLine::count());
        $this->assertSame('draft',BudgetLine::sole()->status);
    }

    public function test_generated_template_has_cycle_headers_and_is_readable_by_importer(): void
    {
        extract($this->fixture());
        $response = app(BudgetSpreadsheetImporter::class)->template($cycle,$manager->id,null);
        $path = tempnam(sys_get_temp_dir(),'budget-template-');
        ob_start();
        $response->sendContent();
        file_put_contents($path,ob_get_clean());
        try {
            $book = (new XlsxReader())->load($path);
            $sheet = $book->getSheetByName('Anggaran');
            $this->assertSame('2037-01',$sheet->getCell('J1')->getValue());
            $this->assertSame('2037-12',$sheet->getCell('U1')->getValue());
            $this->assertSame('Jadwal kegiatan',$sheet->getCell('V1')->getValue());
            $this->assertNotNull($book->getSheetByName('Panduan'));
            $sheet->setCellValue('A2','COST')->setCellValue('B2','Template row')->setCellValueExplicit('C2','0001',DataType::TYPE_STRING)->setCellValue('I2',10);
            (new XlsxWriter($book))->save($path);
            $file = UploadedFile::fake()->createWithContent('template-filled.xlsx',file_get_contents($path));
            $book->disconnectWorksheets();
            $preview = app(BudgetSpreadsheetImporter::class)->preview($cycle,$manager->id,null,$file);
            $this->assertSame(['COST'=>'10.00'],$preview['totals']);
            $this->assertSame(0,BudgetLine::count());
        } finally {
            unlink($path);
        }
    }

    public function test_import_review_groups_independent_drafts_and_requires_a_fresh_complete_preview(): void
    {
        extract($this->fixture());
        $svc = app(BudgetSpreadsheetImporter::class);
        $review = app(\App\Services\RkaPlatform\BudgetImportReview::class);
        $tasks = app(\App\Services\RkaPlatform\TaskInboxService::class);
        $file = $this->file([
            ['COST','Review acara','0001','','','','','','10'],
            ['REV','Review penerimaan','0002','','','','','','20'],
        ]);
        $preview = $svc->preview($cycle,$manager->id,null,$file);
        $svc->commit($cycle,$manager->id,null,$file,$preview['fingerprint']);
        $line = BudgetLine::where('name','Review acara')->sole();
        $create = function ($unit, $creator, $name, bool $imported) use ($org,$cycle) {
            return BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
                'name'=>$name,'category'=>'COST','amount'=>'100.00','created_by'=>$creator->id,
                'metadata'=>$imported ? ['budget_import_key'=>hash('sha256',$name)] : null]);
        };
        $own = $create($a,$finance,'Draf sendiri',true);
        $manual = $create($a,$manager,'Draf manual',false);
        $other = $create($b,$manager,'Draf unit B',true);
        $allTasks = collect($tasks->forCycle($org->id,$cycle->id,$finance->id));
        $this->assertSame('Unit A · 2 rincian',$allTasks->firstWhere('key','budget-import:'.$a->id)['detail']);
        $this->assertNull($allTasks->firstWhere('key','budget:'.$line->id));
        $this->assertNotNull($allTasks->firstWhere('key','budget:'.$manual->id));
        $this->assertNotNull($allTasks->firstWhere('key','budget-import:'.$b->id));
        $this->invalid(fn () => $review->preview($cycle,$manager->id,$a->id), AuthorizationException::class);
        $this->invalid(fn () => $review->preview($cycle,$guest->id,$a->id), AuthorizationException::class);
        $page = Livewire::actingAs($finance)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetImportReview',$a->id)->assertHasNoErrors()
            ->assertSee('Review anggaran impor — Unit A')
            ->assertSee('Setujui 2 rincian');
        $first = $page->get('reviewImportFingerprint');
        $this->assertCount(2,$review->preview($cycle,$finance->id,$a->id)['lines']);
        $this->assertSame(['COST'=>'10.00','REV'=>'20.00'],$review->preview($cycle,$finance->id,$a->id)['totals']);
        $line->update(['amount'=>'11.00']);
        $page->call('approveBudgetImport')->assertHasErrors('importReview');
        $this->assertSame(0,BudgetLine::where('status','approved')->count());
        $page->call('focusBudgetImportReview',$a->id)->assertHasNoErrors();
        $this->assertNotSame($first,$page->get('reviewImportFingerprint'));
        $page->call('approveBudgetImport')->assertHasNoErrors()->assertSet('reviewImportUnitId',null);
        $this->assertSame(2,BudgetLine::where('status','approved')->where('approved_by',$finance->id)->count());
        $this->assertSame('draft',$own->fresh()->status);
        $this->assertSame('draft',$manual->fresh()->status);
        $this->assertSame('draft',$other->fresh()->status);
        $this->assertSame(2,DB::table('rka_audit_events')->where('action','budget.approved')->count());
        $this->assertNotContains('budget-import:'.$a->id,array_column($tasks->forCycle($org->id,$cycle->id,$finance->id),'key'));
    }

    public function test_import_review_approves_at_most_500_visible_rows_and_preserves_the_rest(): void
    {
        extract($this->fixture());
        $review = app(\App\Services\RkaPlatform\BudgetImportReview::class);
        for ($i=1; $i<=501; $i++) {
            BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$a->id,
                'name'=>'Rincian '.$i,'category'=>'COST','amount'=>'1.01','created_by'=>$manager->id,
                'metadata'=>['budget_import_key'=>hash('sha256',(string)$i)]]);
        }
        $preview = $review->preview($cycle,$finance->id,$a->id);
        $this->assertTrue($preview['more']);
        $this->assertCount(500,$preview['lines']);
        $this->assertSame(['COST'=>'505.00'],$preview['totals']);
        $this->assertSame(500,$review->approve($cycle,$finance->id,$a->id,$preview['fingerprint']));
        $this->assertSame(500,BudgetLine::where('status','approved')->count());
        $this->assertSame('Rincian 501',BudgetLine::where('status','draft')->sole()->name);
        $this->invalid(fn () => $review->approve($cycle,$finance->id,$a->id,$preview['fingerprint']));
        $next = $review->preview($cycle,$finance->id,$a->id);
        $this->assertFalse($next['more']);
        $cycle->update(['status'=>'closed']);
        $this->invalid(fn () => $review->approve($cycle,$finance->id,$a->id,$next['fingerprint']));
        $this->assertSame(500,BudgetLine::where('status','approved')->count());
        $this->assertSame(500,DB::table('rka_audit_events')->where('action','budget.approved')->count());
    }


    public function test_optional_activity_import_is_independent_of_cash_schedule_and_keeps_duplicate_protection(): void
    {
        extract($this->fixture());
        $svc=app(BudgetSpreadsheetImporter::class);
        $row=fn ($name,$amount,$months,$activity)=>[
            'COST',$name,'0042','','','','','',$amount,...array_pad($months,12,''),$activity,
        ];
        $rows=[
            $row('Market Day','100',['100'],'2037-03,2037-07'),
            $row('Rapat','50',['0','50'],'ANGGARAN'),
            $row('Program sukarela','0',[],'2037-05'),
        ];
        $file=$this->file($rows,true);
        $preview=$svc->preview($cycle,$manager->id,null,$file);
        $this->assertSame(['2037-03','2037-07'],$preview['sample'][0]['activity_months']);
        $this->assertSame(['2037-02'],$preview['sample'][1]['activity_months']);
        $this->assertSame(['2037-05'],$preview['sample'][2]['activity_months']);
        foreach (['2038-01','2037-03,2037-03','2037-13','ANGGARAN'] as $bad) {
            $this->invalid(fn()=>$svc->preview($cycle,$manager->id,null,$this->file([$row('Salah','10',[],$bad)],true)));
        }
        $changed=$rows;
        $changed[0][21]='2037-04';
        $this->invalid(fn()=>$svc->commit($cycle,$manager->id,null,$this->file($changed,true),$preview['fingerprint']));
        $this->assertSame(0,BudgetLine::count());
        $this->assertSame(3,$svc->commit($cycle,$manager->id,null,$file,$preview['fingerprint']));
        $market=BudgetLine::where('name','Market Day')->sole();
        $this->assertSame('100.00',$market->period_amounts['2037-01']);
        $this->assertSame('0.00',$market->period_amounts['2037-03']);
        $this->assertSame(['2037-03','2037-07'],$market->metadata['activity_months']);
        $this->assertSame('0.00',BudgetLine::where('name','Program sukarela')->sole()->amount);
        // Timeline is not a reason to add the same financial leaf again.
        $this->invalid(fn()=>$svc->preview($cycle,$manager->id,null,$this->file($changed,true)));
        $review=app(\App\Services\RkaPlatform\BudgetImportReview::class);
        $pending=$review->preview($cycle,$finance->id,$a->id);
        Livewire::actingAs($finance)->test(RkaPlatformWorkspace::class)->call('focusBudgetImportReview',$a->id)
            ->assertSee('Pelaksanaan: 2037-03, 2037-07');
        $this->assertSame(3,$review->approve($cycle,$finance->id,$a->id,$pending['fingerprint']));
        $this->assertSame(['2037-03','2037-07'],$market->fresh()->metadata['activity_months']);
        $this->assertSame(3,BudgetLine::where('status','approved')->count());
    }

}
