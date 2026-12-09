<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaPlatformWorkspace;
use App\Models\User;
use App\Models\RkaPlatform\{Book, BookSection, BookTemplate, BudgetLine, Cycle, Membership, Organization, SharedPool, Unit};
use App\Services\RkaPlatform\{BookAutoContentService, BookExportService, BookPublishingService, FinancialApprovalService, PlanningBookReport};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Tests\TestCase;

class RkaPlatformPlanningBookTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $included = false, bool $investment = false): array
    {
        $org = Organization::create(['name'=>'Planning fixture','slug'=>'planning-fixture']);
        $users = [];
        foreach (['owner','editor','reviewer','publisher','finance','unit_manager'] as $role) {
            $users[$role] = User::factory()->create();
            Membership::create(['organization_id'=>$org->id,'user_id'=>$users[$role]->id,'roles'=>[$role],'active'=>true]);
        }
        $unit = Unit::create(['organization_id'=>$org->id,'code'=>'A','name'=>'Unit A']);
        $cycle = Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2037','year'=>2037,
            'starts_on'=>'2037-01-01','ends_on'=>'2037-12-31',
            'settings'=>['budget_profile'=>['income_categories'=>['REV','GRANT'],'expense_categories'=>['COST',...($investment ? ['CAPEX'] : [])],
                'excluded_income_categories'=>['GRANT'],'sharing_already_in_expense'=>$included,
                ...($investment ? ['investment_categories'=>['CAPEX']] : [])]]]);
        $lines = [];
        foreach ([['REV','Pendapatan','1000.00',null],['GRANT','Hibah','100.00',null],
            ['COST','Market Day','250.50',['2037-01'=>'250.50']]] as [$category,$name,$amount,$plan]) {
            $line = BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
                'category'=>$category,'name'=>$name,'amount'=>$amount,'period_amounts'=>$plan,
                'created_by'=>$users['owner']->id]);
            $lines[] = app(FinancialApprovalService::class)->approveBudget($line,$users['finance']->id);
        }
        $pool = SharedPool::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'code'=>'POOL','name'=>'Biaya bersama',
            'amount'=>'50.25','method'=>'equal','drivers'=>[$unit->id=>1],'allocations'=>[$unit->id=>'50.25'],
            'created_by'=>$users['owner']->id]);
        $pool = app(FinancialApprovalService::class)->approvePool($pool,$users['finance']->id);
        $template = BookTemplate::create(['organization_id'=>$org->id,'name'=>'Template standar','sections'=>[
            ['code'=>'intro','title'=>'Pengantar','block_type'=>'narrative','required'=>true],
            ['code'=>'unit','title'=>'Anggaran dan Realisasi','block_type'=>'unit_budget','required'=>true],
            ['code'=>'verify','title'=>'Closing','block_type'=>'reconciliation','required'=>true],
        ]]);
        return compact('org','cycle','unit','lines','pool','template','users');
    }

    private function createBook(array $f, string $title): Book
    {
        $page = Livewire::actingAs($f['users']['owner'])->test(RkaPlatformWorkspace::class)
            ->set('newTemplateId',$f['template']->id)->set('bookTitle',$title)
            ->assertSet('bookKind','planning')->call('createBook')->assertHasNoErrors()
            ->assertSee('Pratinjau RKA perencanaan')->assertSee('Rekap Anggaran Organisasi')
            ->assertSee('Ringkasan Anggaran per Unit')->assertSee('Validasi Anggaran Perencanaan');
        return Book::findOrFail($page->get('bookId'));
    }

    private function invalid(callable $callback, string $class = ValidationException::class): void
    {
        try { $callback(); $this->fail('Unexpected success.'); }
        catch (\Throwable $e) { $this->assertInstanceOf($class,$e); }
    }

    private function reviewAll(Book $book, Cycle $cycle, int $reviewer): string
    {
        $hash = app(PlanningBookReport::class)->capture($cycle->fresh())['planning_source_hash'];
        foreach ($book->sections()->get() as $section) {
            app(BookPublishingService::class)->approveSection($section,$reviewer,BookPublishingService::reviewFingerprint($section,$hash));
        }
        return BookPublishingService::publicationFingerprint($book->fresh(),$book->sections()->get(),$hash);
    }

    private function bytes(Book $book, string $format): string
    {
        $stream = app(BookExportService::class)->export($book,$format);
        ob_start();
        try { $stream->sendContent(); return (string)ob_get_contents(); }
        finally { ob_end_clean(); }
    }

    public function test_planning_publication_without_journals_uses_approved_budget_and_preserves_previous_versions(): void
    {
        $f = $this->fixture();
        extract($f);
        $svc = app(BookPublishingService::class);
        $book = $this->createBook($f,'Buku RKA 2037');
        $this->assertSame('planning',$book->kind);
        $this->assertSame(5,$book->sections()->count());
        $intro = $book->sections()->where('code','intro')->sole();
        $svc->saveSection($intro,$users['editor']->id,'Narasi program kerja.');
        $expected = $this->reviewAll($book,$cycle,$users['reviewer']->id);
        config()->set('rka_platform.enable_official_publication',false);
        $this->invalid(fn () => $svc->publish($book,$users['publisher']->id,$expected));
        config()->set('rka_platform.enable_official_publication',true);
        $this->invalid(fn () => $svc->publish($book,$users['editor']->id,$expected),AuthorizationException::class);
        $this->invalid(fn () => $svc->publish($book,$users['publisher']->id));
        $page = Livewire::actingAs($users['publisher'])->test(RkaPlatformWorkspace::class)
            ->call('selectBook',$book->id)->assertSee('Terbitkan RKA Perencanaan')
            ->call('publishBook',$expected)->assertHasNoErrors()->assertSee('Unduh PDF');
        $book->refresh();
        $s = $book->snapshot;
        $this->assertSame('published',$book->status);
        $this->assertSame('draft',$cycle->fresh()->status);
        $this->assertSame(0,DB::table('rka_journal_lines')->count());
        $this->assertSame(0,DB::table('rka_cycle_closings')->count());
        $this->assertSame(14,$s['reporting_schema_version']);
        $this->assertSame(1,$s['planning_version']);
        $this->assertNull($s['supersedes_book_id']);
        $this->assertArrayNotHasKey('closing',$s);
        $this->assertSame('1100.00',$s['financial_report']['consolidated']['income']);
        $this->assertSame('300.75',$s['financial_report']['consolidated']['expense']);
        $this->assertSame('799.25',$s['financial_report']['consolidated']['surplus']);
        $this->assertSame('699.25',$s['financial_report']['consolidated']['surplus_without_excluded_income']);
        $this->assertSame(2,$s['financial_report']['missing_schedule_count']);
        $this->assertArrayNotHasKey('actual_surplus',$s['financial_report']['unit_managerial'][0]);
        $this->assertCount(3,$s['budgets']);
        $this->assertSame('250.50',$s['budgets'][2]['amount']);
        $this->assertSame('250.50',$s['budgets'][2]['period_amounts']['2037-01']);
        $catalog = $s['financial_report']['catalog'];
        $this->assertCount(7,$catalog);
        $this->assertSame(['Total','1100.00','100.00'],end($catalog['income_categories']['rows']));
        $this->assertSame(['A · Unit A','27.34','72.66'],$catalog['ratios']['rows'][0]);
        $this->assertSame(['A · Unit A','50.25','100.00','4.57'],$catalog['sharing_units']['rows'][0]);
        $this->assertSame(['A · Unit A','799.25','100.00','699.25'],$catalog['surplus_units']['rows'][0]);
        $pdf = $this->bytes($book,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (getenv('RKA_EXPORT_QA') === '1') {
            $directory = base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/planning-catalog.pdf',$pdf);
        }
        $path = tempnam(sys_get_temp_dir(),'plan-book-');
        try {
            file_put_contents($path,$this->bytes($book,'docx'));
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml = $zip->getFromName('word/document.xml');
            $this->assertStringContainsString('RKA Perencanaan',$xml);
            $this->assertStringContainsString('799,25',$xml);
            $this->assertStringNotContainsString('Surplus Aktual',$xml);
            $this->assertStringNotContainsString('Closing v',$xml);
            foreach ($catalog as $table) $this->assertStringContainsString($table['title'],$xml);
            $this->assertStringContainsString('72,66',$xml);
            $this->assertTrue((new \DOMDocument())->loadXML($xml));
            $zip->close();
            file_put_contents($path,$this->bytes($book,'xlsx'));
            $xlsx = (new Xlsx())->load($path);
            $this->assertNotNull($xlsx->getSheetByName('Identitas RKA'));
            $this->assertNull($xlsx->getSheetByName('Anggaran dan Realisasi'));
            $this->assertNull($xlsx->getSheetByName('Rekonsiliasi'));
            $this->assertNotNull($xlsx->getSheetByName('Rincian Anggaran'));
            $this->assertEquals(799.25,$xlsx->getSheetByName('Anggaran per Unit')->getCell('E2')->getValue());
            foreach ($catalog as $table) {
                $sheet = $xlsx->getSheetByName($table['sheet']);
                $this->assertNotNull($sheet);
                foreach ($table['rows'] as $i=>$row) {
                    foreach ($row as $j=>$value) {
                        $cell = $sheet->getCell([($j+1),($i+2)])->getValue();
                        if (in_array($j,$table['money_columns'],true) || isset($table['decimal_columns'][$j])) {
                            if ($value === '') $this->assertSame('',(string)$cell);
                            else $this->assertSame($value,bcadd((string)$cell,'0',2));
                        } else $this->assertSame((string)$value,(string)$cell);
                    }
                }
            }
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }
        $this->invalid(fn () => $svc->saveSection($intro,$users['editor']->id,'Overwrite'));
        $this->invalid(fn () => $svc->publish($book,$users['publisher']->id,$expected));
        $new = BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'category'=>'COST','name'=>'Tambahan','amount'=>'10.00','created_by'=>$users['owner']->id]);
        app(FinancialApprovalService::class)->approveBudget($new,$users['finance']->id);
        $v2 = $this->createBook($f,'RKAP 2037');
        $svc->saveSection($v2->sections()->where('code','intro')->sole(),$users['editor']->id,'Narasi revisi.');
        $expected2 = $this->reviewAll($v2,$cycle,$users['reviewer']->id);
        $svc->publish($v2,$users['publisher']->id,$expected2);
        $this->assertSame(2,$v2->fresh()->snapshot['planning_version']);
        $this->assertSame($book->id,$v2->fresh()->snapshot['supersedes_book_id']);
        $this->assertSame('789.25',$v2->fresh()->snapshot['financial_report']['consolidated']['surplus']);
        $this->assertEquals($s,$book->fresh()->snapshot);
    }

    public function test_planning_rejects_pending_or_unclassified_data_and_stale_review(): void
    {
        $f = $this->fixture(true);
        extract($f);
        $svc = app(BookPublishingService::class);
        $report = app(PlanningBookReport::class);
        $book = $this->createBook($f,'RKA rencana');
        $intro = $book->sections()->where('code','intro')->sole();
        $svc->saveSection($intro,$users['editor']->id,'Narasi awal.');
        $plan = $report->capture($cycle);
        $this->assertSame('849.50',$plan['financial_report']['consolidated']['surplus']);
        $this->assertSame(['A · Unit A','22.77','77.23'],$plan['financial_report']['catalog']['ratios']['rows'][0]);
        $token = BookPublishingService::reviewFingerprint($intro->fresh(),$plan['planning_source_hash']);
        $svc->saveSection($intro,$users['editor']->id,'Narasi berubah.');
        $this->invalid(fn () => $svc->approveSection($intro,$users['reviewer']->id,$token));
        $expected = $this->reviewAll($book,$cycle,$users['reviewer']->id);
        $draft = BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'category'=>'COST','name'=>'Draf tambahan','amount'=>'1.00','created_by'=>$users['owner']->id]);
        config()->set('rka_platform.enable_official_publication',true);
        $this->invalid(fn () => $svc->publish($book,$users['publisher']->id,$expected));
        app(FinancialApprovalService::class)->approveBudget($draft,$users['finance']->id);
        $this->invalid(fn () => $svc->publish($book,$users['publisher']->id,$expected));
        $this->assertSame('draft',$book->fresh()->status);
        $draft->update(['category'=>'UNKNOWN']);
        $this->invalid(fn () => $report->capture($cycle));
        $draft->update(['category'=>'COST','period_amounts'=>['2037-01'=>'0.50']]);
        $this->invalid(fn () => $report->capture($cycle));
        $draft->update(['period_amounts'=>null]);
        $pool->update(['allocations'=>[$unit->id=>'1.00']]);
        $this->invalid(fn () => $report->capture($cycle));
        $pool->update(['allocations'=>[$unit->id=>'50.25']]);
        $page = Livewire::actingAs($users['reviewer'])->test(RkaPlatformWorkspace::class)
            ->call('selectBook',$book->id)->assertSee('Tinjau ulang');
        $hash = $report->capture($cycle)['planning_source_hash'];
        foreach ($book->sections()->get() as $section) {
            $page->call('approveSection',$section->id,BookPublishingService::reviewFingerprint($section,$hash))->assertHasNoErrors();
        }
        $newExpected = BookPublishingService::publicationFingerprint($book->fresh(),$book->sections()->get(),$hash);
        $this->assertNotSame($expected,$newExpected);
        $svc->publish($book,$users['publisher']->id,$newExpected);
        $this->assertSame('848.50',$book->fresh()->snapshot['financial_report']['consolidated']['surplus']);
    }

    public function test_draft_downloads_have_explicit_statuses_and_do_not_publish_or_change_data(): void
    {
        $f = $this->fixture();
        extract($f);
        $book = $this->createBook($f,'Draf RKA 2037');
        $draft = BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'category'=>'COST','name'=>'Kegiatan belum review','amount'=>'19.75','created_by'=>$users['owner']->id,
            'period_amounts'=>['2037-07'=>'19.75']]);
        $pool2 = SharedPool::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'code'=>'DRAF','name'=>'Pool draf',
            'amount'=>'5.00','method'=>'equal','drivers'=>[$unit->id=>1],'allocations'=>[$unit->id=>'5.00'],
            'created_by'=>$users['owner']->id]);
        config()->set('rka_platform.enable_official_publication',false);
        $draftService = app(\App\Services\RkaPlatform\PlanningBookDraft::class);
        $before = $book->fresh()->getAttributes();
        $beforeBudget = DB::table('rka_budget_lines')->orderBy('id')->get()->toJson();
        $beforePool = DB::table('rka_shared_pools')->orderBy('id')->get()->toJson();
        $beforeAudit = DB::table('rka_audit_events')->count();
        $s = $draftService->capture($book,$users['owner']->id);
        $this->assertTrue($s['is_draft']);
        $this->assertSame('774.50',$s['financial_report']['consolidated']['surplus']);
        $this->assertSame(['Total','270.25','100.00'],end($s['financial_report']['catalog']['expense_categories']['rows']));
        $this->assertSame(['Total','55.25','100.00','5.02'],end($s['financial_report']['catalog']['sharing_units']['rows']));
        $this->assertCount(4,$s['budgets']);
        $this->assertSame('Belum disetujui',$s['budgets'][3]['approval_status']);
        $this->assertSame('Belum disetujui',$s['shared_pools'][1]['approval_status']);
        $this->assertStringContainsString('1 rincian belum disetujui',$s['draft_notice']);
        $this->assertStringContainsString('1 pool belum disetujui',$s['draft_notice']);
        $this->invalid(fn () => app(PlanningBookReport::class)->capture($cycle));
        $this->actingAs($users['owner']);
        $url = fn ($format) => route('rka-platform.books.download', ['book'=>$book,'format'=>$format,'preview'=>1]);
        $this->get(route('rka-platform.books.download', [$book,'pdf']))->assertNotFound();
        $this->actingAs($users['unit_manager'])->get($url('xlsx'))->assertForbidden();
        $this->actingAs($users['reviewer'])->get($url('xlsx'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get($url('xlsx'))->assertForbidden();
        $this->actingAs($users['editor']);
        foreach (['pdf','docx','xlsx'] as $format) {
            $response = $this->get($url($format))->assertOk();
            $this->assertStringContainsString('DRAF-rka-', $response->headers->get('Content-Disposition'));
            $bytes = $response->streamedContent();
            $this->assertGreaterThan(1000,strlen($bytes));
            if ($format === 'pdf') {
                $this->assertStringStartsWith('%PDF-',$bytes);
                $parser = new \setasign\Fpdi\Fpdi('P','pt');
                $count = $parser->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($bytes));
                $sizes = [];
                for ($i=1;$i<=$count;$i++) $sizes[] = $parser->getTemplateSize($parser->importPage($i));
                $this->assertSame('P',$sizes[0]['orientation']);
                $this->assertSame('L',$sizes[$count-1]['orientation']);
                continue;
            }
            $path = tempnam(sys_get_temp_dir(),'draft-book-');
            file_put_contents($path,$bytes);
            try {
                if ($format === 'docx') {
                    $zip = new \ZipArchive();
                    $this->assertTrue($zip->open($path)===true);
                    $xml = $zip->getFromName('word/document.xml');
                    foreach (['DRAF - BELUM DISAHKAN','Kegiatan belum review','19,75','2037-07','Belum disetujui','w:orient="landscape"'] as $needle) {
                        $this->assertStringContainsString($needle,$xml);
                    }
                    $this->assertStringContainsString('DRAF - BELUM DISAHKAN',$zip->getFromName('word/footer1.xml'));
                    $this->assertTrue((new \DOMDocument())->loadXML($xml));
                    $zip->close();
                } else {
                    $xlsx = (new Xlsx())->load($path);
                    $this->assertSame('DRAF - BELUM DISAHKAN',$xlsx->getSheetByName('Identitas RKA')->getCell('B2')->getValue());
                    $this->assertSame('Belum disetujui',$xlsx->getSheetByName('RKA')->getCell('F5')->getValue());
                    $this->assertSame('Belum disetujui',$xlsx->getSheetByName('Sharing Budget')->getCell('F3')->getValue());
                    $this->assertStringContainsString('DRAF - BELUM DISAHKAN',$xlsx->getSheetByName('Rincian Anggaran')->getHeaderFooter()->getOddHeader());
                    $xlsx->disconnectWorksheets();
                }
            } finally { unlink($path); }
        }
        $this->assertSame($before,$book->fresh()->getAttributes());
        $this->assertSame($beforeBudget,DB::table('rka_budget_lines')->orderBy('id')->get()->toJson());
        $this->assertSame($beforePool,DB::table('rka_shared_pools')->orderBy('id')->get()->toJson());
        $this->assertSame($beforeAudit,DB::table('rka_audit_events')->count());
        $this->assertSame('draft',$book->fresh()->status);
        $this->assertNull($book->fresh()->snapshot);
        $this->assertSame('draft',$cycle->fresh()->status);
    }


    public function test_catalog_preserves_unit_and_group_identity_and_does_not_infer_missing_or_zero_denominator(): void
    {
        $f=$this->fixture();
        extract($f);
        $b=Unit::create(['organization_id'=>$org->id,'code'=>'B','name'=>'Unit A']);
        Unit::create(['organization_id'=>$org->id,'code'=>'EMPTY','name'=>'Belum menyusun']);
        Unit::create(['organization_id'=>$org->id,'code'=>'INACTIVE','name'=>'Nonaktif','active'=>false]);
        $lines[0]->update(['metadata'=>['budget_detail'=>['group'=>'Penerimaan rutin']]]);
        $approval=app(FinancialApprovalService::class);
        foreach ([
            [$unit->id,'REV','Pendaftaran','20.00','Penerimaan non rutin'],
            [$b->id,'COST','Biaya unit tanpa pendapatan','30.00','Operasional'],
            [null,'COST','Beban terpusat','10.00','Administrasi'],
        ] as [$unitId,$category,$name,$amount,$group]) {
            $line=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unitId,
                'category'=>$category,'name'=>$name,'amount'=>$amount,'created_by'=>$users['owner']->id,
                'metadata'=>['budget_detail'=>['group'=>$group]]]);
            $approval->approveBudget($line,$users['finance']->id);
        }
        $source=app(PlanningBookReport::class)->capture($cycle);
        $catalog=$source['financial_report']['catalog'];
        $this->assertSame([
            ['A · Unit A','GRANT','Tanpa kelompok','100.00'],
            ['A · Unit A','REV','Penerimaan non rutin','20.00'],
            ['A · Unit A','REV','Penerimaan rutin','1000.00'],
            ['Total','','','1120.00'],
        ],$catalog['income_units']['rows']);
        $this->assertSame([
            ['A · Unit A','COST','250.50'],
            ['B · Unit A','COST','30.00'],
            ['Tanpa unit','COST','10.00'],
            ['Total','','290.50'],
        ],$catalog['expense_units']['rows']);
        $this->assertSame(['B · Unit A','',''],$catalog['ratios']['rows'][1]);
        $this->assertSame(['Tanpa unit','',''],$catalog['ratios']['rows'][2]);
        $this->assertSame(['Total','30.42','69.58'],end($catalog['ratios']['rows']));
        $this->assertSame(['B · Unit A','-30.00','0.00','-30.00'],$catalog['surplus_units']['rows'][1]);
        $this->assertCount(4,$catalog['ratios']['rows']);
        $this->assertSame('779.25',$source['financial_report']['consolidated']['surplus']);
        $invalid=$source;
        $invalid['financial_report']['unit_managerial'][0]['plan_income']='0.00';
        $this->invalid(fn () => app(\App\Services\RkaPlatform\PlanningFinancialCatalog::class)->build($invalid));
        $blocks=app(BookAutoContentService::class);
        $this->assertCount(5,$blocks->printTables('unit_budget',$source));
        $historical=$source;
        $historical['reporting_schema_version']=5;
        unset($historical['financial_report']['catalog']);
        $this->assertCount(2,$blocks->printTables('unit_budget',$historical));
        $this->assertSame([],$blocks->catalogTables('consolidated',$historical));
    }


    #[\PHPUnit\Framework\Attributes\DataProvider('investmentSharingPolicies')]
    public function test_investment_is_separate_from_expense_and_surplus_in_all_planning_outputs(bool $included, string $cost, string $surplus, string $spending, string $balance, string $ratio): void
    {
        $f=$this->fixture($included,true);
        extract($f);
        $line=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'category'=>'CAPEX','name'=>'Aset investasi baru','amount'=>'900.00','created_by'=>$users['owner']->id,
            'period_amounts'=>['2037-05'=>'900.00']]);
        app(FinancialApprovalService::class)->approveBudget($line,$users['finance']->id);
        $plan=app(PlanningBookReport::class)->capture($cycle);
        $total=$plan['financial_report']['consolidated'];
        $this->assertSame('250.50',$total['direct_expense']);
        $this->assertSame($cost,$total['expense']);
        $this->assertSame($surplus,$total['surplus']);
        $this->assertSame('900.00',$total['investment']);
        $this->assertSame($spending,$total['total_spending']);
        $this->assertSame($balance,$total['balance_after_investment']);
        $this->assertSame(bcsub($surplus,'100.00',2),$total['surplus_without_excluded_income']);
        $catalog=$plan['financial_report']['catalog'];
        $this->assertCount(10,$catalog);
        $this->assertSame(['Total','250.50','100.00'],end($catalog['expense_categories']['rows']));
        $this->assertSame(['Total','900.00','100.00'],end($catalog['investment_categories']['rows']));
        $this->assertSame(['A · Unit A','CAPEX','900.00'],$catalog['investment_units']['rows'][0]);
        $this->assertSame(['Total',$surplus,'900.00',$balance],end($catalog['investment_balance']['rows']));
        $this->assertSame($ratio,$catalog['ratios']['rows'][0][1]);
        $this->assertSame('900.00',$plan['financial_report']['unit_managerial'][0]['plan_investment']);
        $summary=app(\App\Services\RkaPlatform\BudgetSummaryService::class)->preview($cycle,$plan['financial_report']['profile']);
        $this->assertSame('250.50',$summary['cost']);
        $this->assertSame('900.00',$summary['investment']);
        $this->assertSame('-50.50',$summary['balance_after_investment']);
        $book=$this->createBook($f,'RKA dengan investasi');
        $svc=app(BookPublishingService::class);
        $svc->saveSection($book->sections()->where('code','intro')->sole(),$users['editor']->id,'Rencana investasi.');
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        config()->set('rka_platform.enable_official_publication',true);
        $svc->publish($book,$users['publisher']->id,$expected);
        $book->refresh();
        $this->assertEquals($catalog,$book->snapshot['financial_report']['catalog']);
        $pdf=$this->bytes($book,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (!$included && getenv('RKA_EXPORT_QA')==='1') {
            $directory=base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/investment-planning.pdf',$pdf);
        }
        $path=tempnam(sys_get_temp_dir(),'investment-book-');
        try {
            file_put_contents($path,$this->bytes($book,'docx'));
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml=$zip->getFromName('word/document.xml');
            foreach (['Anggaran investasi per komponen','Anggaran investasi per unit dan komponen','Selisih anggaran setelah investasi','Aset investasi baru','900,00','bukan saldo kas',\App\Support\RkaDecimal::display($balance)] as $needle) $this->assertStringContainsString($needle,$xml);
            $this->assertTrue((new \DOMDocument())->loadXML($xml));
            $zip->close();
            file_put_contents($path,$this->bytes($book,'xlsx'));
            $xlsx=(new Xlsx())->load($path);
            $this->assertSame(900.0,(float)$xlsx->getSheetByName('Investasi per Unit')->getCell('C2')->getValue());
            $this->assertSame((float)$balance,(float)$xlsx->getSheetByName('Setelah Investasi')->getCell('D2')->getValue());
            $this->assertSame((float)$ratio,(float)$xlsx->getSheetByName('Rasio Rencana')->getCell('B2')->getValue());
            $this->assertSame('Beban Tanpa Investasi',$xlsx->getSheetByName('Anggaran per Unit')->getCell('C1')->getValue());
            $this->assertSame('Aset investasi baru',$xlsx->getSheetByName('RKA')->getCell('D5')->getValue());
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }
        // The new projection must never change the annual amount, schedule, or published snapshot.
        $this->assertSame('900.00',$line->fresh()->amount);
        $this->assertSame('900.00',$line->fresh()->period_amounts['2037-05']);
        $this->assertSame($balance,$book->fresh()->snapshot['financial_report']['consolidated']['balance_after_investment']);
    }

    public static function investmentSharingPolicies(): array
    {
        return [
            'sharing separate'=>[false,'300.75','799.25','1200.75','-100.75','27.34'],
            'sharing included'=>[true,'250.50','849.50','1150.50','-50.50','22.77'],
        ];
    }


    public function test_historical_comparison_uses_published_versions_and_freezes_sources_across_all_outputs(): void
    {
        $f=$this->fixture(false,true);
        extract($f);
        config()->set('rka_platform.enable_official_publication',true);
        $svc=app(BookPublishingService::class);
        $publish = function (array $fixture,string $title) use ($svc) {
            $book=$this->createBook($fixture,$title);
            $svc->saveSection($book->sections()->where('code','intro')->sole(),$fixture['users']['editor']->id,'Narasi anggaran.');
            $expected=$this->reviewAll($book,$fixture['cycle'],$fixture['users']['reviewer']->id);
            return $svc->publish($book,$fixture['users']['publisher']->id,$expected)->fresh();
        };
        $retired=Unit::create(['organization_id'=>$org->id,'code'=>'OLD','name'=>'Unit historis']);
        $zero=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$retired->id,
            'category'=>'COST','name'=>'Nol eksplisit','amount'=>'0.00','created_by'=>$users['owner']->id]);
        app(FinancialApprovalService::class)->approveBudget($zero,$users['finance']->id);
        $v1=$publish($f,'RKA 2037');
        $this->assertSame($v1->snapshot['sha256'],BookPublishingService::snapshotHash($v1->snapshot));
        // Object key order differs between storage engines; list ordering remains meaningful.
        $reverse = function ($value) use (&$reverse) {
            if (!is_array($value)) return $value;
            if (!array_is_list($value)) $value=array_reverse($value,true);
            return array_map($reverse,$value);
        };
        $this->assertSame($v1->snapshot['sha256'],BookPublishingService::snapshotHash($reverse($v1->snapshot)));
        $this->assertSame([],$v1->snapshot['financial_report']['historical']);
        $extra=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'category'=>'COST','name'=>'Revisi anggaran','amount'=>'10.00','created_by'=>$users['owner']->id]);
        app(FinancialApprovalService::class)->approveBudget($extra,$users['finance']->id);
        $v2=$publish($f,'Dokumen revisi 2037');
        $versions=$v2->snapshot['financial_report']['historical'];
        $this->assertSame(['Beban setelah sharing menurut profil','300.75','','310.75','3.33'],
            $versions['history_revision']['rows'][3]);
        $this->assertSame($v1->snapshot['sha256'],$v2->snapshot['financial_report']['historical_fingerprints'][0]['sha256']);

        // Same ID after renaming; a new unit may reuse a former name/code without inheriting its history.
        $unit->update(['code'=>'A-NEW','name'=>'Unit A baru']);
        $retired->update(['active'=>false]);
        $newUnit=Unit::create(['organization_id'=>$org->id,'code'=>'A','name'=>'Unit A']);
        $next=Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2038','year'=>2038,
            'starts_on'=>'2038-01-01','ends_on'=>'2038-12-31','settings'=>$cycle->fresh()->settings]);
        $otherOrg=Organization::create(['name'=>'Foreign','slug'=>'foreign-history']);
        Cycle::create(['organization_id'=>$otherOrg->id,'name'=>'Other','year'=>2037,'starts_on'=>'2037-01-01','ends_on'=>'2037-12-31']);
        foreach ([['REV','1320.00'],['COST','400.00'],['CAPEX','500.00']] as [$category,$amount]) {
            $line=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$next->id,'unit_id'=>$unit->id,
                'category'=>$category,'name'=>'Rencana '.$category,'amount'=>$amount,'created_by'=>$users['owner']->id]);
            app(FinancialApprovalService::class)->approveBudget($line,$users['finance']->id);
        }
        $zeroNew=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$next->id,'unit_id'=>$newUnit->id,
            'category'=>'COST','name'=>'Unit baru nol eksplisit','amount'=>'0.00','created_by'=>$users['owner']->id]);
        app(FinancialApprovalService::class)->approveBudget($zeroNew,$users['finance']->id);
        $source=app(PlanningBookReport::class)->capture($next);
        $history=$source['financial_report']['historical'];
        $unitLabel='A-NEW · Unit A baru (#'.$unit->id.')';
        $newLabel='A · Unit A (#'.$newUnit->id.')';
        $oldLabel='OLD · Unit historis (#'.$retired->id.')';
        $detail=collect($history['history_year_units']['rows']);
        $this->assertSame([$unitLabel,'Pendapatan','1100.00','1100.00','1320.00','20.00'],
            $detail->first(fn($r)=>$r[0]===$unitLabel && $r[1]==='Pendapatan'));
        $this->assertSame([$newLabel,'Beban langsung','','','0.00',''],
            $detail->first(fn($r)=>$r[0]===$newLabel && $r[1]==='Beban langsung'));
        $this->assertSame([$oldLabel,'Beban langsung','0.00','0.00','',''],
            $detail->first(fn($r)=>$r[0]===$oldLabel && $r[1]==='Beban langsung'));
        $components=collect($history['history_year_categories']['rows']);
        $this->assertSame([$unitLabel,'Beban · COST','250.50','260.50','400.00','53.55'],
            $components->first(fn($r)=>$r[0]===$unitLabel && $r[1]==='Beban · COST'));
        $this->assertSame(['Subtotal organisasi','Investasi · CAPEX','','','500.00',''],
            $components->first(fn($r)=>$r[0]==='Subtotal organisasi' && $r[1]==='Investasi · CAPEX'));
        $this->assertSame([$newLabel,'Beban · COST','','','0.00',''],
            $components->first(fn($r)=>$r[0]===$newLabel && $r[1]==='Beban · COST'));
        $this->assertSame([$oldLabel,'Beban · COST','0.00','0.00','',''],
            $components->first(fn($r)=>$r[0]===$oldLabel && $r[1]==='Beban · COST'));
        $this->assertCount(4,$history['history_year_categories']['subtotal_rows']);
        $projector=app(\App\Services\RkaPlatform\HistoricalBudgetDetail::class);
        $this->assertNotNull($projector->project($source));
        // Retain organization totals but move a leaf to another same-named unit: the unit checks must fail.
        $misallocated=$source;
        $misallocated['budgets'][0]['unit_id']=$newUnit->id;
        $this->assertNull($projector->project($misallocated));
        $missing=$source;
        unset($missing['budgets']);
        $this->assertNull($projector->project($missing));
        $legacy=$source;
        foreach ($legacy['financial_report']['unit_managerial'] as &$legacyRow) unset($legacyRow['unit_id']);
        unset($legacyRow);
        $this->assertNotNull($projector->project($legacy));
        $this->assertArrayHasKey('history_revision_units',$versions);
        $this->assertArrayHasKey('history_revision_categories',$versions);
        $this->assertSame(['Pendapatan','1100.00','1100.00','1320.00','20.00'],$history['history_year']['rows'][0]);
        $this->assertSame(['Investasi','0.00','0.00','500.00',''],$history['history_year']['rows'][7]);
        $this->assertSame(['Alokasi Sharing Budget','50.25','50.25','0.00','-100.00'],$history['history_year']['rows'][2]);
        $this->assertArrayNotHasKey('history_actual',$history);
        $this->assertSame('Siklus belum closing atau telah dibuka kembali',end($history['history_sources']['rows'])[3]);
        $this->assertCount(2,$source['financial_report']['historical_fingerprints']);
        // Importing an older cycle later must not change the default workspace selection.
        Cycle::create(['organization_id'=>$org->id,'name'=>'Older imported period','year'=>2035,
            'starts_on'=>'2035-01-01','ends_on'=>'2035-12-31']);
        Livewire::actingAs($users['owner'])->test(RkaPlatformWorkspace::class)->assertSet('cycleId',$next->id);
        $nextFixture=array_replace($f,['cycle'=>$next]);
        $book=$this->createBook($nextFixture,'RKA 2038');
        $svc->saveSection($book->sections()->where('code','intro')->sole(),$users['editor']->id,'Anggaran baru.');
        $expected=$this->reviewAll($book,$next,$users['reviewer']->id);
        $this->assertSame($source['planning_source_hash'],app(PlanningBookReport::class)->capture($next)['planning_source_hash']);
        // A source edit after review, even with identical current budget, must invalidate publication.
        $historicalSnapshot=$v2->snapshot;
        $v2->update(['snapshot'=>array_replace($historicalSnapshot,['sha256'=>str_repeat('f',64)])]);
        $this->invalid(fn () => $svc->publish($book,$users['publisher']->id,$expected));
        $this->assertSame('draft',$book->fresh()->status);
        $v2->update(['snapshot'=>$historicalSnapshot]);
        $published=$svc->publish($book,$users['publisher']->id,$expected)->fresh();
        $saved=$published->snapshot;
        $pdf=$this->bytes($published,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (getenv('RKA_EXPORT_QA')==='1') {
            $directory=base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/history-planning.pdf',$pdf);
        }
        $path=tempnam(sys_get_temp_dir(),'history-book-');
        try {
            file_put_contents($path,$this->bytes($published,'docx'));
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml=$zip->getFromName('word/document.xml');
            foreach (['Perbandingan anggaran 2037 dengan 2038','Perbandingan anggaran per unit 2037 dengan 2038',
                'Perbandingan kategori dan unit 2037 dengan 2038','Sumber historis dan keterbandingan','1.320,00','20,00','-100,00',
                '53,55',$unitLabel,$newLabel,$oldLabel,'Buku #'.$v1->id.' v1','Buku #'.$v2->id.' v2'] as $needle) {
                $this->assertStringContainsString($needle,$xml);
            }
            $zip->close();
            file_put_contents($path,$this->bytes($published,'xlsx'));
            $xlsx=(new Xlsx())->load($path);
            $sheet=$xlsx->getSheetByName('Anggaran Antar Tahun');
            $this->assertSame(1100.0,(float)$sheet->getCell('B2')->getValue());
            $this->assertSame(1100.0,(float)$sheet->getCell('C2')->getValue());
            $this->assertSame(1320.0,(float)$sheet->getCell('D2')->getValue());
            $this->assertSame(20.0,(float)$sheet->getCell('E2')->getValue());
            $this->assertSame('',(string)$sheet->getCell('E9')->getValue());
            $this->assertNotNull($xlsx->getSheetByName('Sumber Historis'));
            $this->assertNull($xlsx->getSheetByName('Realisasi Historis'));
            $unitSheet=$xlsx->getSheetByName('Unit Antar Tahun');
            $categorySheet=$xlsx->getSheetByName('Kategori Antar Tahun');
            $this->assertNotNull($unitSheet);
            $this->assertNotNull($categorySheet);
            foreach (['history_year_units'=>$unitSheet,'history_year_categories'=>$categorySheet] as $key=>$worksheet) {
                foreach ($history[$key]['rows'] as $index=>$row) {
                    foreach ($row as $col=>$value) {
                        $actual=$worksheet->getCell([$col+1,$index+2])->getValue();
                        if ($value!=='' && $col>=2) $this->assertSame($value,bcadd((string)$actual,'0',2));
                        else $this->assertSame($value,(string)$actual);
                    }
                }
            }
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }

        // Change a current category policy in an isolated fixture: keep source values but suppress growth.
        $settings=$next->fresh()->settings;
        $changed=$settings;
        $changed['budget_profile']['sharing_already_in_expense']=true;
        $next->update(['settings'=>$changed]);
        $comparison=app(PlanningBookReport::class)->capture($next)['financial_report']['historical']['history_year'];
        $this->assertSame(['Pendapatan','1100.00','1100.00','1320.00',''],$comparison['rows'][0]);
        $changedDetail=app(PlanningBookReport::class)->capture($next)['financial_report']['historical']['history_year_units'];
        $this->assertTrue(collect($changedDetail['rows'])->every(fn ($row)=>$row[5]===''));
        $next->update(['settings'=>$settings]);

        // A tampered latest historical snapshot must not be treated as an approved baseline.
        $bad=$v2->snapshot;
        $bad['financial_report']['consolidated']['income']='1.00';
        $v2->update(['snapshot'=>$bad]);
        $preview=app(PlanningBookReport::class)->capture($next);
        $this->assertNotSame($source['planning_source_hash'],$preview['planning_source_hash']);
        $this->assertSame(['Pendapatan','1100.00','','1320.00',''],$preview['financial_report']['historical']['history_year']['rows'][0]);
        $staleDetail=collect($preview['financial_report']['historical']['history_year_units']['rows']);
        $this->assertSame([$unitLabel,'Pendapatan','1100.00','','1320.00',''],
            $staleDetail->first(fn($r)=>$r[0]===$unitLabel && $r[1]==='Pendapatan'));
        $this->assertEquals($saved,$published->fresh()->snapshot);
        // A broken supersession chain is not a substitute for an approved revision.
        $v2->update(['snapshot'=>array_replace($historicalSnapshot,['supersedes_book_id'=>null])]);
        $broken=app(PlanningBookReport::class)->capture($next)['financial_report']['historical'];
        $this->assertSame(['Pendapatan','','','1320.00',''],$broken['history_year']['rows'][0]);
        $this->assertContains('Rantai versi tidak lengkap atau ambigu',array_column($broken['history_sources']['rows'],3));
        $this->assertArrayNotHasKey('history_year_units',$broken);
        $this->assertArrayNotHasKey('history_year_categories',$broken);
        $v2->update(['snapshot'=>$historicalSnapshot]);
        // The schema enforces a unique organization/year. Do not compare different fiscal periods.
        $cycle->update(['starts_on'=>'2037-02-01']);
        $preview=app(PlanningBookReport::class)->capture($next)['financial_report']['historical'];
        $this->assertArrayNotHasKey('history_year',$preview);
        $this->assertContains('Tidak ada periode tahun sebelumnya yang sepadan',array_column($preview['history_sources']['rows'],3));
        $this->assertArrayNotHasKey('history_year_units',$preview);
        $this->assertArrayNotHasKey('history_year_categories',$preview);
    }


    public function test_cash_projection_reuses_schedules_requires_explicit_assumptions_and_freezes_all_outputs(): void
    {
        $f=$this->fixture(true,true);
        extract($f);
        $capture=app(PlanningBookReport::class);
        $cashService=app(\App\Services\RkaPlatform\PlanningCashProjection::class);
        $recon=app(\App\Services\RkaPlatform\FinancialReconciliationService::class);
        $this->assertSame('not_configured',$capture->capture($cycle)['financial_report']['cash_projection']['status']);
        $this->invalid(fn () => $cashService->save($cycle,$users['unit_manager']->id,true,'100','Opening','GRANT'),AuthorizationException::class);
        $this->invalid(fn () => $cashService->save($cycle,User::factory()->create()->id,true,'100','Opening','GRANT'),AuthorizationException::class);
        $page=Livewire::actingAs($users['finance'])->test(RkaPlatformWorkspace::class)
            ->assertSee('Asumsi proyeksi kas (opsional)')
            ->set('cashProjectionConfirmed',true)->set('cashOpeningReference','Saldo awal uji 1 Januari')
            ->call('saveCashProjection')->assertHasErrors('cashOpeningBalance')
            ->set('cashOpeningBalance','100.00')->set('cashNoncashCategories','INVALID')
            ->call('saveCashProjection')->assertHasErrors('cashProjection');
        $before=$recon->calculate($cycle->fresh());
        $page->set('cashNoncashCategories','GRANT')->call('saveCashProjection')->assertHasNoErrors()
            ->assertSet('cashOpeningBalance','100.00');
        $this->assertSame($before,$recon->calculate($cycle->fresh()));
        $this->assertSame('100.00',$cycle->fresh()->settings['cash_projection']['opening_balance']);
        $this->assertDatabaseHas('rka_audit_events',['organization_id'=>$org->id,'action'=>'cash_projection.updated','subject_id'=>$cycle->id,'actor_id'=>$users['finance']->id]);
        $missing=$capture->capture($cycle)['financial_report']['cash_projection'];
        $this->assertSame('unavailable',$missing['status']);
        $this->assertStringContainsString('1 rincian kas',$missing['message']);
        $this->assertSame([],$missing['tables']);
        $this->assertArrayNotHasKey('closing_balance',$missing);
        // Isolated fixture input: complete the cash timing on the existing budget leaves.
        $lines[0]->update(['period_amounts'=>['2037-03'=>'1000.00']]);
        $investment=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'name'=>'Investasi tunai','category'=>'CAPEX','amount'=>'400.00',
            'period_amounts'=>['2037-02'=>'400.00'],'created_by'=>$users['owner']->id]);
        app(FinancialApprovalService::class)->approveBudget($investment,$users['finance']->id);
        $source=$capture->capture($cycle);
        $cash=$source['financial_report']['cash_projection'];
        $this->assertSame('available',$cash['status']);
        $this->assertSame('449.50',$cash['closing_balance']);
        $this->assertSame(2,$cash['deficit_months']);
        $table=$cash['tables'][0];
        $this->assertSame(['2037-01','100.00','0.00','250.50','0.00','-150.50'],$table['rows'][0]);
        $this->assertSame(['2037-02','-150.50','0.00','0.00','400.00','-550.50'],$table['rows'][1]);
        $this->assertSame(['2037-03','-550.50','1000.00','0.00','0.00','449.50'],$table['rows'][2]);
        $this->assertSame(['2037-12','449.50','0.00','0.00','0.00','449.50'],$table['rows'][11]);
        $this->assertSame(['Total periode','100.00','1000.00','250.50','400.00','449.50'],$table['rows'][12]);
        $this->assertSame(['Pendapatan nonkas dikecualikan','100,00'],$cash['tables'][1]['rows'][3]);
        $this->assertSame('849.50',$source['financial_report']['consolidated']['surplus']);
        // Finance-only settings are not hydrated for ordinary unit members.
        Livewire::actingAs($users['unit_manager'])->test(RkaPlatformWorkspace::class)
            ->assertDontSee('Asumsi proyeksi kas (opsional)')->assertSet('cashOpeningBalance','')
            ->call('saveCashProjection')->assertForbidden();
        $book=$this->createBook($f,'Buku dengan proyeksi kas');
        $svc=app(BookPublishingService::class);
        $svc->saveSection($book->sections()->where('code','intro')->sole(),$users['editor']->id,'Skenario kas.');
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        config()->set('rka_platform.enable_official_publication',true);
        $financialBefore=$recon->calculate($cycle->fresh());
        $cashService->save($cycle,$users['finance']->id,true,'200','Saldo awal uji 1 Januari','GRANT');
        $this->assertSame($financialBefore,$recon->calculate($cycle->fresh()));
        $this->invalid(fn () => $svc->publish($book,$users['publisher']->id,$expected));
        $this->assertSame('draft',$book->fresh()->status);
        $cashService->save($cycle,$users['finance']->id,true,'100','Saldo awal uji 1 Januari','GRANT');
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        $published=$svc->publish($book,$users['publisher']->id,$expected)->fresh();
        $saved=$published->snapshot;
        // MySQL normalizes object key order; preserve strict types and ordered table rows.
        $canonical = fn (array $value) => BookPublishingService::snapshotHash([
            'document_kind'=>'planning','reporting_schema_version'=>10,'cash_projection'=>$value,
        ]);
        $this->assertSame($canonical($cash),$canonical($saved['financial_report']['cash_projection']));
        $this->assertSame($cash['tables'][0]['rows'],$saved['financial_report']['cash_projection']['tables'][0]['rows']);
        $pdf=$this->bytes($published,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (getenv('RKA_EXPORT_QA')==='1') {
            $directory=base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/cash-planning.pdf',$pdf);
        }
        $path=tempnam(sys_get_temp_dir(),'cash-book-');
        try {
            file_put_contents($path,$this->bytes($published,'docx'));
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml=$zip->getFromName('word/document.xml');
            foreach (['Proyeksi kas bulanan berbasis anggaran','Dasar dan batas proyeksi kas','-550,50','449,50',
                'Saldo awal uji 1 Januari','GRANT','bukan saldo bank'] as $needle) $this->assertStringContainsString($needle,$xml);
            $this->assertTrue((new \DOMDocument())->loadXML($xml));
            $zip->close();
            file_put_contents($path,$this->bytes($published,'xlsx'));
            $xlsx=(new Xlsx())->load($path);
            $sheet=$xlsx->getSheetByName('Proyeksi Kas');
            $this->assertNotNull($sheet);
            foreach ($table['rows'] as $i=>$row) {
                foreach ($row as $j=>$value) {
                    $actual=$sheet->getCell([$j+1,$i+2])->getValue();
                    if ($j===0) $this->assertSame($value,$actual);
                    else $this->assertSame($value,bcadd((string)$actual,'0',2));
                }
            }
            $assumptionsSheet=$xlsx->getSheetByName('Dasar Proyeksi Kas');
            $this->assertSame('Saldo awal uji 1 Januari',$assumptionsSheet->getCell('B2')->getValue());
            $this->assertTrue($assumptionsSheet->getStyle('B9')->getAlignment()->getWrapText());
            $this->assertGreaterThan(45,$assumptionsSheet->getRowDimension(9)->getRowHeight());
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }
        // The same plan exported again must retain frozen cash assumptions, not live settings.
        $cashService->save($cycle,$users['finance']->id,false,'','','');
        $this->assertSame('not_configured',$capture->capture($cycle)['financial_report']['cash_projection']['status']);
        $this->assertSame($saved,$published->fresh()->snapshot);
        $this->assertSame('449.50',$published->fresh()->snapshot['financial_report']['cash_projection']['closing_balance']);
        $cashService->save($cycle,$users['finance']->id,true,'100','Saldo awal uji','GRANT');
        $newPage=Livewire::actingAs($users['owner'])->test(RkaPlatformWorkspace::class)
            ->set('cycleName','RKA 2038')->set('cycleYear',2038)->set('cycleStart','2038-01-01')->set('cycleEnd','2038-12-31')
            ->call('createCycle')->assertHasNoErrors()->assertSet('cashProjectionConfirmed',false)->assertSet('cashOpeningBalance','');
        $this->assertArrayNotHasKey('cash_projection',Cycle::findOrFail($newPage->get('cycleId'))->settings);
        $cycle->update(['status'=>'closed']);
        $this->invalid(fn () => $cashService->save($cycle,$users['finance']->id,false,'','',''));
    }

    public function test_cash_projection_does_not_invent_separate_sharing_timing_or_unclassified_investment(): void
    {
        $f=$this->fixture(false,true);
        extract($f);
        $cashService=app(\App\Services\RkaPlatform\PlanningCashProjection::class);
        $capture=app(PlanningBookReport::class);
        $cashService->save($cycle,$users['finance']->id,true,'0','Saldo nol eksplisit','GRANT');
        $cash=$capture->capture($cycle)['financial_report']['cash_projection'];
        $this->assertSame('unavailable',$cash['status']);
        $this->assertStringContainsString('Sharing Budget terpisah',$cash['message']);
        $this->assertSame([],$cash['tables']);
        $settings=$cycle->fresh()->settings;
        unset($settings['budget_profile']['investment_categories']);
        $cycle->update(['settings'=>$settings]);
        $cash=$capture->capture($cycle)['financial_report']['cash_projection'];
        $this->assertSame('unavailable',$cash['status']);
        $this->assertStringContainsString('pemisahan kategori investasi',$cash['message']);
        $this->assertArrayNotHasKey('closing_balance',$cash);
    }


    public function test_cash_projection_adds_only_explicit_extra_flows_and_separate_sharing_once(): void
    {
        $f=$this->fixture(false,true);
        extract($f);
        $capture=app(PlanningBookReport::class);
        $cashService=app(\App\Services\RkaPlatform\PlanningCashProjection::class);
        $recon=app(\App\Services\RkaPlatform\FinancialReconciliationService::class);
        $lines[0]->update(['period_amounts'=>['2037-03'=>'1000.00']]);
        $capex=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'name'=>'Investasi tunai','category'=>'CAPEX','amount'=>'400.00',
            'period_amounts'=>['2037-02'=>'400.00'],'created_by'=>$users['owner']->id]);
        app(FinancialApprovalService::class)->approveBudget($capex,$users['finance']->id);
        $row=fn ($type,$month,$amount,$reference)=>compact('type','month','amount','reference');
        $flows=[
            $row('sharing','2037-01','20.00','Tagihan sharing A'),
            $row('sharing','2037-02','30.25','Tagihan sharing B'),
            $row('receivable','2037-01','120.00','Piutang awal A'),
            $row('payable','2037-02','75.00','Utang awal B'),
            $row('financing_in','2037-02','300.00','Pinjaman awal'),
            $row('financing_out','2037-03','100.00','Angsuran pokok'),
            $row('other_in','2037-04','50.00','Penerimaan lain'),
            $row('other_out','2037-04','25.00','Pembayaran lain'),
        ];
        $save=fn (array $extra,bool $internal=false,string $ref='') =>
            $cashService->save($cycle,$users['finance']->id,true,'100','Saldo awal uji','GRANT',$extra,$internal,$ref);
        $before=$recon->calculate($cycle->fresh());
        $initial=$capture->capture($cycle);
        foreach ([
            [$flows[0]], // incomplete sharing schedule
            [$row('sharing','2037-01','50.26','Berlebih')],
            [$row('receivable','2038-01','100.00','Periode salah')],
            [$row('receivable','2037-01','-1.00','Negatif')],
            [$row('receivable','2037-01','0.00','Nol')],
            [$row('payable','2037-02','100.00',' ')],
            [$row('invalid','2037-01','10.00','Jenis salah')],
            [$flows[2],array_replace($flows[2],['reference'=>' PIUTANG AWAL A ','amount'=>'121.00'])],
        ] as $invalid) $this->invalid(fn ()=>$save($invalid));
        $this->invalid(fn ()=>$save($flows,true,'Tidak boleh ganda'));
        $this->invalid(fn ()=>$save([],true,''));
        $this->assertSame('not_configured',$capture->capture($cycle)['financial_report']['cash_projection']['status']);

        $page=Livewire::actingAs($users['finance'])->test(RkaPlatformWorkspace::class)
            ->set('cashProjectionConfirmed',true)->set('cashOpeningBalance','100')
            ->set('cashOpeningReference','Saldo awal uji')->set('cashNoncashCategories','GRANT')
            ->assertSee('Sharing terpisah: 50,25 IDR')
            ->call('addCashFlow')->assertSet('cashAdditionalFlows',[['type'=>'','month'=>'','amount'=>'','reference'=>'']])
            ->call('removeCashFlow',0)->assertSet('cashAdditionalFlows',[])
            ->set('cashAdditionalFlows',$flows)->call('saveCashProjection')->assertHasNoErrors();
        $source=$capture->capture($cycle);
        $cash=$source['financial_report']['cash_projection'];
        $this->assertSame('available',$cash['status']);
        $this->assertSame('669.25',$cash['closing_balance']);
        $this->assertSame(2,$cash['deficit_months']);
        $this->assertSame(['2037-01','100.00','120.00','270.50','-150.50','-50.50'],$cash['tables'][0]['rows'][0]);
        $this->assertSame(['2037-02','-50.50','300.00','505.25','-205.25','-255.75'],$cash['tables'][0]['rows'][1]);
        $this->assertSame(['2037-03','-255.75','1000.00','100.00','900.00','644.25'],$cash['tables'][0]['rows'][2]);
        $this->assertSame(['2037-04','644.25','50.00','25.00','25.00','669.25'],$cash['tables'][0]['rows'][3]);
        $this->assertSame(['Total periode','100.00','1470.00','900.75','569.25','669.25'],$cash['tables'][0]['rows'][12]);
        $this->assertSame(['Total periode','1000.00','250.50','400.00','470.00','250.25'],$cash['tables'][2]['rows'][12]);
        $this->assertCount(8,$cash['tables'][3]['rows']);
        $this->assertSame($initial['financial_report']['consolidated'],$source['financial_report']['consolidated']);
        $this->assertSame($before,$recon->calculate($cycle->fresh()));
        $this->assertCount(8,$page->get('cashAdditionalFlows'));
        $events=DB::table('rka_audit_events')->where('organization_id',$org->id)->where('action','cash_projection.updated')->count();
        // Same assumptions in a different input order remain the same decision on SQLite and MySQL.
        $save(array_reverse($flows));
        $this->assertSame($events,DB::table('rka_audit_events')->where('organization_id',$org->id)->where('action','cash_projection.updated')->count());
        $this->assertSame($source['planning_source_hash'],$capture->capture($cycle)['planning_source_hash']);
        Livewire::actingAs($users['unit_manager'])->test(RkaPlatformWorkspace::class)
            ->assertDontSee('Arus kas tambahan')->assertSet('cashAdditionalFlows',[])
            ->call('addCashFlow')->assertForbidden();
        $this->invalid(fn ()=>$cashService->save($cycle,$users['reviewer']->id,true,'100','Saldo','GRANT',$flows),AuthorizationException::class);

        // Current sharing amount must still match the scheduled amount.
        $pool->update(['amount'=>'60.25','allocations'=>[$unit->id=>'60.25']]);
        $stale=$capture->capture($cycle)['financial_report']['cash_projection'];
        $this->assertSame('unavailable',$stale['status']);
        $this->assertStringContainsString('Total jadwal pembayaran Sharing Budget',$stale['message']);
        $pool->update(['amount'=>'50.25','allocations'=>[$unit->id=>'50.25']]);

        $book=$this->createBook($f,'Buku proyeksi kas lengkap');
        $svc=app(BookPublishingService::class);
        $svc->saveSection($book->sections()->where('code','intro')->sole(),$users['editor']->id,'Arus kas tambahan.');
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        config()->set('rka_platform.enable_official_publication',true);
        $withoutSharing=array_values(array_filter($flows,fn ($flow)=>$flow['type']!=='sharing'));
        $save($withoutSharing,true,'Alokasi internal; tidak ada pembayaran tambahan');
        $internal=$capture->capture($cycle)['financial_report']['cash_projection'];
        $this->assertSame('719.50',$internal['closing_balance']);
        $this->assertContains(['Sharing tanpa tambahan kas','50,25'],$internal['tables'][1]['rows']);
        $this->invalid(fn ()=>$svc->publish($book,$users['publisher']->id,$expected));
        $pool->update(['amount'=>'60.25','allocations'=>[$unit->id=>'60.25']]);
        $stale=$capture->capture($cycle)['financial_report']['cash_projection'];
        $this->assertSame('unavailable',$stale['status']);
        $this->assertStringContainsString('Total Sharing Budget berubah',$stale['message']);
        $pool->update(['amount'=>'50.25','allocations'=>[$unit->id=>'50.25']]);
        $save($flows);
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        $published=$svc->publish($book,$users['publisher']->id,$expected)->fresh();
        $frozen=$published->snapshot;
        $digest=fn ($value)=>BookPublishingService::snapshotHash(['document_kind'=>'planning','reporting_schema_version'=>11,'cash'=>$value]);
        $this->assertSame($digest($cash),$digest($frozen['financial_report']['cash_projection']));
        $this->assertSame($cash['tables'][0]['rows'],$frozen['financial_report']['cash_projection']['tables'][0]['rows']);
        $pdf=$this->bytes($published,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (getenv('RKA_EXPORT_QA')==='1') {
            $directory=base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/cash-additional-planning.pdf',$pdf);
        }
        $path=tempnam(sys_get_temp_dir(),'cash-extended-');
        try {
            file_put_contents($path,$this->bytes($published,'docx'));
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml=$zip->getFromName('word/document.xml');
            foreach (['Komponen arus kas bulanan','Rincian arus kas di luar anggaran langsung','Pembayaran sharing terpisah',
                'Penerimaan piutang awal','Pembayaran utang awal','Angsuran pokok','669,25','-255,75'] as $text) $this->assertStringContainsString($text,$xml);
            $this->assertTrue((new \DOMDocument())->loadXML($xml));
            $zip->close();
            file_put_contents($path,$this->bytes($published,'xlsx'));
            $xlsx=(new Xlsx())->load($path);
            foreach ([0,2,3] as $index) {
                $table=$cash['tables'][$index];
                $sheet=$xlsx->getSheetByName($table['sheet']);
                $this->assertNotNull($sheet);
                foreach ($table['rows'] as $i=>$data) {
                    foreach ($data as $j=>$value) {
                        $actual=$sheet->getCell([$j+1,$i+2])->getValue();
                        $this->assertSame($value,in_array($j,$table['money_columns'],true) ? bcadd((string)$actual,'0',2) : $actual);
                    }
                }
            }
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }
        // Saving the next assumptions cannot rewrite the published scenario.
        $save($withoutSharing,true,'Alokasi internal');
        $this->assertSame($frozen,$published->fresh()->snapshot);
        $this->assertSame('669.25',$published->fresh()->snapshot['financial_report']['cash_projection']['closing_balance']);
        // Sharing already included in direct expense must not be counted again.
        $settings=$cycle->fresh()->settings;
        $settings['budget_profile']['sharing_already_in_expense']=true;
        $cycle->update(['settings'=>$settings]);
        $this->invalid(fn ()=>$save($flows));
        $this->invalid(fn ()=>$save($withoutSharing,true,'Alokasi internal'));
        $save($withoutSharing);
        $this->assertSame('719.50',$capture->capture($cycle)['financial_report']['cash_projection']['closing_balance']);
    }


    public function test_program_timeline_is_explicit_optional_and_frozen_in_all_book_formats(): void
    {
        $f=$this->fixture(true,true);
        extract($f);
        Membership::where('organization_id',$org->id)->where('user_id',$users['unit_manager']->id)->update(['unit_id'=>$unit->id]);
        $drafts=app(\App\Services\RkaPlatform\BudgetDraftService::class);
        $actor=$users['unit_manager']->id;
        $input=['lineName'=>'Kegiatan lintas bulan','lineCategory'=>'COST','lineCalculationMode'=>'manual',
            'lineAmount'=>'60.00','linePeriods'=>['2037-01'=>'60.00'],'lineActivityMode'=>'explicit',
            'lineActivityMonths'=>['2037-07','2037-03']];
        $page=Livewire::actingAs($users['unit_manager'])->test(RkaPlatformWorkspace::class)
            ->set('lineName',$input['lineName'])->set('lineCategory','COST')->set('lineAmount','60')
            ->set('linePeriods',$input['linePeriods'])->set('lineActivityMode','explicit')
            ->set('lineActivityMonths',['2038-01'])->call('addBudget')->assertHasErrors('lineActivityMonths')
            ->set('lineActivityMonths',$input['lineActivityMonths'])->call('addBudget')->assertHasNoErrors()
            ->assertSet('lineActivityMode','none')->assertSet('lineActivityMonths',[]);
        $line=BudgetLine::where('name',$input['lineName'])->sole();
        $this->assertSame(['2037-03','2037-07'],$line->metadata['activity_months']);
        $page->call('beginBudgetDraftEdit',$line->id)->assertSet('lineActivityMode','explicit')
            ->assertSet('lineActivityMonths',['2037-03','2037-07'])
            ->set('linePeriods',['2037-02'=>'60'])->call('addBudget')->assertHasNoErrors();
        $line->refresh();
        $this->assertSame('60.00',$line->period_amounts['2037-02']);
        $this->assertSame(['2037-03','2037-07'],$line->metadata['activity_months']);
        $copy=$drafts->create($cycle,$actor,array_replace($input,['lineName'=>'Kegiatan sesuai alokasi',
            'lineActivityMode'=>'budget','linePeriods'=>['2037-04'=>'60']]));
        $this->assertSame(['2037-04'],$copy->metadata['activity_months']);
        // Older callers editing only financial fields keep the previously confirmed activity.
        $plain=array_diff_key(array_replace($input,['lineName'=>$copy->name,'linePeriods'=>['2037-05'=>'60']]),array_flip(['lineActivityMode','lineActivityMonths']));
        $copy=$drafts->update($cycle,$actor,$copy->id,$drafts::fingerprint($copy->fresh()),$plain);
        $this->assertSame(['2037-04'],$copy->metadata['activity_months']);
        $this->assertSame('60.00',$copy->period_amounts['2037-05']);
        $zero=$drafts->create($cycle,$actor,array_replace($input,['lineName'=>'Kegiatan tanpa biaya','lineAmount'=>'0','linePeriods'=>[],
            'lineActivityMonths'=>['2037-06']]));
        $this->assertSame('0.00',$zero->amount);
        $this->invalid(fn()=>$drafts->create($cycle,$actor,array_replace($input,['lineActivityMode'=>'budget','linePeriods'=>[]])));
        $this->invalid(fn()=>$drafts->create($cycle,$actor,array_replace($input,['lineActivityMonths'=>['2037-03','2037-03']])));
        $this->invalid(fn()=>$drafts->create($cycle,$actor,array_replace($input,['lineActivityMonths'=>[]])));
        $capture=app(PlanningBookReport::class);
        $draft=$capture->capture($cycle,false,true);
        $this->assertSame(['scheduled'=>3,'missing'=>3,'invalid'=>0],$draft['financial_report']['program_timeline']['counts']);
        $this->assertSame('Belum disetujui',$draft['financial_report']['program_timeline']['rows'][0]['approval']);
        $approval=app(FinancialApprovalService::class);
        $old=$approval::reviewFingerprint($zero->fresh(),$cycle->fresh());
        $zero=$drafts->update($cycle,$actor,$zero->id,$drafts::fingerprint($zero->fresh()),
            array_replace($input,['lineName'=>$zero->name,'lineAmount'=>'0','linePeriods'=>[],'lineActivityMonths'=>['2037-08']]));
        $this->invalid(fn()=>$approval->approveBudget($zero,$users['finance']->id,$old));
        foreach ([$line,$copy,$zero] as $item) $approval->approveBudget($item,$users['finance']->id);
        $this->invalid(fn()=>$drafts->editable($cycle,$actor,$line->id));
        $source=$capture->capture($cycle);
        $timeline=$source['financial_report']['program_timeline'];
        $this->assertSame(['scheduled'=>3,'missing'=>3,'invalid'=>0],$timeline['counts']);
        $this->assertSame(['2037-03','2037-07'],$timeline['rows'][0]['months']);
        $this->assertSame(['2037-04'],$timeline['rows'][1]['months']);
        $this->assertSame(['2037-08'],$timeline['rows'][2]['months']);
        $this->assertNull($timeline['rows'][0]['approval']);
        $this->assertSame('370.50',$source['financial_report']['consolidated']['direct_expense']);
        $book=$this->createBook($f,'Buku Timeline Program');
        $svc=app(BookPublishingService::class);
        $svc->saveSection($book->sections()->where('code','intro')->sole(),$users['editor']->id,'Timeline program kerja.');
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        config()->set('rka_platform.enable_official_publication',true);
        $published=$svc->publish($book,$users['publisher']->id,$expected)->fresh();
        $frozen=$published->snapshot;
        $table=app(\App\Services\RkaPlatform\ProgramTimeline::class)->table($frozen);
        $this->assertSame(['A · Unit A','COST','','Kegiatan lintas bulan','Direncanakan','','','X','','','','X','','','','',''],$table['rows'][0]);
        $this->assertSame('2037-01',$table['headers'][5]);
        $this->assertSame('2037-12',end($table['headers']));
        $pdf=$this->bytes($published,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (getenv('RKA_EXPORT_QA')==='1') {
            $directory=base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/program-timeline.pdf',$pdf);
        }
        $path=tempnam(sys_get_temp_dir(),'program-timeline-');
        try {
            file_put_contents($path,$this->bytes($published,'docx'));
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml=$zip->getFromName('word/document.xml');
            foreach (['Lampiran · Timeline program kerja','Timeline kegiatan','Kegiatan lintas bulan','Kegiatan tanpa biaya','2037-01','2037-12','X = rencana pelaksanaan'] as $needle)
                $this->assertStringContainsString($needle,$xml);
            $this->assertTrue((new \DOMDocument())->loadXML($xml));
            $zip->close();
            file_put_contents($path,$this->bytes($published,'xlsx'));
            $xlsx=(new Xlsx())->load($path);
            $sheet=$xlsx->getSheetByName('Timeline Kegiatan');
            $this->assertNotNull($sheet);
            foreach ($table['rows'] as $i=>$row) foreach ($row as $j=>$value)
                $this->assertSame($value,(string)$sheet->getCell([$j+1,$i+2])->getValue());
            $this->assertSame('F2',$sheet->getFreezePane());
            $financial=$xlsx->getSheetByName('Rincian Anggaran');
            $this->assertNotNull($financial);
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }
        $oldSnapshot=$frozen;
        $oldSnapshot['reporting_schema_version']=11;
        $this->assertNull(app(\App\Services\RkaPlatform\ProgramTimeline::class)->table($oldSnapshot));
        $this->assertSame([] ,app(\App\Services\RkaPlatform\ProgramTimeline::class)->printGroups($oldSnapshot));
        // Activity-only revisions update the next source, never the published version or cash.
        $revisions=app(\App\Services\RkaPlatform\BudgetRevisionService::class);
        $change=app(\App\Services\RkaPlatform\BudgetChangePreview::class);
        $inputs=[['id'=>(string)$line->id,'amount'=>'','activity_mode'=>'explicit','activity_months'=>['2037-11']]];
        $result=$change->preview($cycle,$users['owner']->id,$unit->id,$inputs,null,true);
        $request=$revisions->submit($cycle,$users['owner']->id,$unit->id,$inputs,$result,'Pindah waktu kegiatan',null,true);
        $pending=$capture->capture($cycle,false,true);
        $this->assertSame(['2037-03','2037-07'],$pending['financial_report']['program_timeline']['rows'][0]['months']);
        $this->invalid(fn()=>$capture->capture($cycle));
        $revisions->decide($cycle,$request->id,$users['finance']->id,'approved');
        $fresh=$capture->capture($cycle);
        $this->assertSame(['2037-11'],$fresh['financial_report']['program_timeline']['rows'][0]['months']);
        $this->assertSame($source['financial_report']['consolidated'],$fresh['financial_report']['consolidated']);
        $this->assertSame($source['financial_report']['cash_projection'],$fresh['financial_report']['cash_projection']);
        $this->assertNotSame($source['planning_source_hash'],$fresh['planning_source_hash']);
        $this->assertSame($frozen,$published->fresh()->snapshot);
    }


    public function test_standard_book_is_one_click_tenant_scoped_and_reuses_drafts_without_overwriting_custom_templates(): void
    {
        $f=$this->fixture(true,true);
        extract($f);
        $factory=app(\App\Services\RkaPlatform\BookDraftFactory::class);
        $svc=app(BookPublishingService::class);
        $report=app(PlanningBookReport::class);
        // A real user may already have a custom template with the same name.
        $template->update(['name'=>'Buku RKA Standar']);
        $custom=$template->fresh()->sections;
        $foreign=Organization::create(['name'=>'Foreign','slug'=>'foreign-standard']);
        $foreignTemplate=BookTemplate::create(['organization_id'=>$foreign->id,'name'=>'Buku RKA Standar','sections'=>$custom]);
        $this->invalid(fn()=>$factory->standard($cycle,$users['reviewer']->id),AuthorizationException::class);
        $this->invalid(fn()=>$factory->standard($cycle,$users['finance']->id),AuthorizationException::class);
        $this->invalid(fn()=>$factory->standard($cycle,User::factory()->create()->id),AuthorizationException::class);
        Livewire::actingAs($users['unit_manager'])->test(RkaPlatformWorkspace::class)
            ->assertDontSee('Buka atau buat draf standar')->call('createStandardPlanningBook')->assertForbidden();
        $page=Livewire::actingAs($users['editor'])->test(RkaPlatformWorkspace::class)
            ->assertSee('Buka atau buat draf standar')->call('createStandardPlanningBook')->assertHasNoErrors()
            ->assertSee('Buku RKA 2037')->assertSee('Pendahuluan dan arah kebijakan')
            ->assertSee('Rekap Anggaran Organisasi')->assertSee('Ringkasan Anggaran per Unit')
            ->assertSee('Sharing Budget')->assertSee('Validasi Anggaran Perencanaan');
        $book=Book::findOrFail($page->get('bookId'));
        $this->assertSame('planning',$book->kind);
        $this->assertSame('draft',$book->status);
        $this->assertSame('Buku RKA 2037',$book->title);
        $this->assertNotSame($template->id,$book->template_id);
        $this->assertSame(['narrative','consolidated','unit_budget','shared_cost','reconciliation'],$book->sections()->pluck('block_type')->all());
        $this->assertSame(['draft','review','review','review','review'],$book->sections()->pluck('status')->all());
        $this->assertSame($custom,$template->fresh()->sections);
        $this->assertSame($custom,$foreignTemplate->fresh()->sections);
        $this->assertSame(2,BookTemplate::where('organization_id',$org->id)->count());
        $intro=$book->sections()->where('code','intro')->sole();
        $page->call('selectSection',$intro->id)->set('sectionContent','Arah kebijakan dari penyusun.')
            ->call('saveSection')->assertHasNoErrors();
        $events=DB::table('rka_audit_events')->count();
        $page->call('createStandardPlanningBook')->assertHasNoErrors()->assertSet('bookId',$book->id)
            ->assertSet('sectionId',null)->assertSet('sectionContent','');
        $this->assertSame($book->id,$factory->standard($cycle,$users['owner']->id)->id);
        $this->assertSame($events,DB::table('rka_audit_events')->count());
        $this->assertSame('Arah kebijakan dari penyusun.',$intro->fresh()->content);
        $this->assertSame(1,Book::where('cycle_id',$cycle->id)->count());
        // Existing valid data is assembled without the user creating individual tables.
        $lines[0]->update(['period_amounts'=>['2037-03'=>'1000.00']]);
        $lines[2]->update(['metadata'=>['activity_months'=>['2037-07']]]);
        app(\App\Services\RkaPlatform\PlanningCashProjection::class)->save($cycle,$users['finance']->id,true,'100','Saldo uji','GRANT');
        $draft=app(\App\Services\RkaPlatform\PlanningBookDraft::class)->capture($book,$users['editor']->id);
        $this->assertTrue($draft['is_draft']);
        $this->assertArrayNotHasKey('publication_record',$draft);
        $summaryService=app(\App\Services\RkaPlatform\BookAutoContentService::class);
        $summary=$summaryService->executiveSummary($draft);
        $this->assertStringContainsString('DRAF - BELUM DISAHKAN',$summary['notice']);
        $this->assertSame(['Pendapatan anggaran','1100.00'],$summary['rows'][0]);
        $this->assertSame('849.50',$summary['rows'][2][1]);
        $this->assertSame('849.50',$summary['rows'][5][1]);
        $this->assertSame('849.50',$summary['rows'][6][1]);
        $this->assertSame('available',$draft['financial_report']['cash_projection']['status']);
        $this->assertSame(1,$draft['financial_report']['program_timeline']['counts']['scheduled']);
        $this->assertNull($book->fresh()->snapshot);
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        config()->set('rka_platform.enable_official_publication',true);
        $published=$svc->publish($book,$users['publisher']->id,$expected)->fresh();
        $snapshot=$published->snapshot;
        $this->assertSame($published->id,$snapshot['publication_record']['book_id']);
        $this->assertSame($published->published_at->toIso8601String(),$snapshot['publication_record']['issued_at']);
        $this->assertSame($snapshot['sha256'],BookPublishingService::snapshotHash($snapshot));
        $summary=$summaryService->executiveSummary($snapshot);
        $this->assertStringNotContainsString('DRAF - BELUM DISAHKAN',$summary['notice']);
        $this->assertSame('849.50',$summary['rows'][2][1]);
        $legacy=$snapshot;
        $legacy['reporting_schema_version']=13;
        $this->assertNull($summaryService->executiveSummary($legacy));
        $pdf=$this->bytes($published,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (getenv('RKA_EXPORT_QA')==='1') {
            $directory=base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/standard-book.pdf',$pdf);
        }
        $path=tempnam(sys_get_temp_dir(),'standard-rka-');
        try {
            $docx=$this->bytes($published,'docx');
            file_put_contents($path,$docx);
            if (getenv('RKA_EXPORT_QA')==='1') file_put_contents($directory.'/standard-front-matter.docx',$docx);
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml=$zip->getFromName('word/document.xml');
            foreach (['Pendahuluan dan arah kebijakan','Arah kebijakan dari penyusun.','Rekap Anggaran Organisasi',
                'Ringkasan Anggaran per Unit','Sharing Budget','Validasi Anggaran Perencanaan','Proyeksi kas bulanan berbasis anggaran',
                'Lampiran · Timeline program kerja','Lampiran · Rincian anggaran','Market Day',
                'Ringkasan eksekutif keuangan','Penerbitan di aplikasi:','bukan tanda tangan atau nomor keputusan organ',$snapshot['sha256']] as $needle) $this->assertStringContainsString($needle,$xml);
            $this->assertStringNotContainsString('>Narasi unit terverifikasi<',$xml);
            $this->assertStringContainsString('Narasi: 0 dari 0 pertanyaan terverifikasi',$xml);
            $this->assertNotFalse($zip->getFromName('word/media/kpi-chart.png'));
            $document = new \DOMDocument();
            $this->assertTrue($document->loadXML($xml));
            $xpath = new \DOMXPath($document);
            $xpath->registerNamespace('w','http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $landscape = false;
            $portraitTables = $landscapeTables = 0;
            foreach ($xpath->query('/w:document/w:body/*') as $element) {
                if ($xpath->query('w:pPr/w:sectPr',$element)->length) $landscape = true;
                if ($element->localName !== 'tbl') continue;
                $expectedWidth = $landscape ? 22228 : 9638;
                $this->assertSame((string)$expectedWidth,$xpath->query('w:tblPr/w:tblW',$element)->item(0)->getAttribute('w:w'));
                $widths = [];
                foreach ($xpath->query('w:tblGrid/w:gridCol',$element) as $column) $widths[] = (int)$column->getAttribute('w:w');
                $this->assertSame($expectedWidth,array_sum($widths));
                if ($landscape) $landscapeTables++;
                else $portraitTables++;
                if ($xpath->query('w:tr[1]//w:t[text()="Indikator rencana"]',$element)->length) {
                    $this->assertFalse($landscape);
                    $this->assertSame([6553,3085],$widths);
                }
            }
            $this->assertGreaterThan(0,$portraitTables);
            $this->assertGreaterThan(0,$landscapeTables);
            $zip->close();
            file_put_contents($path,$this->bytes($published,'xlsx'));
            $reader=new Xlsx();
            $reader->setIncludeCharts(true);
            $xlsx=$reader->load($path);
            foreach (['Ringkasan Eksekutif','Proyeksi Kas','Timeline Kegiatan','Rincian Anggaran'] as $sheet) $this->assertNotNull($xlsx->getSheetByName($sheet));
            $overview=$xlsx->getSheetByName('Ringkasan Eksekutif');
            foreach ($summary['rows'] as $index=>$row) {
                $this->assertSame($row[0],$overview->getCell('A'.($index+2))->getValue());
                $this->assertSame($row[1],bcadd((string)$overview->getCell('B'.($index+2))->getValue(),'0',2));
            }
            $this->assertStringContainsString($snapshot['sha256'],$xlsx->getSheetByName('Identitas RKA')->getCell('B11')->getValue());
            $this->assertGreaterThan(0,array_sum(array_map(fn ($sheet)=>count($sheet->getChartCollection()),$xlsx->getAllSheets())));
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }

        // Opening the next draft never overwrites an already published book.
        $next=$factory->standard($cycle,$users['editor']->id);
        $this->assertNotSame($published->id,$next->id);
        $this->assertSame($published->template_id,$next->template_id);
        $this->assertSame($snapshot,$published->fresh()->snapshot);
        $this->assertNull($next->sections()->where('code','intro')->sole()->content);
        $this->assertSame(2,BookTemplate::where('organization_id',$org->id)->count());
        $newCycle=Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2038','year'=>2038,
            'starts_on'=>'2038-01-01','ends_on'=>'2038-12-31']);
        $new=$factory->standard($newCycle,$users['editor']->id);
        $this->assertSame('Buku RKA 2038',$new->title);
        $this->assertSame($newCycle->id,$new->cycle_id);
        $this->assertSame($published->template_id,$new->template_id);
        $newCycle->update(['settings'=>$cycle->fresh()->settings]);
        $empty=app(\App\Services\RkaPlatform\PlanningBookDraft::class)->capture($new,$users['editor']->id);
        $emptySummary=$summaryService->executiveSummary($empty);
        $this->assertSame(['Pendapatan anggaran',''],$emptySummary['rows'][0]);
        $this->assertSame('Belum ada rincian anggaran; nominal tidak ditampilkan.',$emptySummary['coverage'][0]);
        $this->assertArrayNotHasKey('publication_record',$empty);
        $cycle->update(['status'=>'closed']);
        $this->invalid(fn()=>$factory->standard($cycle,$users['editor']->id));
        Livewire::actingAs($users['publisher'])->test(RkaPlatformWorkspace::class)
            ->assertDontSee('Buka atau buat draf standar')->call('createStandardPlanningBook')->assertForbidden();
    }


    public function test_verified_unit_narratives_are_assembled_once_from_scoped_sources_and_frozen(): void
    {
        $f=$this->fixture(true,true);
        extract($f);
        $contribution=app(\App\Services\RkaPlatform\ContributionService::class);
        $source=app(PlanningBookReport::class);
        $question=\App\Models\RkaPlatform\Question::create(['organization_id'=>$org->id,'code'=>'PROGRAM',
            'prompt'=>'Program dan sasaran unit','evidence_policy'=>[]]);
        $secondUnit=Unit::create(['organization_id'=>$org->id,'code'=>'B','name'=>'Unit A']);
        $instance=fn ($unitId,$c=null,$q=null)=>\App\Models\RkaPlatform\QuestionInstance::create([
            'organization_id'=>$org->id,'cycle_id'=>($c ?? $cycle)->id,'question_id'=>($q ?? $question)->id,'unit_id'=>$unitId,
            'owner_user_id'=>$users['owner']->id,'reviewer_user_id'=>$users['reviewer']->id,
            'prompt_snapshot'=>'Pertanyaan beku: program dan sasaran.',
        ]);
        $createAnswer=fn ($i)=>$contribution->submitAnswer($i,$users['owner']->id,'RAW PRIVATE ANSWER',0);
        $createSynthesis=fn ($i,$a,$text)=>$contribution->synthesize($i,$users['owner']->id,$text,[$a->id]);
        $first=$instance($unit->id);
        $answer=$createAnswer($first);
        $old=$createSynthesis($first,$answer,'OLD NARRATIVE NOT USED');
        $body="Program literasi dan numerasi.\n=1+2 bukan formula.\n".str_repeat("Kegiatan belajar yang terukur dan terencana. ",85)."\nAkhir narasi terverifikasi.";
        $current=$createSynthesis($first,$answer,$body);
        $pending=$createSynthesis($first,$answer,'PENDING PRIVATE NARRATIVE');
        $contribution->verify($current,$users['reviewer']->id);
        // Simulate a retained older verified record; latest verified is authoritative.
        $old->update(['status'=>'verified','verified_by'=>$users['reviewer']->id,'verified_at'=>now()->subDay()]);
        $second=$instance($secondUnit->id);
        $secondAnswer=$createAnswer($second);
        $secondSynthesis=$createSynthesis($second,$secondAnswer,'Program unit kedua terverifikasi.');
        $unassigned=$instance(null);
        $unassignedAnswer=$createAnswer($unassigned);
        $unassignedSynthesis=$createSynthesis($unassigned,$unassignedAnswer,'Narasi tanpa unit terverifikasi.');
        $contribution->verify($unassignedSynthesis,$users['reviewer']->id);
        $bad=$instance($unit->id);
        $badAnswer=$createAnswer($bad);
        $badSynthesis=$createSynthesis($bad,$badAnswer,'INVALID SOURCE TEXT');
        $contribution->verify($badSynthesis,$users['reviewer']->id);
        $badSynthesis->update(['source_answer_ids'=>[$answer->id]]);
        $foreign=Organization::create(['name'=>'Foreign','slug'=>'foreign-narrative']);
        $foreignUnit=Unit::create(['organization_id'=>$foreign->id,'code'=>'F','name'=>'Foreign']);
        $foreignQuestion=\App\Models\RkaPlatform\Question::create(['organization_id'=>$foreign->id,'code'=>'PRIVATE','prompt'=>'FOREIGN QUESTION']);
        $foreignInstance=$instance($foreignUnit->id,$cycle,$foreignQuestion);
        // Cross-scope legacy data must not be rendered even if marked verified.
        $foreignAnswer=\App\Models\RkaPlatform\Answer::create(['organization_id'=>$org->id,'instance_id'=>$foreignInstance->id,
            'author_id'=>$users['owner']->id,'revision'=>1,'content'=>'FOREIGN RAW ANSWER']);
        \App\Models\RkaPlatform\Synthesis::create(['organization_id'=>$org->id,'instance_id'=>$foreignInstance->id,'version'=>1,
            'content'=>'FOREIGN VERIFIED TEXT','source_answer_ids'=>[$foreignAnswer->id],
            'author_id'=>$users['owner']->id,'verified_by'=>$users['reviewer']->id,'verified_at'=>now(),'status'=>'verified']);
        $foreignInstance->update(['status'=>'verified']);
        $otherCycle=Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2036','year'=>2036,'starts_on'=>'2036-01-01','ends_on'=>'2036-12-31']);
        $otherInstance=$instance($unit->id,$otherCycle);
        $otherAnswer=$createAnswer($otherInstance);
        $otherSynthesis=$createSynthesis($otherInstance,$otherAnswer,'OTHER CYCLE TEXT');
        $contribution->verify($otherSynthesis,$users['reviewer']->id);
        $question->update(['prompt'=>'Pertanyaan baru, jangan tampilkan.']);
        $initial=$source->capture($cycle);
        $report=$initial['verified_narratives'];
        $this->assertSame(['instances'=>5,'included'=>2,'unavailable'=>1,'invalid'=>2],$report['counts']);
        $this->assertSame([$unassignedSynthesis->id,$current->id],array_column($report['rows'],'synthesis_id'));
        $this->assertSame('Tanpa unit',$report['rows'][0]['unit']);
        $this->assertSame('A · Unit A (#'.$unit->id.')',$report['rows'][1]['unit']);
        $this->assertSame('Pertanyaan beku: program dan sasaran.',$report['rows'][1]['prompt']);
        $this->assertSame($body,$report['rows'][1]['content']);
        $this->assertCount(2,$initial['syntheses']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/',$report['rows'][1]['source_fingerprint']);
        $current->update(['verified_by'=>$users['finance']->id]);
        $this->assertNotSame($initial['planning_source_hash'],$source->capture($cycle)['planning_source_hash']);
        $current->update(['verified_by'=>$users['reviewer']->id]);
        foreach (['OLD NARRATIVE NOT USED','PENDING PRIVATE NARRATIVE','RAW PRIVATE ANSWER','INVALID SOURCE TEXT','FOREIGN VERIFIED TEXT','OTHER CYCLE TEXT','Pertanyaan baru, jangan tampilkan.'] as $needle)
            $this->assertStringNotContainsString($needle,json_encode($initial,JSON_UNESCAPED_UNICODE));
        $book=app(\App\Services\RkaPlatform\BookDraftFactory::class)->standard($cycle,$users['editor']->id);
        $svc=app(BookPublishingService::class);
        $svc->saveSection($book->sections()->where('code','intro')->sole(),$users['editor']->id,'Kebijakan penyusun.');
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        // New verification requires re-review; no additional approval stage is created.
        $contribution->verify($secondSynthesis,$users['reviewer']->id);
        $new=$source->capture($cycle);
        $this->assertSame(['instances'=>5,'included'=>3,'unavailable'=>0,'invalid'=>2],$new['verified_narratives']['counts']);
        $this->assertNotSame($initial['planning_source_hash'],$new['planning_source_hash']);
        $this->assertSame($initial['financial_report']['consolidated'],$new['financial_report']['consolidated']);
        config()->set('rka_platform.enable_official_publication',true);
        $this->invalid(fn()=>$svc->publish($book,$users['publisher']->id,$expected));
        $unitSection=$book->sections()->where('block_type','unit_budget')->sole();
        Livewire::actingAs($users['reviewer'])->test(RkaPlatformWorkspace::class)
            ->call('selectBook',$book->id)->call('selectSection',$unitSection->id)
            ->assertSee('Narasi unit terverifikasi (3)')->assertSee('Program unit kedua terverifikasi.')
            ->assertSee('Tinjau ulang')->assertDontSee('PENDING PRIVATE NARRATIVE');
        // A draft with conflict omits the conflicted narrative; strict source already blocks publication.
        $conflict=\App\Models\RkaPlatform\NarrativeConflict::create(['organization_id'=>$org->id,
            'instance_id'=>$first->id,'kind'=>'source','description'=>'Konflik uji','status'=>'open']);
        $draft=app(\App\Services\RkaPlatform\PlanningBookDraft::class)->capture($book,$users['editor']->id);
        $this->assertSame(2,$draft['verified_narratives']['counts']['included']);
        $this->assertNotContains($current->id,array_column($draft['verified_narratives']['rows'],'synthesis_id'));
        $this->invalid(fn()=>$source->capture($cycle));
        $conflict->update(['status'=>'resolved']);
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        $published=$svc->publish($book,$users['publisher']->id,$expected)->fresh();
        $frozen=$published->snapshot;
        $this->assertSame(3,$frozen['verified_narratives']['counts']['included']);
        $this->assertSame(5,$book->sections()->count());
        $pdf=$this->bytes($published,'pdf');
        $this->assertStringStartsWith('%PDF-',$pdf);
        if (getenv('RKA_EXPORT_QA')==='1') {
            $directory=base_path('.tools/export-qa');
            if (!is_dir($directory)) mkdir($directory,0775,true);
            file_put_contents($directory.'/verified-narratives.pdf',$pdf);
        }
        $path=tempnam(sys_get_temp_dir(),'verified-narratives-');
        try {
            file_put_contents($path,$this->bytes($published,'docx'));
            $zip=new \ZipArchive();
            $this->assertTrue($zip->open($path)===true);
            $xml=$zip->getFromName('word/document.xml');
            foreach (['Narasi unit terverifikasi','Akhir narasi terverifikasi.','Program unit kedua terverifikasi.',
                'Pertanyaan beku: program dan sasaran.','A · Unit A (#'.$unit->id.')','B · Unit A (#'.$secondUnit->id.')'] as $needle)
                $this->assertStringContainsString($needle,$xml);
            foreach (['OLD NARRATIVE NOT USED','PENDING PRIVATE NARRATIVE','RAW PRIVATE ANSWER','INVALID SOURCE TEXT','FOREIGN VERIFIED TEXT','OTHER CYCLE TEXT'] as $needle)
                $this->assertStringNotContainsString($needle,$xml);
            $this->assertTrue((new \DOMDocument())->loadXML($xml));
            $zip->close();
            file_put_contents($path,$this->bytes($published,'xlsx'));
            $xlsx=(new Xlsx())->load($path);
            $sheet=$xlsx->getSheetByName('Narasi Terverifikasi');
            $this->assertNotNull($sheet);
            $expectedRows=\App\Services\RkaPlatform\VerifiedBookNarratives::spreadsheetRows($frozen['verified_narratives']);
            $rejoined='';
            foreach ($expectedRows as $i=>$row) {
                foreach ($row as $j=>$value) $this->assertSame($value,(string)$sheet->getCell([$j+1,$i+2])->getValue());
                if ($row[0]==='A · Unit A (#'.$unit->id.')' && $row[2]==='Narasi') {
                    $rejoined.=$sheet->getCell('E'.($i+2))->getValue();
                    $this->assertSame('s',$sheet->getCell('E'.($i+2))->getDataType());
                }
            }
            $this->assertSame($body,$rejoined);
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }
        $legacy=$frozen;
        $legacy['reporting_schema_version']=12;
        $this->assertNull(\App\Services\RkaPlatform\VerifiedBookNarratives::report($legacy));
        // A later source change never rewrites the published book.
        $secondSynthesis->update(['content'=>'Changed live text']);
        $this->assertSame($frozen,$published->fresh()->snapshot);
        $this->assertStringNotContainsString('Changed live text',json_encode($published->fresh()->snapshot));
    }


    public function test_book_task_handoff_is_actionable_scoped_read_only_and_refreshes_stale_reviews(): void
    {
        $f=$this->fixture(true,true);
        extract($f);
        $factory=app(\App\Services\RkaPlatform\BookDraftFactory::class);
        $svc=app(BookPublishingService::class);
        $inbox=app(\App\Services\RkaPlatform\TaskInboxService::class);
        $tasks=fn ($role)=>collect($inbox->forCycle($org->id,$cycle->id,$users[$role]->id))
            ->filter(fn ($t)=>str_starts_with($t['key'],'book'))->keyBy('key');
        $book=$factory->standard($cycle,$users['editor']->id);
        $intro=$book->sections()->where('code','intro')->sole();
        $auto=$book->sections()->where('block_type','consolidated')->sole();
        $audit=DB::table('rka_audit_events')->count();
        $before=$book->sections()->get()->map->getAttributes()->all();
        $this->assertSame(['book-edit:'.$intro->id],$tasks('editor')->keys()->all());
        $this->assertCount(4,$tasks('reviewer'));
        $this->assertSame($book->title.' · '.$auto->title,$tasks('reviewer')->get('book:'.$auto->id)['detail']);
        $this->assertSame('book_section',$tasks('reviewer')->get('book:'.$auto->id)['action']);
        $this->assertCount(0,$tasks('publisher'));
        foreach (['unit_manager','finance'] as $role) $this->assertCount(0,$tasks($role));
        $this->assertSame($audit,DB::table('rka_audit_events')->count());
        $this->assertSame($before,$book->sections()->get()->map->getAttributes()->all());
        $foreign=Organization::create(['name'=>'Foreign','slug'=>'foreign-handoff']);
        $foreignCycle=Cycle::create(['organization_id'=>$foreign->id,'name'=>'Other','year'=>2037,'starts_on'=>'2037-01-01','ends_on'=>'2037-12-31']);
        $foreignOwner=User::factory()->create();
        Membership::create(['organization_id'=>$foreign->id,'user_id'=>$foreignOwner->id,'roles'=>['owner'],'active'=>true]);
        $foreignBook=$factory->standard($foreignCycle,$foreignOwner->id);
        $otherSection=$foreignBook->sections()->first();
        $editor=Livewire::actingAs($users['editor'])->test(RkaPlatformWorkspace::class)
            ->assertSee('Lengkapi narasi Buku RKA')
            ->call('focusBookSection',$intro->id)->assertSet('bookId',$book->id)
            ->assertSet('sectionId',$intro->id)->assertDispatched('rka-book-task-focused',id:'rka-book-section-'.$intro->id)
            ->set('sectionContent','Narasi kebijakan dari editor.')->call('saveSection')->assertHasNoErrors()
            ->assertDontSee('Lengkapi narasi Buku RKA');
        $this->assertCount(0,$tasks('editor'));
        $this->assertCount(5,$tasks('reviewer'));
        Livewire::actingAs($users['editor'])->test(RkaPlatformWorkspace::class)->call('focusBookSection',$otherSection->id)->assertNotFound();
        Livewire::actingAs($users['unit_manager'])->test(RkaPlatformWorkspace::class)->call('focusBookSection',$intro->id)->assertForbidden();
        Livewire::actingAs($users['reviewer'])->test(RkaPlatformWorkspace::class)
            ->call('focusBookSection',$auto->id)->assertSet('bookId',$book->id)
            ->assertSet('sectionId',$auto->id)->assertDispatched('rka-book-task-focused',id:'rka-book-section-'.$auto->id);
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        $this->assertCount(0,$tasks('reviewer'));
        $this->assertCount(0,$tasks('publisher'));
        config()->set('rka_platform.enable_official_publication',true);
        $this->assertSame(['book-publish:'.$book->id],$tasks('publisher')->keys()->all());
        Livewire::actingAs($users['publisher'])->test(RkaPlatformWorkspace::class)
            ->assertSee('Buka penerbitan')->call('focusBookPublication',$book->id)
            ->assertSet('bookId',$book->id)->assertDispatched('rka-book-task-focused',id:'rka-book-publication')
            ->assertSee('Terbitkan RKA Perencanaan');
        // Source change invalidates review automatically without any status mutation.
        $lines[2]->update(['period_amounts'=>['2037-02'=>'250.50']]);
        $this->assertCount(5,$tasks('reviewer'));
        $this->assertSame('Tinjau ulang bagian Buku RKA',$tasks('reviewer')->get('book:'.$auto->id)['title']);
        $this->assertCount(0,$tasks('publisher'));
        $this->assertSame(['approved'], $book->sections()->pluck('status')->unique()->values()->all());
        $this->invalid(fn()=>$svc->publish($book,$users['publisher']->id,$expected));
        // Blocked sources are not presented as actionable approvals.
        $draftLine=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
            'category'=>'COST','name'=>'Belum disetujui','amount'=>'1.00','created_by'=>$users['owner']->id]);
        $this->assertCount(0,$tasks('reviewer'));
        $this->assertCount(0,$tasks('publisher'));
        $draftLine->delete();
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        $this->assertCount(0,$tasks('reviewer'));
        $this->assertCount(1,$tasks('publisher'));
        // Penerbit cannot publish a book last edited by themselves.
        $intro->update(['last_edited_by'=>$users['owner']->id]);
        $this->assertCount(0,$tasks('owner'));
        $this->assertCount(1,$tasks('publisher'));
        $expected=$this->reviewAll($book,$cycle,$users['reviewer']->id);
        $svc->publish($book,$users['publisher']->id,$expected);
        foreach (['editor','reviewer','publisher'] as $role) $this->assertCount(0,$tasks($role));
        $this->assertSame('published',$book->fresh()->status);
    }

}
