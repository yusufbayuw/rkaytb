<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaPlatformWorkspace;
use App\Models\User;
use App\Models\RkaPlatform\{
    Organization, Membership, Unit, Cycle, BudgetLine, SharedPool,
    JournalBatch, JournalLine, ApprovalPolicy, ApprovalRequest, Book, BookTemplate, BookSection
};
use App\Services\RkaPlatform\{FinancialReconciliationService, FinancialClosingService, BookPublishingService};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RkaPlatformAccountingCloseTest extends TestCase
{
    use RefreshDatabase;

    private function actor(int $org, array $roles, ?int $unitId = null): User
    {
        $user = User::factory()->create();
        Membership::create([
            'organization_id' => $org, 'user_id' => $user->id,
            'roles' => $roles, 'unit_id' => $unitId, 'active' => true,
        ]);
        return $user;
    }

    private function fixture(bool $balancedInternal = true): array
    {
        $org = Organization::create(['name' => 'Sample Cooperative', 'slug' => 'sample-cooperative']);
        $a = Unit::create(['organization_id' => $org->id, 'code' => 'A', 'name' => 'Unit A']);
        $b = Unit::create(['organization_id' => $org->id, 'code' => 'B', 'name' => 'Unit B']);
        $cycle = Cycle::create([
            'organization_id' => $org->id, 'name' => 'Planning Year', 'year' => 2035,
            'starts_on' => '2035-01-01', 'ends_on' => '2035-12-31',
            'settings' => ['kpi_profile' => [
                'income_categories' => ['REV'], 'expense_categories' => ['COST'],
                'sharing_already_in_expense' => false,
            ]],
        ]);
        $author = $this->actor($org->id, ['finance']);
        $checker = $this->actor($org->id, ['finance']);
        $owner = $this->actor($org->id, ['owner']);
        $admin = $this->actor($org->id, ['admin']);
        $submitter = $this->actor($org->id, ['finance']);
        $approverOne = $this->actor($org->id, ['finance']);
        $approverTwo = $this->actor($org->id, ['owner']);
        BudgetLine::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $a->id, 'category' => 'REV', 'name' => 'Income',
            'amount' => '500.00', 'status' => 'approved',
        ]);
        BudgetLine::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $a->id, 'category' => 'COST', 'name' => 'Direct expense',
            'amount' => '200.00', 'status' => 'approved',
        ]);
        $pool = SharedPool::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'code' => 'POOL', 'name' => 'Central services',
            'amount' => '100.00', 'method' => 'equal', 'status' => 'approved',
            'allocations' => [(string)$b->id => '100.00'],
        ]);
        $batch = JournalBatch::create([
            'organization_id' => $org->id, 'source' => 'ledger',
            'fingerprint' => str_repeat('a', 64), 'row_count' => 6,
            'status' => 'verified', 'imported_by' => $author->id,
        ]);
        $source = [
            ['J1','CASH',500,0,$a->id,'source_expense',null],
            ['J1','REV_CODE',0,500,$a->id,'source_expense',null],
            ['J2','EXP_CODE',200,0,$a->id,'source_expense',null],
            ['J2','CASH',0,200,$a->id,'source_expense',null],
            ['J3','INT_EXP',$balancedInternal ? 100 : 80,0,$b->id,'internal_charge','CHG-1'],
            ['J3','INT_INC',0,100,$a->id,'internal_charge','CHG-1'],
        ];
        foreach ($source as $index => [$number,$account,$debit,$credit,$unit,$kind,$ref]) {
            JournalLine::create([
                'organization_id' => $org->id, 'batch_id' => $batch->id,
                'source' => 'ledger', 'external_line_id' => 'line-'.($index+1),
                'journal_no' => $number, 'posted_on' => '2035-04-01',
                'account_code' => $account, 'unit_id' => $unit,
                'debit' => $debit, 'credit' => $credit,
                'entry_kind' => $kind, 'posting_status' => 'posted',
                'related_reference' => $ref,
            ]);
        }
        $classifications = [
            'CASH' => 'non_pnl', 'REV_CODE' => 'income', 'EXP_CODE' => 'expense',
            'INT_EXP' => 'internal_expense', 'INT_INC' => 'internal_income',
        ];
        $recon = app(FinancialReconciliationService::class);
        foreach ($classifications as $account => $classification) {
            $mapping = $recon->createMapping($cycle, $author->id, 'ledger', $account, $classification);
            $recon->approveMapping($org->id, $mapping, $checker->id);
        }
        return compact('org','cycle','a','b','pool','batch','author','checker',
            'owner','admin','submitter','approverOne','approverTwo');
    }

    private function policies(array $data): void
    {
        $service = app(FinancialClosingService::class);
        $steps = [
            ['label' => 'Finance', 'roles' => ['finance']],
            ['label' => 'Governing board', 'roles' => ['owner']],
        ];
        $policy = $service->proposePolicy($data['org']->id, $data['owner']->id, 'cycle.close', $steps);
        $service->activatePolicy($policy, $data['admin']->id);
        $reopenPolicy = $service->proposePolicy($data['org']->id, $data['owner']->id, 'cycle.reopen', $steps, 'high');
        $service->activatePolicy($reopenPolicy, $data['admin']->id);
    }

    public function test_reconciliation_eliminates_only_paired_internal_charges_without_double_counting(): void
    {
        $data = $this->fixture();
        $cycle = $data['cycle'];
        $service = app(FinancialReconciliationService::class);
        $result = $service->calculate($cycle);
        $this->assertSame(0, $result['report']['blocker_count'], json_encode($result['report']['blockers']));
        $this->assertSame('600.00', $result['report']['consolidated']['gross_income']);
        $this->assertSame('300.00', $result['report']['consolidated']['gross_expense']);
        $this->assertSame('100.00', $result['report']['consolidated']['eliminated_internal_income']);
        $this->assertSame('100.00', $result['report']['consolidated']['eliminated_internal_expense']);
        $this->assertSame('500.00', $result['report']['consolidated']['income']);
        $this->assertSame('200.00', $result['report']['consolidated']['expense']);
        $this->assertSame('300.00', $result['report']['consolidated']['surplus']);
        $this->assertSame('-100.00', $result['report']['unit_managerial'][1]['plan_surplus']);
    }

    public function test_reconciliation_and_monev_include_both_cycle_boundary_dates(): void
    {
        $f = $this->fixture();
        $cycle = $f['cycle'];
        $recon = app(FinancialReconciliationService::class);
        JournalLine::where('batch_id',$f['batch']->id)->where('journal_no','J1')
            ->get()->each(fn ($line) => $line->update(['posted_on'=>'2035-01-01']));
        JournalLine::where('batch_id',$f['batch']->id)->where('journal_no','J2')
            ->get()->each(fn ($line) => $line->update(['posted_on'=>'2035-12-31']));
        $result = $recon->calculate($cycle, true);
        $this->assertSame(6,$result['report']['posted_line_count']);
        $this->assertSame('200.00',$result['report']['consolidated']['expense']);
        $this->assertSame(0,$result['report']['blocker_count']);
        $monitor = app(\App\Services\RkaPlatform\BudgetMonitoringService::class);
        $row = collect($monitor->view($cycle,$f['author']->id)['rows'])->firstWhere('unit',$f['a']->name);
        $this->assertSame('500.00',collect($row['months'])->firstWhere('month','2035-01')['income']);
        $this->assertSame('200.00',collect($row['months'])->firstWhere('month','2035-12')['expense']);

        foreach (['2034-12-31','2036-01-01'] as $i=>$date) {
            JournalLine::create(['organization_id'=>$f['org']->id,'batch_id'=>$f['batch']->id,
                'source'=>'ledger','external_line_id'=>'outside-'.$i,'journal_no'=>'outside-'.$i,
                'posted_on'=>$date,'account_code'=>'EXP_CODE','unit_id'=>$f['a']->id,
                'debit'=>'999.00','credit'=>'0.00','posting_status'=>'posted']);
        }
        $after = $recon->calculate($cycle,true);
        $this->assertSame($result['source_hash'],$after['source_hash']);
        $this->assertSame($result['report'],$after['report']);
        $run = $recon->prepare($cycle,$f['author']->id);
        $recon->verify($cycle,$run,$f['checker']->id);
        $this->assertSame('verified',$monitor->view($cycle,$f['author']->id)['status']);
    }

    public function test_workspace_only_offers_latest_reconciliation_to_an_independent_reviewer(): void
    {
        $f = $this->fixture();
        $service = app(FinancialReconciliationService::class);
        // The current author's inbox must not offer the other person's superseded draft.
        $olderId = $service->prepare($f['cycle'], $f['checker']->id);
        $latestId = $service->prepare($f['cycle'], $f['author']->id);
        $older = (array) DB::table('rka_reconciliation_runs')->where('id', $olderId)->first();
        $olderButton = 'wire:click="verifyReconciliation('.$olderId.')"';
        $latestButton = 'wire:click="verifyReconciliation('.$latestId.')"';

        Livewire::actingAs($f['author'])->test(RkaPlatformWorkspace::class)
            ->assertSee('Riwayat rekonsiliasi')
            ->assertSee('Versi 1 · draft · #'.$olderId)
            ->assertSee('Versi 2 · draft · #'.$latestId)
            ->assertDontSeeHtml($olderButton)->assertDontSeeHtml($latestButton);

        Livewire::actingAs($f['checker'])->test(RkaPlatformWorkspace::class)
            ->assertDontSeeHtml($olderButton)->assertSeeHtml($latestButton)
            ->call('verifyReconciliation', $latestId)
            ->assertSee('Versi 2 · verified · #'.$latestId)
            ->assertDontSeeHtml($olderButton)->assertDontSeeHtml($latestButton);

        $this->assertSame($older, (array) DB::table('rka_reconciliation_runs')->where('id', $olderId)->first());
        $this->assertDatabaseHas('rka_reconciliation_runs', [
            'id' => $latestId, 'status' => 'verified', 'verified_by' => $f['checker']->id,
        ]);
    }

    public function test_financial_tasks_link_to_actionable_records_for_each_role(): void
    {
        $f = $this->fixture();
        $cycle = $f['cycle'];
        $service = app(FinancialReconciliationService::class);
        $inbox = app(\App\Services\RkaPlatform\TaskInboxService::class);
        $tasks = fn ($actor) => collect($inbox->forCycle($f['org']->id, $cycle->id, $actor->id))->keyBy('key');
        $mapping = $service->createMapping($cycle, $f['author']->id, 'ledger', 'OLDER', 'non_pnl');
        for ($i = 0; $i < 31; $i++) {
            $service->createMapping($cycle, $f['checker']->id, 'ledger', 'OTHER-'.$i, 'non_pnl');
        }
        $this->assertSame('review_mapping', $tasks($f['checker'])['mapping:'.$mapping]['action']);
        $this->assertFalse($tasks($f['author'])->has('mapping:'.$mapping));
        Livewire::actingAs($f['checker'])->test(RkaPlatformWorkspace::class)
            ->assertSeeHtml('href="#rka-review_mapping-'.$mapping.'"')
            ->assertSeeHtml('id="rka-review_mapping-'.$mapping.'"')
            ->call('approveJournalMapping', $mapping)
            ->assertDontSeeHtml('href="#rka-review_mapping-'.$mapping.'"');
        $this->assertDatabaseHas('rka_journal_account_mappings', ['id'=>$mapping, 'active'=>true]);

        $run = $service->prepare($cycle, $f['author']->id);
        $this->assertSame('review_reconciliation', $tasks($f['checker'])['recon:'.$run]['action']);
        $this->assertFalse($tasks($f['author'])->has('recon:'.$run));
        Livewire::actingAs($f['checker'])->test(RkaPlatformWorkspace::class)
            ->assertSeeHtml('href="#rka-review_reconciliation-'.$run.'"')
            ->assertSeeHtml('id="rka-review_reconciliation-'.$run.'"')
            ->call('verifyReconciliation', $run)
            ->assertDontSeeHtml('href="#rka-review_reconciliation-'.$run.'"');

        // A decision-only reviewer has no finance panel; the task must still have a target.
        $reviewer = $this->actor($f['org']->id, ['reviewer']);
        $close = app(FinancialClosingService::class);
        $policy = $close->proposePolicy($f['org']->id, $f['owner']->id, 'cycle.close', [
            ['label'=>'Pemeriksaan', 'roles'=>['reviewer']],
            ['label'=>'Pengesahan', 'roles'=>['owner']],
        ]);
        $close->activatePolicy($policy, $f['admin']->id);
        $request = $close->request($cycle, $f['submitter']->id, 'cycle.close', 'Keputusan closing siklus pengujian');
        $this->assertFalse($tasks($f['submitter'])->has('approval:'.$request->id));
        $this->assertFalse($tasks($f['owner'])->has('approval:'.$request->id));
        $this->assertTrue($tasks($reviewer)->has('approval:'.$request->id));
        $this->assertSame('Pemeriksaan', $request->currentStepLabel());
        $invalidLabel = clone $request;
        $steps = $invalidLabel->steps_snapshot;
        $steps['steps'][0]['label'] = ['legacy' => true];
        $invalidLabel->steps_snapshot = $steps;
        $this->assertSame('Tahap 1', $invalidLabel->currentStepLabel());
        Livewire::actingAs($reviewer)->test(RkaPlatformWorkspace::class)
            ->assertSeeHtml('href="#rka-approval-'.$request->id.'"')
            ->assertSeeHtml('id="rka-approval-'.$request->id.'"')
            ->assertDontSeeHtml('id="rka-finance-workflow"')
            ->assertDontSeeHtml('wire:model="cycleApprovalReason"')
            ->call('decideCycleApproval', $request->id, true)
            ->assertDontSeeHtml('href="#rka-approval-'.$request->id.'"');
        $this->assertTrue($tasks($f['owner'])->has('approval:'.$request->id));
        Livewire::actingAs($f['owner'])->test(RkaPlatformWorkspace::class)
            ->assertSeeHtml('href="#rka-approval-'.$request->id.'"')
            ->call('decideCycleApproval', $request->id, true)
            ->assertDontSee('Tahap 3');
        $this->assertSame('closed', $cycle->fresh()->status);
        $this->assertFalse($tasks($f['author'])->contains(fn ($task) => $task['action'] === 'review_mapping'));
        Livewire::actingAs($f['author'])->test(RkaPlatformWorkspace::class)
            ->assertDontSeeHtml('wire:submit.prevent="draftJournalMapping"')
            ->assertDontSeeHtml('wire:click="approveJournalMapping(');
    }

    public function test_legacy_and_current_budget_profiles_preserve_financial_totals(): void
    {
        $data = $this->fixture();
        $cycle = $data['cycle']->fresh();
        $service = app(FinancialReconciliationService::class);
        $settings = $cycle->settings;
        $before = $service->calculate($cycle);
        $this->assertSame(0, $before['report']['blocker_count']);
        $this->assertSame($settings, $cycle->fresh()->settings);
        $this->assertSame($before['source_hash'], $service->calculate($cycle->fresh())['source_hash']);

        $cycle->update(['settings' => ['budget_profile' => $settings['kpi_profile']]]);
        $after = $service->calculate($cycle->fresh());
        $this->assertSame($before['report']['consolidated'], $after['report']['consolidated']);
        $this->assertSame($before['report']['unit_managerial'], $after['report']['unit_managerial']);
        $this->assertSame($before['report']['blocker_count'], $after['report']['blocker_count']);
        $this->assertNotSame($before['source_hash'], $after['source_hash']);
    }

    public function test_closing_requires_fresh_independent_reconciliation_and_two_approvers(): void
    {
        $f = $this->fixture();
        $recon = app(FinancialReconciliationService::class);
        $run = $recon->prepare($f['cycle'], $f['author']->id);
        try {
            $recon->verify($f['cycle'], $run, $f['author']->id);
            $this->fail('Self approval must be rejected.');
        } catch (AuthorizationException $expected) {
            $this->assertNotEmpty($expected->getMessage());
        }
        $recon->verify($f['cycle'], $run, $f['checker']->id);
        $this->policies($f);
        $close = app(FinancialClosingService::class);
        $line = BudgetLine::where('cycle_id', $f['cycle']->id)->where('category', 'COST')->firstOrFail();
        $changes = [['id' => (string) $line->id, 'amount' => '210.00']];
        $preview = app(\App\Services\RkaPlatform\BudgetChangePreview::class)->preview(
            $f['cycle'], $f['author']->id, $f['a']->id, $changes);
        $revisions = app(\App\Services\RkaPlatform\BudgetRevisionService::class);
        $pending = $revisions->submit($f['cycle'], $f['author']->id, $f['a']->id, $changes, $preview, 'Revisi sebelum closing');
        try {
            $close->request($f['cycle'], $f['submitter']->id, 'cycle.close', 'Monthly and yearly closing approved for review');
            $this->fail('A pending budget revision must block closing.');
        } catch (ValidationException $expected) {
            $this->assertStringContainsString('Selesaikan revisi anggaran', $expected->getMessage());
        }
        $revisions->decide($f['cycle'], $pending->id, $f['author']->id, 'cancelled');
        $req = $close->request($f['cycle'], $f['submitter']->id, 'cycle.close', 'Monthly and yearly closing approved for review');
        try {
            $revisions->submit($f['cycle'], $f['author']->id, $f['a']->id, $changes, $preview, 'Revisi ketika closing pending');
            $this->fail('A pending closing must block a new revision.');
        } catch (ValidationException $expected) {
            $this->assertStringContainsString('Selesaikan pengajuan closing', $expected->getMessage());
        }
        $close->decide($req, $f['approverOne']->id, true);
        $this->assertSame('pending', $req->fresh()->status);
        $this->assertSame('draft', $f['cycle']->fresh()->status);
        try {
            $close->decide($req, $f['approverOne']->id, true);
            $this->fail('The same reviewer cannot approve twice.');
        } catch (AuthorizationException $expected) {
            $this->assertNotEmpty($expected->getMessage());
        }
        $close->decide($req, $f['approverTwo']->id, true);
        $this->assertSame('approved', $req->fresh()->status);
        $this->assertSame('closed', $f['cycle']->fresh()->status);
        $this->assertSame(1, DB::table('rka_cycle_closings')->where('cycle_id', $f['cycle']->id)->count());
        $snapshot = DB::table('rka_cycle_closings')->where('cycle_id', $f['cycle']->id)->first();
        $this->assertSame('300.00', json_decode($snapshot->report, true)['consolidated']['surplus']);
    }

    public function test_unbalanced_or_unpaired_journals_block_signoff(): void
    {
        $f = $this->fixture(false);
        $service = app(FinancialReconciliationService::class);
        $result = $service->calculate($f['cycle']);
        $codes = array_column($result['report']['blockers'], 'code');
        $this->assertContains('UNBALANCED_JOURNAL', $codes);
        $this->assertContains('INTERNAL_TRANSFER_MISMATCH', $codes);
        $run = $service->prepare($f['cycle'], $f['author']->id);
        $this->expectException(ValidationException::class);
        $service->verify($f['cycle'], $run, $f['checker']->id);
    }

    public function test_reopening_keeps_previous_snapshot_immutable(): void
    {
        $f = $this->fixture();
        $recon = app(FinancialReconciliationService::class);
        $run = $recon->prepare($f['cycle'], $f['author']->id);
        $recon->verify($f['cycle'], $run, $f['checker']->id);
        $this->policies($f);
        $close = app(FinancialClosingService::class);
        $req = $close->request($f['cycle'], $f['submitter']->id, 'cycle.close', 'Close for the fiscal year');
        $close->decide($req, $f['approverOne']->id, true);
        $close->decide($req, $f['approverTwo']->id, true);
        $original = DB::table('rka_cycle_closings')->first();
        $reopenReq = $close->request($f['cycle']->fresh(), $f['owner']->id,
            'cycle.reopen', 'Documented correction of old budget after closing');
        $close->decide($reopenReq, $f['approverOne']->id, true);
        $close->decide($reopenReq, $f['approverTwo']->id, true);
        $this->assertSame('draft', $f['cycle']->fresh()->status);
        $this->assertSame($original->report_hash, DB::table('rka_cycle_closings')->first()->report_hash);
        $this->assertSame(1, DB::table('rka_cycle_closings')->count());
    }
    public function test_book_publication_is_bound_to_verified_close_and_automatic_blocks(): void
    {
        $f = $this->fixture();
        $recon = app(FinancialReconciliationService::class);
        $run = $recon->prepare($f['cycle'], $f['author']->id);
        $recon->verify($f['cycle'], $run, $f['checker']->id);
        $this->policies($f);
        $closer = app(FinancialClosingService::class);
        $req = $closer->request($f['cycle'], $f['submitter']->id, 'cycle.close',
            'Final finance and budget verification before book publication');
        $closer->decide($req, $f['approverOne']->id, true);
        $closer->decide($req, $f['approverTwo']->id, true);

        $template = BookTemplate::create([
            'organization_id' => $f['org']->id, 'name' => 'Flexible plan',
            'sections' => [
                ['code' => 'intro', 'title' => 'Overview', 'required' => true, 'block_type' => 'narrative'],
                ['code' => 'statement', 'title' => 'Consolidated Budget', 'required' => true, 'block_type' => 'consolidated'],
                ['code' => 'kpi', 'title' => 'Unit KPI', 'required' => true, 'block_type' => 'unit_kpi'],
            ],
        ]);
        $book = Book::create([
            'organization_id' => $f['org']->id, 'cycle_id' => $f['cycle']->id,
            'template_id' => $template->id, 'title' => 'Example annual plan',
        ]);
        $intro = BookSection::create([
            'book_id' => $book->id, 'code' => 'intro', 'title' => 'Overview',
            'block_type' => 'narrative', 'required' => true, 'status' => 'draft', 'position' => 0,
        ]);
        $statement = BookSection::create([
            'book_id' => $book->id, 'code' => 'statement', 'title' => 'Consolidated Budget',
            'block_type' => 'consolidated', 'required' => true, 'status' => 'review', 'position' => 1,
        ]);
        $kpi = BookSection::create([
            'book_id' => $book->id, 'code' => 'kpi', 'title' => 'Unit KPI',
            'block_type' => 'unit_kpi', 'required' => true, 'status' => 'review', 'position' => 2,
        ]);
        config()->set('rka_platform.enable_official_publication', true);
        $publisher = app(BookPublishingService::class);
        $publisher->saveSection($intro, $f['admin']->id, 'The 2035 financial plan.');
        $publisher->approveSection($intro->fresh(), $f['owner']->id);
        $publisher->approveSection($statement, $f['owner']->id);
        $publisher->approveSection($kpi, $f['owner']->id);
        $published = $publisher->publish($book, $f['owner']->id);
        $snapshot = $published->snapshot;
        $this->assertSame('published', $published->status);
        $this->assertSame('300.00', $snapshot['financial_report']['consolidated']['surplus']);
        $this->assertSame('consolidated', $snapshot['sections'][1]['block_type']);
        $this->assertSame('unit_budget', $snapshot['sections'][2]['block_type']);
        $this->assertSame(4, $snapshot['reporting_schema_version']);
        $this->assertSame($f['org']->name, $snapshot['organization_name']);
        $this->assertSame($f['cycle']->name, $snapshot['cycle_name']);
        $this->assertSame('unit_kpi', $kpi->fresh()->block_type);
        $this->assertNotEmpty($snapshot['closing']['source_hash']);
        $this->assertSame($f['org']->fresh()->currency, $snapshot['currency']);
        $this->assertNotEmpty($snapshot['sha256']);
    }

    public function test_high_risk_policy_requires_fresh_reconciliation_after_risk_change(): void
    {
        $f = $this->fixture();
        $reconciliation = app(FinancialReconciliationService::class);
        $firstRun = $reconciliation->prepare($f['cycle'], $f['author']->id);
        $reconciliation->verify($f['cycle'], $firstRun, $f['checker']->id);

        $f['cycle']->update(['settings' => array_merge($f['cycle']->settings ?? [], [
            'close_risk' => 'high',
        ])]);
        $closing = app(FinancialClosingService::class);
        $steps = [['label' => 'Finance', 'roles' => ['finance']],
            ['label' => 'Owner', 'roles' => ['owner']]];
        $policy = $closing->proposePolicy($f['org']->id, $f['owner']->id,
            'cycle.close', $steps, 'high');
        $closing->activatePolicy($policy, $f['admin']->id);
        try {
            $closing->request($f['cycle'], $f['submitter']->id, 'cycle.close',
                'Period closing after the budget risk profile has changed.');
            $this->fail('A stale reconciliation must not be accepted after a risk change.');
        } catch (ValidationException $expected) {
            $this->assertNotEmpty($expected->errors());
        }

        $latest = $reconciliation->prepare($f['cycle']->fresh(), $f['author']->id);
        $reconciliation->verify($f['cycle']->fresh(), $latest, $f['checker']->id);
        $request = $closing->request($f['cycle']->fresh(), $f['submitter']->id,
            'cycle.close', 'Period closing after a freshly verified high-risk reconciliation');
        $this->assertSame('high', $request->risk);
        $this->assertSame('pending', $request->status);
        $this->assertSame($policy->id, $request->steps_snapshot['policy_id']);
    }


    public function test_full_finance_to_published_book_flow_uses_one_frozen_source_for_all_exports(): void
    {
        $f = $this->fixture();
        $unitManager = $this->actor($f['org']->id, ['unit_manager'], $f['a']->id);
        Livewire::actingAs($unitManager)->test(RkaPlatformWorkspace::class)
            ->set('lineName', 'Kegiatan fixture')->set('lineCategory', 'COST')
            ->set('lineAccountCode', '0042')->set('lineGroup', 'Program')->set('lineSubgroup', 'Kegiatan')
            ->set('lineCalculationMode', 'quantity_price')->set('lineMeasure', 'paket')
            ->set('lineQuantity', '7')->set('lineUnitPrice', '1.25')
            ->assertSee('8,75')->set('linePeriods', ['2035-01' => '5.00', '2035-02' => '3.75'])
            ->call('addBudget')->assertHasNoErrors();
        $detailLine = BudgetLine::where('name', 'Kegiatan fixture')->sole();
        $this->assertSame('8.75', $detailLine->amount);
        $this->assertSame($f['a']->id, $detailLine->unit_id);
        $this->assertSame('draft', $detailLine->status);
        app(\App\Services\RkaPlatform\FinancialApprovalService::class)->approveBudget($detailLine, $f['checker']->id);
        $recon = app(FinancialReconciliationService::class);
        $run = $recon->prepare($f['cycle'], $f['author']->id);
        $recon->verify($f['cycle'], $run, $f['checker']->id);
        $this->policies($f);

        $closing = app(FinancialClosingService::class);
        $request = $closing->request($f['cycle'], $f['submitter']->id,
            'cycle.close', 'Reconciled and independently validated for official annual publication.');
        $closing->decide($request, $f['approverOne']->id, true);
        $closing->decide($request, $f['approverTwo']->id, true);
        $this->assertSame('closed',$f['cycle']->fresh()->status);

        $template = BookTemplate::create([
            'organization_id'=>$f['org']->id,'name'=>'Generic book template',
            'sections'=>[
                ['code'=>'story','title'=>'Strategy','required'=>true,'block_type'=>'narrative'],
                ['code'=>'finance','title'=>'Financial Statement','required'=>true,'block_type'=>'consolidated'],
                ['code'=>'kpi','title'=>'Unit Performance','required'=>true,'block_type'=>'unit_kpi'],
            ],
        ]);
        $book = Book::create([
            'organization_id'=>$f['org']->id,'cycle_id'=>$f['cycle']->id,
            'template_id'=>$template->id,'title'=>'Generic Published Annual Budget',
        ]);
        $story=BookSection::create([
            'book_id'=>$book->id,'code'=>'story','title'=>'Strategy',
            'block_type'=>'narrative','required'=>true,'status'=>'draft','position'=>0,
        ]);
        $statement=BookSection::create([
            'book_id'=>$book->id,'code'=>'finance','title'=>'Financial Statement',
            'block_type'=>'consolidated','required'=>true,'status'=>'review','position'=>1,
        ]);
        $kpi=BookSection::create([
            'book_id'=>$book->id,'code'=>'kpi','title'=>'Unit Performance',
            'block_type'=>'unit_kpi','required'=>true,'status'=>'review','position'=>2,
        ]);
        $svc=app(BookPublishingService::class);
        $editorialReviewer=$this->actor($f['org']->id,['reviewer']);
        $svc->saveSection($story,$f['admin']->id,'Narrative reviewed against the closed accounts.');
        $svc->approveSection($story->fresh(),$editorialReviewer->id);
        $svc->approveSection($statement,$editorialReviewer->id);
        $svc->approveSection($kpi,$editorialReviewer->id);
        config()->set('rka_platform.enable_official_publication',true);
        $published=$svc->publish($book->fresh(),$f['owner']->id);
        $this->assertSame('published',$published->status);

        $snapshot=$published->snapshot;
        $actualClosing=DB::table('rka_cycle_closings')->where('cycle_id',$f['cycle']->id)->first();
        $this->assertSame($actualClosing->source_hash,$snapshot['closing']['source_hash']);
        $this->assertSame('300.00',$snapshot['financial_report']['consolidated']['surplus']);
        $this->assertSame('consolidated',$snapshot['sections'][1]['block_type']);
        $this->assertSame('208.75', $snapshot['financial_report']['unit_managerial'][0]['plan_expense']);
        $frozen = collect($snapshot['budgets'])->firstWhere('name', 'Kegiatan fixture');
        $this->assertSame('7.0000', $frozen['detail']['quantity']);
        $this->assertSame('1.2500', $frozen['detail']['unit_price']);
        $this->assertSame('0042', $frozen['account_code']);
        $this->assertSame('8.75', $frozen['amount']);
        $matrix = app(\App\Services\RkaPlatform\BudgetAppendix::class)->table($snapshot);
        $rows = collect($matrix['rows']);
        $leaf = $rows->first(fn ($row) => $row[6] === 'Kegiatan fixture');
        $this->assertSame('8.75', $leaf[10]);
        $this->assertSame('5.00', $leaf[13]);
        $this->assertSame('3.75', $leaf[14]);
        $this->assertSame('0.00', $leaf[15]);
        $this->assertSame('8.75', $rows->first(fn ($row) => $row[4] === 'Subtotal subkelompok')[10]);
        $category = $rows->first(fn ($row) => $row[1] === 'COST' && $row[4] === 'Subtotal kategori');
        $this->assertSame('208.75', $category[10]);
        $this->assertSame('Sebagian belum tersedia/valid', $category[12]);
        $this->assertSame('', $category[13]);
        $detailLine->update(['metadata' => null, 'amount' => '999.00']);
        $this->assertSame($matrix, app(\App\Services\RkaPlatform\BudgetAppendix::class)->table($published->fresh()->snapshot));

        $this->actingAs($f['owner']);
        foreach ([
            'pdf'=>'application/pdf',
            'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ] as $format=>$mime) {
            $this->get(route('rka-platform.books.download',[$published,$format]))
                ->assertOk()->assertHeader('Content-Type',$mime);
        }

        $response = app(\App\Services\RkaPlatform\BookExportService::class)->export($published, 'xlsx');
        $path = tempnam(sys_get_temp_dir(), 'rka-detail-');
        ob_start();
        $response->sendContent();
        file_put_contents($path, ob_get_clean());
        try {
            $spreadsheet = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
            $sheet = $spreadsheet->getSheetByName('Rincian Anggaran');
            $this->assertNotNull($sheet);
            $index = array_search($leaf, $matrix['rows'], true) + 2;
            $this->assertSame('0042', $sheet->getCell('F'.$index)->getValue());
            $this->assertEquals(7, $sheet->getCell('I'.$index)->getValue());
            $this->assertEquals(1.25, $sheet->getCell('J'.$index)->getValue());
            $this->assertEquals(8.75, $sheet->getCell('K'.$index)->getValue());
            $this->assertEquals(5, $sheet->getCell('N'.$index)->getValue());
            $spreadsheet->disconnectWorksheets();
        } finally {
            @unlink($path);
        }
        // Exports must not mutate or recompute the signed financial snapshot.
        $this->assertSame($snapshot['sha256'],$published->fresh()->snapshot['sha256']);
        $this->assertSame($actualClosing->report_hash,
            DB::table('rka_cycle_closings')->where('id',$actualClosing->id)->value('report_hash'));
    }

    public function test_financial_source_change_after_first_approval_blocks_final_closing(): void
    {
        $f=$this->fixture();
        $recon=app(FinancialReconciliationService::class);
        $run=$recon->prepare($f['cycle'],$f['author']->id);
        $recon->verify($f['cycle'],$run,$f['checker']->id);
        $this->policies($f);

        $closing=app(FinancialClosingService::class);
        $request=$closing->request($f['cycle'],$f['submitter']->id,
            'cycle.close','First approval completed before the source accounting change.');
        $closing->decide($request,$f['approverOne']->id,true);

        // Simulate a changed external accounting feed while approval is pending.
        $line=JournalLine::where('organization_id',$f['org']->id)
            ->where('account_code','EXP_CODE')->firstOrFail();
        $line->update(['debit'=>'300.00']);
        try {
            $closing->decide($request,$f['approverTwo']->id,true);
            $this->fail('Stale reconciliation must not support final closing.');
        } catch (ValidationException $expected) {
            $this->assertNotEmpty($expected->errors());
        }
        $this->assertSame('draft',$f['cycle']->fresh()->status);
        $this->assertSame(0,DB::table('rka_cycle_closings')->where('cycle_id',$f['cycle']->id)->count());

        $this->assertSame('pending', $request->fresh()->status);
        // A stale request must be rejectable through the existing independent decision.
        $reason = 'Sumber jurnal berubah, rekonsiliasi ulang sebelum closing.';
        foreach ([$f['submitter'], $f['approverOne'], $f['author']] as $notEligible) {
            try {
                $closing->decide($request, $notEligible->id, false, $reason);
                $this->fail('Only the independent current approver may reject.');
            } catch (AuthorizationException $expected) {
                $this->assertNotEmpty($expected->getMessage());
            }
        }
        Livewire::actingAs($f['approverTwo'])->test(RkaPlatformWorkspace::class)
            ->call('decideCycleApproval', $request->id, false)
            ->assertHasErrors(['approvalDecisionReason'])
            ->set('approvalDecisionReason', $reason)
            ->call('decideCycleApproval', $request->id, false)
            ->assertHasNoErrors()
            ->assertDontSeeHtml('href="#rka-approval-'.$request->id.'"');
        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertDatabaseHas('rka_approval_decisions', [
            'request_id'=>$request->id,'actor_id'=>$f['approverTwo']->id,
            'decision'=>'rejected','reason'=>$reason,
        ]);
        $this->assertSame('draft', $f['cycle']->fresh()->status);
        $this->assertSame(0, DB::table('rka_cycle_closings')->count());

        // Repair the source, independently verify a new run and resubmit from step one.
        $line->update(['debit'=>'200.00']);
        $newRun = $recon->prepare($f['cycle'], $f['author']->id);
        $recon->verify($f['cycle'], $newRun, $f['checker']->id);
        $next = $closing->request($f['cycle'], $f['submitter']->id, 'cycle.close', 'Ajukan ulang setelah koreksi sumber.');
        $this->assertNotSame($request->id, $next->id);
        $this->assertSame(0, $next->current_step);
        $this->assertSame(0, $next->decisions()->count());
        $closing->decide($next, $f['approverOne']->id, true);
        $closing->decide($next, $f['approverTwo']->id, true);
        $this->assertSame('closed', $f['cycle']->fresh()->status);
        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertSame(1, DB::table('rka_cycle_closings')->count());
    }


    public function test_monev_reuses_financial_source_excludes_unverified_batches_and_keeps_closing_snapshot(): void
    {
        $f = $this->fixture();
        $cycle = $f['cycle'];
        $recon = app(FinancialReconciliationService::class);
        $monitor = app(\App\Services\RkaPlatform\BudgetMonitoringService::class);
        $actor = $f['author']->id;
        $checker = $f['checker']->id;
        $plain = $recon->calculate($cycle);
        $projected = $recon->calculate($cycle, true);
        $this->assertSame($plain['source_hash'], $projected['source_hash']);
        $this->assertSame($plain['report'], $projected['report']);

        $staged = JournalBatch::create([
            'organization_id' => $f['org']->id, 'source' => 'ledger',
            'fingerprint' => str_repeat('b', 64), 'row_count' => 2,
            'status' => 'staged', 'imported_by' => $actor,
        ]);
        foreach ([[$f['batch'], '2035-05-03', 'J4', '25.00'], [$staged, '2035-06-01', 'J5', '40.00']] as [$batch, $date, $number, $amount]) {
            foreach ([['EXP_CODE', $amount, '0.00'], ['CASH', '0.00', $amount]] as [$account, $debit, $credit]) {
                JournalLine::create([
                    'organization_id' => $f['org']->id, 'batch_id' => $batch->id,
                    'source' => 'ledger', 'external_line_id' => $number.'-'.$account, 'journal_no' => $number,
                    'posted_on' => $date, 'account_code' => $account, 'unit_id' => $f['a']->id,
                    'debit' => $debit, 'credit' => $credit, 'entry_kind' => 'source_expense', 'posting_status' => 'posted',
                ]);
            }
        }
        $auditCount = DB::table('rka_audit_events')->count();
        $data = $monitor->view($cycle, $actor);
        $a = collect($data['rows'])->firstWhere('unit', $f['a']->name);
        $b = collect($data['rows'])->firstWhere('unit', $f['b']->name);
        $this->assertSame('preview', $data['status']);
        $this->assertGreaterThan(0, $data['blocker_count']);
        $this->assertSame('500.00', $a['plan_income']);
        $this->assertSame('600.00', $a['actual_income']);
        $this->assertSame('200.00', $a['plan_expense']);
        $this->assertSame('225.00', $a['actual_expense']);
        $this->assertSame('-25.00', $a['remaining']);
        $this->assertSame(['2035-04', '2035-05'], array_column($a['months'], 'month'));
        $this->assertSame('400.00', $a['months'][0]['balance']);
        $this->assertSame('25.00', $a['months'][1]['expense']);
        $this->assertSame('100.00', $b['plan_expense']);
        $this->assertSame('100.00', $b['actual_expense']);
        $this->assertSame('0.00', $b['remaining']);
        $this->assertNull(collect($data['rows'])->firstWhere('unit', 'Tanpa unit')['actual_expense']);
        $this->assertSame(0, DB::table('rka_reconciliation_runs')->count());
        $this->assertSame($auditCount, DB::table('rka_audit_events')->count());

        Livewire::actingAs($f['author'])->test(RkaPlatformWorkspace::class)
            ->assertSee('Lihat Monev anggaran')->assertSet('monevOpen', false)
            ->call('toggleMonev')->assertHasNoErrors()->assertSet('monevOpen', true)
            ->assertSee('Monitoring dan evaluasi anggaran')->assertSee('2035-05')
            ->assertSee('-25,00')->assertDontSeeHtml('>2035-06</th>')
            ->call('toggleMonev')->assertSet('monevOpen', false);
        $manager = $this->actor($f['org']->id, ['unit_manager'], $f['a']->id);
        Livewire::actingAs($manager)->test(RkaPlatformWorkspace::class)
            ->assertDontSee('Lihat Monev anggaran')->call('toggleMonev')->assertForbidden();
        try {
            $monitor->view($cycle, $manager->id);
            $this->fail('Monitoring cannot grant a new financial permission.');
        } catch (AuthorizationException $expected) {
            $this->assertNotEmpty($expected->getMessage());
        }

        $recon->verifyBatch($staged, $checker);
        $run = $recon->prepare($cycle, $actor);
        $recon->verify($cycle, $run, $checker);
        $verified = $monitor->view($cycle, $actor);
        $this->assertSame('verified', $verified['status']);
        $this->assertSame('265.00', collect($verified['rows'])->firstWhere('unit', $f['a']->name)['actual_expense']);
        $this->policies($f);
        $close = app(FinancialClosingService::class);
        $req = $close->request($cycle, $f['submitter']->id, 'cycle.close', 'Close after validated monitoring data');
        $close->decide($req, $f['approverOne']->id, true);
        $close->decide($req, $f['approverTwo']->id, true);
        $snapshot = (array) DB::table('rka_cycle_closings')->first();
        $closed = $monitor->view($cycle, $actor);
        $this->assertSame('closed', $closed['status']);
        $this->assertSame(['2035-04', '2035-05', '2035-06'], array_column($closed['rows'][0]['months'], 'month'));
        // Simulate an out-of-band edit to source data after closing.
        BudgetLine::where('cycle_id', $cycle->id)->where('category', 'COST')->update(['amount' => '999.00']);
        $stale = $monitor->view($cycle, $actor);
        $this->assertSame('closed', $stale['status']);
        $this->assertSame('200.00', $stale['rows'][0]['plan_expense']);
        $this->assertSame('265.00', $stale['rows'][0]['actual_expense']);
        $this->assertSame([], $stale['rows'][0]['months']);
        $this->assertStringContainsString('Sumber saat ini berubah', $stale['notice']);
        $this->assertSame($snapshot, (array) DB::table('rka_cycle_closings')->first());
    }


    public function test_monthly_plan_reuses_approved_budget_lines_and_never_invents_incomplete_targets(): void
    {
        $f = $this->fixture();
        $cycle = $f['cycle'];
        $actor = $f['author']->id;
        $expense = BudgetLine::where('cycle_id', $cycle->id)->where('category', 'COST')->firstOrFail();
        $expense->update(['period_amounts' => ['4' => '150.00', '5' => '50.00']]);
        BudgetLine::where('cycle_id', $cycle->id)->where('category', 'REV')->firstOrFail()->update(['period_amounts' => ['2035-04' => '500.00']]);
        $service = app(\App\Services\RkaPlatform\BudgetMonitoringService::class);
        $page = Livewire::actingAs($f['author'])->test(RkaPlatformWorkspace::class)
            ->set('lineName', 'Rencana kegiatan baru')->set('lineCategory', 'COST')
            ->set('lineUnitId', $f['a']->id)->set('lineAmount', '100.00')
            ->set('linePeriods', ['2035-04' => '99.00'])->call('addBudget')
            ->assertHasErrors('linePeriods');
        $this->assertDatabaseMissing('rka_budget_lines', ['name' => 'Rencana kegiatan baru']);
        $page->set('linePeriods', ['2035-04' => '70.00', '2035-05' => '30.00'])->call('addBudget')
            ->assertHasNoErrors()->assertSet('linePeriods', []);
        $draft = BudgetLine::where('name', 'Rencana kegiatan baru')->firstOrFail();
        $this->assertSame('draft', $draft->status);
        $this->assertCount(12, $draft->period_amounts);
        $this->assertSame('70.00', $draft->period_amounts['2035-04']);

        $data = $service->view($cycle, $actor);
        $a = collect($data['rows'])->firstWhere('unit', $f['a']->name);
        $b = collect($data['rows'])->firstWhere('unit', $f['b']->name);
        $april = collect($a['months'])->firstWhere('month', '2035-04');
        $may = collect($a['months'])->firstWhere('month', '2035-05');
        $this->assertSame('500.00', $april['plan_income']);
        $this->assertSame('150.00', $april['plan_expense']);
        $this->assertSame('200.00', $april['expense']);
        $this->assertSame('-50.00', $april['variance_expense']);
        $this->assertSame('Direct expense', $april['activities'][0]['name']);
        $this->assertSame('50.00', $may['plan_expense']);
        $this->assertNull($may['expense']);
        $this->assertNull($may['variance_expense']);
        $this->assertTrue($b['sharing_unscheduled']);
        $this->assertNull($b['months'][0]['plan_expense']);
        $this->assertSame(1, $april['activity_count']);

        app(\App\Services\RkaPlatform\FinancialApprovalService::class)->approveBudget($draft, $f['checker']->id);
        $a = collect($service->view($cycle, $actor)['rows'])->firstWhere('unit', $f['a']->name);
        $april = collect($a['months'])->firstWhere('month', '2035-04');
        $this->assertSame('220.00', $april['plan_expense']);
        $this->assertSame('20.00', $april['variance_expense']);
        $this->assertSame(2, $april['activity_count']);

        // A partial historical schedule must not be counted as a complete target.
        $expense->update(['period_amounts' => ['4' => '149.00']]);
        $a = collect($service->view($cycle, $actor)['rows'])->firstWhere('unit', $f['a']->name);
        $april = collect($a['months'])->firstWhere('month', '2035-04');
        $this->assertSame(1, $a['missing_period_lines']);
        $this->assertNull($april['plan_expense']);
        $this->assertNull($april['variance_expense']);
        $this->assertSame('500.00', $april['plan_income']);
        $this->assertSame(1, $april['activity_count']);

        $parser = \App\Services\RkaPlatform\BudgetPeriodPlan::class;
        $this->assertNull($parser::read($cycle, ['2036-01' => '100.00'], '100.00'));
        $this->assertNull($parser::read($cycle, ['4' => '50.00', '2035-04' => '50.00'], '100.00'));
        $this->assertNull($parser::read($cycle, ['4' => ''], '100.00'));
        $this->assertNull($parser::read($cycle, 'legacy-unknown', '100.00'));
        $cross = clone $cycle;
        $cross->ends_on = '2036-02-28';
        $this->assertNull($parser::read($cross, ['4' => '100.00'], '100.00'));
        $this->assertSame('100.00', $parser::normalize($cross, ['2036-01' => '100.00'], '100.00')['2036-01']);
    }


    public function test_investment_plan_is_excluded_from_profit_and_loss_monitoring_and_bad_mapping_blocks_closing(): void
    {
        extract($this->fixture());
        $profile=$cycle->settings['kpi_profile'];
        $profile['expense_categories'][]='CAPEX';
        $profile['investment_categories']=['CAPEX'];
        // Fixture setup only: actual application profile is locked after approval.
        $cycle->update(['settings'=>['kpi_profile'=>$profile]]);
        BudgetLine::where('cycle_id',$cycle->id)->where('category','COST')->update(['period_amounts'=>json_encode(['2035-04'=>'200.00'])]);
        BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$a->id,
            'category'=>'CAPEX','name'=>'New equipment','amount'=>'450.00','status'=>'approved','period_amounts'=>['2035-04'=>'450.00']]);
        $recon=app(FinancialReconciliationService::class);
        try {
            $recon->createMapping($cycle,$author->id,'ledger','BAD_ASSET','expense',null,null,null,'CAPEX');
            $this->fail('Investment must not map to P&L expense.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('mapping',$e->errors());
        }
        $mapping=$recon->createMapping($cycle,$author->id,'ledger','ASSET','non_pnl',null,null,null,'CAPEX');
        $recon->approveMapping($org->id,$mapping,$checker->id);
        foreach ([['ASSET','400.00','0.00'],['CASH','0.00','400.00']] as [$account,$debit,$credit]) {
            JournalLine::create(['organization_id'=>$org->id,'batch_id'=>$batch->id,'source'=>'ledger',
                'external_line_id'=>'INV-'.$account,'journal_no'=>'INV','posted_on'=>'2035-04-01',
                'account_code'=>$account,'unit_id'=>$a->id,'debit'=>$debit,'credit'=>$credit,
                'entry_kind'=>'source_expense','posting_status'=>'posted']);
        }
        $result=$recon->calculate($cycle,true);
        $this->assertSame(0,$result['report']['blocker_count'],json_encode($result['report']['blockers']));
        $this->assertSame('200.00',$result['report']['consolidated']['expense']);
        $row=$result['report']['unit_managerial'][0];
        $this->assertSame('200.00',$row['plan_expense']);
        $this->assertSame('450.00',$row['plan_investment']);
        $this->assertSame('650.00',$row['plan_total_spending']);
        $this->assertSame('300.00',$row['plan_surplus']);
        $this->assertSame('-150.00',$row['plan_balance_after_investment']);
        $this->assertSame('200.00',$result['monitoring']['plans'][0]['months']['2035-04']['expense']);
        $monitor=app(\App\Services\RkaPlatform\BudgetMonitoringService::class)->view($cycle,$author->id);
        $this->assertTrue($monitor['investment_separated']);
        $this->assertSame('200.00',$monitor['rows'][0]['plan_expense']);
        $this->assertSame('450.00',$monitor['rows'][0]['plan_investment']);
        $this->assertSame('200.00',$monitor['rows'][0]['actual_expense']);
        $this->assertSame('0.00',$monitor['rows'][0]['remaining']);
        $this->assertSame('200.00',collect($monitor['rows'][0]['months'])->firstWhere('month','2035-04')['plan_expense']);
        $this->assertArrayNotHasKey('actual_investment',$monitor['rows'][0]);
        Livewire::actingAs($author)->test(RkaPlatformWorkspace::class)->call('toggleMonev')->assertHasNoErrors()->assertSee('Pagu investasi');
        // Simulate an already-existing invalid active map (e.g. configuration set before first approval).
        DB::table('rka_journal_account_mappings')->where('id',$mapping)->update(['classification'=>'expense']);
        $invalid=$recon->calculate($cycle);
        $this->assertContains('INVESTMENT_PNL_MAPPING',array_column($invalid['report']['blockers'],'code'));
        $this->assertSame('200.00',$invalid['report']['consolidated']['expense']);
        DB::table('rka_journal_account_mappings')->where('id',$mapping)->update(['classification'=>'non_pnl']);
        $run=$recon->prepare($cycle,$author->id);
        $recon->verify($cycle,$run,$checker->id);
        $this->policies(compact('org','cycle','owner','admin'));
        $close=app(FinancialClosingService::class);
        $req=$close->request($cycle,$submitter->id,'cycle.close','Investment and operating budgets separated');
        $close->decide($req,$approverOne->id,true);
        $close->decide($req,$approverTwo->id,true);
        $this->assertSame('closed',$cycle->fresh()->status);
        $frozen=app(\App\Services\RkaPlatform\BudgetMonitoringService::class)->view($cycle,$author->id);
        $this->assertSame('closed',$frozen['status']);
        $this->assertSame('450.00',$frozen['rows'][0]['plan_investment']);
        $this->assertSame('200.00',$frozen['rows'][0]['actual_expense']);
        $closingReport=json_decode(DB::table('rka_cycle_closings')->where('cycle_id',$cycle->id)->value('report'),true);
        $table=app(\App\Services\RkaPlatform\BookAutoContentService::class)->catalogTables('unit_budget',[
            'financial_report'=>$closingReport,'reporting_schema_version'=>4,
        ])[0];
        $this->assertSame(['Unit A','450.00','650.00','-150.00'],$table['rows'][0]);
    }


    public function test_historical_actuals_require_a_valid_closed_period_and_use_distinct_managerial_basis(): void
    {
        $f=$this->fixture();
        extract($f);
        $profile=$cycle->settings['kpi_profile']+['investment_categories'=>[]];
        $cycle->update(['settings'=>['kpi_profile'=>$profile]]);
        $empty=Unit::create(['organization_id'=>$org->id,'code'=>'EMPTY','name'=>'Tidak ada kegiatan']);
        $budgetOnly=Unit::create(['organization_id'=>$org->id,'code'=>'PLAN','name'=>'Rencana saja']);
        BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$budgetOnly->id,
            'category'=>'COST','name'=>'Rencana tanpa jurnal','amount'=>'0.00','status'=>'approved']);
        $recon=app(FinancialReconciliationService::class);
        $run=$recon->prepare($cycle,$author->id);
        $recon->verify($cycle,$run,$checker->id);
        $this->policies($f);
        $service=app(FinancialClosingService::class);
        $request=$service->request($cycle,$submitter->id,'cycle.close','Historical verified actuals');
        $service->decide($request,$approverOne->id,true);
        $service->decide($request,$approverTwo->id,true);
        $next=Cycle::create(['organization_id'=>$org->id,'name'=>'Next planning','year'=>2036,
            'starts_on'=>'2036-01-01','ends_on'=>'2036-12-31','settings'=>['budget_profile'=>$profile]]);
        $budget=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$next->id,'unit_id'=>$a->id,
            'category'=>'REV','name'=>'Next income','amount'=>'700.00','created_by'=>$author->id]);
        app(\App\Services\RkaPlatform\FinancialApprovalService::class)->approveBudget($budget,$checker->id);
        $capture=app(\App\Services\RkaPlatform\PlanningBookReport::class);
        $plan=$capture->capture($next);
        $history=$plan['financial_report']['historical'];
        $this->assertArrayNotHasKey('history_year',$history);
        $this->assertSame([['Pendapatan','500.00'],['Beban','200.00'],['Surplus','300.00']],
            $history['history_actual']['rows']);
        $this->assertSame([
            ['Pendapatan','500.00','600.00','100.00','120.00'],
            ['Beban tanpa investasi','300.00','300.00','0.00','100.00'],
            ['Surplus sebelum investasi','200.00','300.00','100.00','150.00'],
        ],$history['history_attainment']['rows']);
        $unitActual=collect($history['history_actual_units']['rows']);
        $label='A · Unit A (#'.$a->id.')';
        $this->assertSame([$label,'Pendapatan','500.00','600.00','100.00','120.00'],
            $unitActual->first(fn($r)=>$r[0]===$label && $r[1]==='Pendapatan'));
        $labelB='B · Unit B (#'.$b->id.')';
        $this->assertSame([$labelB,'Beban','100.00','100.00','0.00','100.00'],
            $unitActual->first(fn($r)=>$r[0]===$labelB && $r[1]==='Beban'));
        $this->assertSame(['PLAN · Rencana saja (#'.$budgetOnly->id.')','Beban','0.00','','',''],
            $unitActual->first(fn($r)=>str_contains($r[0],'Rencana saja') && $r[1]==='Beban'));
        $this->assertFalse($unitActual->contains(fn ($r)=>str_contains($r[0],'Tidak ada kegiatan')));
        $this->assertSame('700.00',$plan['financial_report']['consolidated']['income']);
        $this->assertCount(1,$plan['financial_report']['historical_fingerprints']);
        $closing=DB::table('rka_cycle_closings')->where('cycle_id',$cycle->id)->first();
        $this->assertSame($closing->report_hash,$plan['financial_report']['historical_fingerprints'][0]['sha256']);

        // Verify real historic numbers reach the read-only draft export, not just the capture service.
        $template=BookTemplate::create(['organization_id'=>$org->id,'name'=>'Historical template','sections'=>[]]);
        $book=Book::create(['organization_id'=>$org->id,'cycle_id'=>$next->id,'template_id'=>$template->id,
            'title'=>'Historical draft','kind'=>'planning']);
        foreach (['consolidated','unit_budget'] as $position=>$type) {
            BookSection::create(['book_id'=>$book->id,'code'=>$type,'title'=>$type,'position'=>$position,
                'block_type'=>$type,'required'=>true,'status'=>'review']);
        }
        $path=tempnam(sys_get_temp_dir(),'historic-actual-');
        try {
            $stream=app(\App\Services\RkaPlatform\BookExportService::class)->exportDraft($book,$owner->id,'xlsx');
            ob_start();
            try { $stream->sendContent(); $bytes=(string)ob_get_contents(); }
            finally { ob_end_clean(); }
            file_put_contents($path,$bytes);
            $xlsx=(new \PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
            $this->assertSame(500.0,(float)$xlsx->getSheetByName('Realisasi Historis')->getCell('B2')->getValue());
            $this->assertSame(120.0,(float)$xlsx->getSheetByName('Capaian Historis')->getCell('E2')->getValue());
            $this->assertSame(150.0,(float)$xlsx->getSheetByName('Capaian Historis')->getCell('E4')->getValue());
            $this->assertSame(600.0,(float)$xlsx->getSheetByName('Realisasi per Unit')->getCell('D2')->getValue());
            $this->assertSame(120.0,(float)$xlsx->getSheetByName('Realisasi per Unit')->getCell('F2')->getValue());
            $xlsx->disconnectWorksheets();
        } finally { unlink($path); }
        $this->assertNull($book->fresh()->snapshot);

        // Detect a changed frozen hash without consulting or reconstructing the live journals.
        DB::table('rka_cycle_closings')->where('id',$closing->id)->update(['report_hash'=>str_repeat('0',64)]);
        $invalid=$capture->capture($next)['financial_report']['historical'];
        $this->assertArrayNotHasKey('history_actual',$invalid);
        $this->assertContains('Closing tidak dapat diverifikasi',array_column($invalid['history_sources']['rows'],3));
        DB::table('rka_cycle_closings')->where('id',$closing->id)->update(['report_hash'=>$closing->report_hash]);

        // Simulate the shape of a previously verified legacy closing: no stable unit identifiers.
        // Neither source is rewritten by the application; only this isolated test fixture is changed.
        $legacy=json_decode($closing->report,true);
        foreach ($legacy['unit_managerial'] as &$row) unset($row['unit_id'],$row['unit_code'],$row['plan_rows'],$row['pnl_rows']);
        unset($row);
        $legacyReport=json_encode($legacy,JSON_THROW_ON_ERROR);
        // MySQL reorders JSON keys; use the persisted representation exactly as closing does.
        DB::table('rka_reconciliation_runs')->where('id',$run)->update(['report'=>$legacyReport]);
        $storedLegacy=DB::table('rka_reconciliation_runs')->where('id',$run)->value('report');
        $legacyHash=hash('sha256',json_encode(json_decode($storedLegacy,true),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        DB::table('rka_cycle_closings')->where('id',$closing->id)->update(['report'=>$storedLegacy,'report_hash'=>$legacyHash]);
        $legacyHistory=$capture->capture($next)['financial_report']['historical'];
        $this->assertArrayHasKey('history_actual',$legacyHistory);
        $this->assertArrayNotHasKey('history_actual_units',$legacyHistory);
        $this->assertContains('Identitas unit atau rincian closing belum tersedia/terverifikasi',array_column($legacyHistory['history_sources']['rows'],3));
        DB::table('rka_reconciliation_runs')->where('id',$run)->update(['report'=>$closing->report]);
        DB::table('rka_cycle_closings')->where('id',$closing->id)->update(['report'=>$closing->report,'report_hash'=>$closing->report_hash]);

        // Opening the historic cycle, even with a retained snapshot, removes official actuals.
        $reopen=$service->request($cycle->fresh(),$owner->id,'cycle.reopen','Reopen for historical correction');
        $service->decide($reopen,$approverOne->id,true);
        $service->decide($reopen,$approverTwo->id,true);
        $after=$capture->capture($next);
        $this->assertArrayNotHasKey('history_actual',$after['financial_report']['historical']);
        $this->assertNotSame($plan['planning_source_hash'],$after['planning_source_hash']);
        $this->assertSame($closing->report_hash,DB::table('rka_cycle_closings')->where('id',$closing->id)->value('report_hash'));
        $this->assertSame('draft',$cycle->fresh()->status);
    }

}
