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

    private function fixture(bool $included = false): array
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
            'settings'=>['budget_profile'=>['income_categories'=>['REV','GRANT'],'expense_categories'=>['COST'],
                'excluded_income_categories'=>['GRANT'],'sharing_already_in_expense'=>$included]]]);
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
        $this->assertSame(5,$s['reporting_schema_version']);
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
        $this->assertStringStartsWith('%PDF-',$this->bytes($book,'pdf'));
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
            $this->assertTrue((new \DOMDocument())->loadXML($xml));
            $zip->close();
            file_put_contents($path,$this->bytes($book,'xlsx'));
            $xlsx = (new Xlsx())->load($path);
            $this->assertNotNull($xlsx->getSheetByName('Identitas RKA'));
            $this->assertNull($xlsx->getSheetByName('Anggaran dan Realisasi'));
            $this->assertNull($xlsx->getSheetByName('Rekonsiliasi'));
            $this->assertNotNull($xlsx->getSheetByName('Rincian Anggaran'));
            $this->assertEquals(799.25,$xlsx->getSheetByName('Anggaran per Unit')->getCell('E2')->getValue());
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

}
