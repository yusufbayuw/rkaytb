<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\RkaPlatform\{Organization, Membership, JournalBatch, JournalLine, Cycle};
use App\Filament\Pages\RkaPlatformWorkspace;
use App\Services\RkaPlatform\TaskInboxService;
use Livewire\Livewire;
use App\Services\RkaPlatform\JournalSpreadsheetImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use Illuminate\Validation\ValidationException;

class RkaPlatformJournalImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_duplicate_xlsx_file_is_idempotent_and_does_not_post_to_ledger(): void
    {
        $org = Organization::create(['name' => 'Test organization', 'slug' => 'testing-org']);
        $finance = User::factory()->create();
        Membership::create(['organization_id' => $org->id, 'user_id' => $finance->id, 'roles' => ['finance']]);
        $filePath = tempnam(sys_get_temp_dir(), 'rka-test-');
        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->fromArray([
            ['line_id','journal_no','date','account_code','debit','credit','posting_status','entry_kind'],
            ['line-1','J-1','2030-01-01','EXP-100',100.00,0.00,'posted','source_expense'],
        ]);
        (new Xlsx($sheet))->save($filePath);
        $sheet->disconnectWorksheets();
        try {
            $upload = new UploadedFile($filePath, 'test.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $service = app(JournalSpreadsheetImporter::class);
            $first = $service->import($org->id, $finance->id, $upload, 'finance-system');
            $second = $service->import($org->id, $finance->id, $upload, 'finance-system');
            $this->assertSame($first->id, $second->id);
            $this->assertSame('staged', $first->status);
            $this->assertSame(1, JournalLine::where('organization_id', $org->id)->count());
            $this->assertSame(1, $first->metadata['unbalanced_count']);
        } finally {
            @unlink($filePath);
        }
    }
    public function test_pending_journal_source_review_is_reachable_and_scoped_to_current_cycle(): void
    {
        $org = Organization::create(['name'=>'Source review','slug'=>'source-review']);
        $maker = User::factory()->create();
        $checker = User::factory()->create();
        $reader = User::factory()->create();
        foreach ([[$maker,'finance'],[$checker,'finance'],[$reader,'reviewer']] as [$user,$role]) {
            Membership::create(['organization_id'=>$org->id,'user_id'=>$user->id,'roles'=>[$role],'active'=>true]);
        }
        $cycle = Cycle::create(['organization_id'=>$org->id,'name'=>'Open','year'=>2035,
            'starts_on'=>'2035-01-01','ends_on'=>'2035-12-31']);
        $closed = Cycle::create(['organization_id'=>$org->id,'name'=>'Closed','year'=>2034,
            'starts_on'=>'2034-01-01','ends_on'=>'2034-12-31','status'=>'closed']);
        $batch = function (Organization $tenant, User $importer, string $key, array $dates, string $status = 'staged') {
            $record = JournalBatch::create(['organization_id'=>$tenant->id,'source'=>'ledger',
                'fingerprint'=>hash('sha256',$key),'row_count'=>count($dates),'status'=>$status,
                'imported_by'=>$importer->id,'metadata'=>['filename'=>$key.'.xlsx','unbalanced_count'=>1]]);
            foreach ($dates as $i=>$date) {
                JournalLine::create(['organization_id'=>$tenant->id,'batch_id'=>$record->id,'source'=>'ledger',
                    'external_line_id'=>$key.'-'.$i,'journal_no'=>$key,'posted_on'=>$date,
                    'account_code'=>'COST','debit'=>'100.00','credit'=>'0.00','posting_status'=>'posted']);
            }
            return $record;
        };
        $pending = $batch($org,$maker,'old-pending',['2035-12-31']);
        $own = $batch($org,$checker,'own',['2035-01-01']);
        $outside = $batch($org,$maker,'outside',['2033-12-31']);
        $mixed = $batch($org,$maker,'mixed',['2034-12-31','2035-01-01']);
        $other = Organization::create(['name'=>'Other tenant','slug'=>'other-source-tenant']);
        $foreign = $batch($other,$maker,'foreign',['2035-01-01']);
        for ($i=0;$i<13;$i++) $batch($org,$maker,'history-'.$i,['2033-01-01'],'verified');

        $inbox = app(TaskInboxService::class);
        $reviewTasks = fn ($user,$period) => collect($inbox->forCycle($org->id,$period->id,$user->id))
            ->where('action','review_journal_batch')->pluck('id')->values()->all();
        $this->assertSame([$pending->id],$reviewTasks($checker,$cycle));
        $this->assertSame([$own->id],$reviewTasks($maker,$cycle));
        $this->assertSame([],$reviewTasks($reader,$cycle));
        $this->assertSame([],$reviewTasks($checker,$closed));
        $this->assertSame([], $reviewTasks($checker, Cycle::create([
            'organization_id'=>$other->id,'name'=>'Foreign','year'=>2035,'starts_on'=>'2035-01-01','ends_on'=>'2035-12-31'
        ])));

        Livewire::actingAs($checker)->test(RkaPlatformWorkspace::class)
            ->assertSeeHtml('href="#rka-review_journal_batch-'.$pending->id.'"')
            ->assertSeeHtml('id="rka-review_journal_batch-'.$pending->id.'"')
            ->assertSee('old-pending.xlsx')
            ->assertSee('1 jurnal tidak seimbang dalam batch ini.')
            ->assertDontSeeHtml('href="#rka-review_journal_batch-'.$mixed->id.'"')
            ->assertDontSeeHtml('href="#rka-review_journal_batch-'.$foreign->id.'"')
            ->call('verifyJournalBatch',$pending->id)->assertHasNoErrors()
            ->assertDontSeeHtml('href="#rka-review_journal_batch-'.$pending->id.'"');
        $this->assertSame('verified',$pending->fresh()->status);
        $this->assertSame('staged',$own->fresh()->status);
        $this->assertSame('staged',$outside->fresh()->status);
        $this->assertSame('staged',$mixed->fresh()->status);
        $this->assertSame('staged',$foreign->fresh()->status);
        $this->assertSame([], $reviewTasks($checker,$cycle));
    }

    public function test_budget_summary_or_projection_is_not_a_journal_source(): void
    {
        $org = Organization::create(['name'=>'Summary check','slug'=>'summary-check']);
        $finance = User::factory()->create();
        Membership::create(['organization_id'=>$org->id,'user_id'=>$finance->id,'roles'=>['finance']]);
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ['No.','Komponen Biaya','RKA','Realisasi dan proyeksi'],
            [1,'Biaya operasional',100,90],
        ]);
        $path = tempnam(sys_get_temp_dir(),'rka-source-summary-');
        try {
            (new Xlsx($book))->save($path);
            $upload = new UploadedFile($path,'summary.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',null,true);
            try {
                app(JournalSpreadsheetImporter::class)->import($org->id,$finance->id,$upload,'ledger');
                $this->fail('Summary must not be imported as journal lines.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Kolom wajib belum dipetakan: line_id',$e->errors()['journalFile'][0]);
            }
            $this->assertSame(0,JournalBatch::count());
            $this->assertSame(0,JournalLine::count());
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_new_file_with_previously_imported_external_line_id_is_rejected(): void
    {
        $org = Organization::create(['name' => 'Other organization', 'slug' => 'other-organization']);
        $finance = User::factory()->create();
        Membership::create([
            'organization_id' => $org->id, 'user_id' => $finance->id, 'roles' => ['finance'],
        ]);
        $firstPath = tempnam(sys_get_temp_dir(), 'rka-import-');
        $secondPath = tempnam(sys_get_temp_dir(), 'rka-import-');
        $generate = function (string $path, string $amount): void {
            $book = new Spreadsheet();
            $book->getActiveSheet()->fromArray([
                ['line_id', 'journal_no', 'date', 'account_code', 'debit', 'credit'],
                ['external-001', 'J-2030', '2030-01-01', 'ACC-1', $amount, 0],
            ]);
            (new Xlsx($book))->save($path);
            $book->disconnectWorksheets();
        };
        try {
            $generate($firstPath, '100.00');
            $generate($secondPath, '200.00');
            $service = app(JournalSpreadsheetImporter::class);
            $first = new UploadedFile($firstPath, 'first.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $second = new UploadedFile($secondPath, 'second.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
            $service->import($org->id, $finance->id, $first, 'finance');
            try {
                $service->import($org->id, $finance->id, $second, 'finance');
                $this->fail('Previously imported line identity must not be duplicated.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
            $this->assertSame(1, JournalLine::where('organization_id', $org->id)->count());
        } finally {
            @unlink($firstPath);
            @unlink($secondPath);
        }
    }

}
