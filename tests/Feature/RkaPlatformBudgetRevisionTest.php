<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaPlatformWorkspace;
use App\Models\RkaPlatform\{BudgetLine, BudgetRevision, Cycle, Membership, Organization, Unit};
use App\Models\User;
use App\Services\RkaPlatform\{BudgetChangePreview, BudgetRevisionService, FinancialReconciliationService, TaskInboxService};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class RkaPlatformBudgetRevisionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::create(['name' => 'Revisi Uji', 'slug' => 'revisi-uji', 'currency' => 'IDR']);
        $cycle = Cycle::create(['organization_id' => $org->id, 'year' => 2036, 'name' => 'RKA 2036',
            'starts_on' => '2036-01-01', 'ends_on' => '2036-12-31',
            'settings' => ['budget_profile' => ['income_categories' => ['REV'], 'expense_categories' => ['COST'],
                'sharing_already_in_expense' => false]]]);
        $unit = Unit::create(['organization_id' => $org->id, 'code' => 'A', 'name' => 'Unit A']);
        $otherUnit = Unit::create(['organization_id' => $org->id, 'code' => 'B', 'name' => 'Unit B']);
        $maker = User::factory()->create();
        $checker = User::factory()->create();
        $guest = User::factory()->create();
        foreach ([[$maker, 'finance'], [$checker, 'finance'], [$guest, 'contributor']] as [$user, $role]) {
            Membership::create(['organization_id' => $org->id, 'user_id' => $user->id, 'roles' => [$role], 'active' => true]);
        }
        $line = BudgetLine::create(['organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $unit->id, 'category' => 'COST', 'name' => 'Operasional', 'amount' => '100.00',
            'status' => 'approved', 'created_by' => $maker->id, 'approved_by' => $checker->id]);
        $second = BudgetLine::create(['organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $unit->id, 'category' => 'COST', 'name' => 'Perlengkapan', 'amount' => '50.00', 'status' => 'approved']);
        $other = BudgetLine::create(['organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $otherUnit->id, 'category' => 'COST', 'name' => 'Unit lain', 'amount' => '50.00', 'status' => 'approved']);
        return compact('org','cycle','unit','maker','checker','guest','line','second','other');
    }

    private function denied(callable $action, string $exception = ValidationException::class): void
    {
        try {
            $action();
            $this->fail('Invalid revision action was accepted.');
        } catch (\Throwable $e) {
            $this->assertInstanceOf($exception, $e);
        }
    }

    public function test_workspace_revision_reuses_simulation_and_requires_independent_decision(): void
    {
        extract($this->fixture());
        $line->update(['metadata' => ['budget_detail' => ['quantity' => '2.0000', 'unit_price' => '50.0000', 'calculated_amount' => '100.00', 'group' => 'Kegiatan']]]);
        $recon = app(FinancialReconciliationService::class);
        $initialId = $recon->prepare($cycle, $maker->id);
        $initial = (array) DB::table('rka_reconciliation_runs')->find($initialId);
        $inputs = [['id' => (string) $line->id, 'amount' => '80.00'], ['id' => (string) $second->id, 'amount' => '70.00']];

        $page = Livewire::actingAs($maker)->test(RkaPlatformWorkspace::class)
            ->set('budgetSimulationUnit', (string) $unit->id)
            ->set('budgetSimulationLines', $inputs)
            ->call('simulateBudgetChanges')->assertHasNoErrors()
            ->assertSee('Ajukan revisi')
            ->set('budgetRevisionReason', 'Penyesuaian kebutuhan')
            ->call('submitBudgetRevision')->assertHasNoErrors()->assertSee('Menunggu keputusan');
        $revision = BudgetRevision::sole();
        $this->assertSame('pending', $revision->status);
        $this->assertSame('100.00', $line->fresh()->amount);
        $this->assertSame('50.00', $second->fresh()->amount);
        $this->assertSame($initial['source_hash'], $recon->calculate($cycle)['source_hash']);
        $page->call('decideBudgetRevision', $revision->id, 'approved')->assertForbidden();
        Livewire::actingAs($guest)->test(RkaPlatformWorkspace::class)->assertDontSee('Revisi anggaran (')
            ->call('decideBudgetRevision', $revision->id, 'approved')->assertForbidden();

        $tasks = app(TaskInboxService::class);
        $this->assertContains('budget-revision:'.$revision->id, array_column($tasks->forCycle($org->id, $cycle->id, $checker->id), 'key'));
        $this->assertNotContains('budget-revision:'.$revision->id, array_column($tasks->forCycle($org->id, $cycle->id, $maker->id), 'key'));

        Livewire::actingAs($checker)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetRevision', $revision->id)->assertHasNoErrors()
            ->call('decideBudgetRevision', $revision->id, 'approved')->assertHasNoErrors()
            ->assertSee('Diterapkan');
        $this->assertSame('80.00', $line->fresh()->amount);
        $effective = \App\Services\RkaPlatform\BudgetDetail::effective($line->fresh()->metadata, $line->fresh()->amount);
        $this->assertSame('Nominal revisi', $effective['calculation']);
        $this->assertSame('', $effective['quantity']);
        $this->assertSame('Kegiatan', $effective['group']);
        $this->assertSame('2.0000', $line->fresh()->metadata['budget_detail']['quantity']);
        $this->assertSame('70.00', $second->fresh()->amount);
        $this->assertSame('approved', $revision->fresh()->status);
        $this->assertSame($checker->id, $revision->fresh()->decided_by);
        $this->assertSame('100.00', $revision->fresh()->rows[0]['baseline']);
        $this->assertSame($initial, (array) DB::table('rka_reconciliation_runs')->find($initialId));
        $latest = DB::table('rka_reconciliation_runs')->where('cycle_id', $cycle->id)->latest('version')->first();
        $this->assertNotSame($initial['source_hash'], $latest->source_hash);
        $this->assertSame('draft', $latest->status);
        $this->assertDatabaseHas('rka_audit_events', ['subject_type' => 'budget_revision',
            'subject_id' => $revision->id, 'action' => 'budget_revision.approved']);
        $this->assertNotContains('budget-revision:'.$revision->id, array_column($tasks->forCycle($org->id, $cycle->id, $checker->id), 'key'));
    }

    public function test_revision_rejects_stale_or_invalid_requests_and_never_overwrites_closed_or_unplanned_schedule_changes(): void
    {
        extract($this->fixture());
        $service = app(BudgetRevisionService::class);
        $preview = app(BudgetChangePreview::class);
        $inputs = [['id' => (string) $line->id, 'amount' => '110.00']];
        $expected = fn ($data) => $preview->preview($cycle, $maker->id, $unit->id, $data);
        $submit = fn ($data, $result) => $service->submit($cycle, $maker->id, $unit->id, $data, $result, 'Alasan pengujian');
        $this->denied(fn () => $submit($inputs, []));
        $this->denied(fn () => $submit([['id' => (string) $other->id, 'amount' => '1']], $expected($inputs)));
        $this->denied(fn () => $submit([['id' => (string) $line->id, 'amount' => '100']], $expected([['id' => (string) $line->id, 'amount' => '100']])));
        $line->update(['period_amounts' => ['1' => '100.00']]);
        $this->denied(fn () => $submit($inputs, $expected($inputs)));
        $line->update(['period_amounts' => null]);
        $first = $submit($inputs, $expected($inputs));
        $this->denied(fn () => $submit($inputs, $expected($inputs)));
        $line->update(['amount' => '101.00']);
        $this->denied(fn () => $service->decide($cycle, $first->id, $checker->id, 'approved'));
        $this->assertSame('101.00', $line->fresh()->amount);
        $this->assertSame('pending', $first->fresh()->status);
        $this->denied(fn () => $service->decide($cycle, $first->id, $checker->id, 'cancelled'), AuthorizationException::class);
        $service->decide($cycle, $first->id, $maker->id, 'cancelled');
        $secondRequest = $submit($inputs, $expected($inputs));
        $this->denied(fn () => $service->decide($cycle, $secondRequest->id, $maker->id, 'rejected'), AuthorizationException::class);
        $otherCycle = Cycle::create(['organization_id' => $org->id, 'year' => 2037, 'name' => 'RKA 2037',
            'starts_on' => '2037-01-01', 'ends_on' => '2037-12-31']);
        $this->denied(fn () => $service->decide($otherCycle, $secondRequest->id, $checker->id, 'approved'), ModelNotFoundException::class);
        $cycle->update(['status' => 'closed']);
        $this->denied(fn () => $service->decide($cycle, $secondRequest->id, $checker->id, 'approved'));
        $service->decide($cycle, $secondRequest->id, $checker->id, 'rejected');
        $this->assertSame('101.00', $line->fresh()->amount);
        $this->denied(fn () => $submit($inputs, $expected($inputs)));
        $this->assertSame(2, BudgetRevision::count());
        $this->assertSame(0, DB::table('rka_reconciliation_runs')->count());
    }

    public function test_transfer_uses_one_amount_keeps_total_and_reserves_both_units_until_review(): void
    {
        extract($this->fixture());
        $service = app(BudgetRevisionService::class);
        $preview = app(BudgetChangePreview::class);
        $destination = (int) $other->unit_id;
        $inputs = [['id' => (string) $line->id, 'amount' => '20.01'], ['id' => (string) $other->id, 'amount' => '']];
        $calculate = fn ($changes, $target = null) => $preview->preview($cycle, $maker->id, $unit->id, $changes, $target ?? $destination);
        $this->denied(fn () => $calculate([['id' => (string) $line->id, 'amount' => '100.01'], $inputs[1]]));
        $this->denied(fn () => $calculate([['id' => (string) $line->id, 'amount' => '0'], $inputs[1]]));
        $this->denied(fn () => $calculate([$inputs[0], ['id' => (string) $second->id, 'amount' => '']]));
        $this->denied(fn () => $calculate([$inputs[0], ['id' => (string) $other->id, 'amount' => '50']]));
        $this->denied(fn () => $calculate($inputs, $unit->id));
        $other->update(['category' => 'REV']);
        $this->denied(fn () => $calculate($inputs));
        $other->update(['category' => 'COST']);

        $page = Livewire::actingAs($maker)->test(RkaPlatformWorkspace::class)
            ->set('budgetSimulationUnit', (string) $unit->id)
            ->set('budgetSimulationDestination', (string) $destination)
            ->set('budgetSimulationLines', $inputs)
            ->call('simulateBudgetChanges')->assertHasNoErrors()
            ->assertSet('budgetSimulationResult.rows.0.proposed', '79.99')
            ->assertSet('budgetSimulationResult.rows.1.proposed', '70.01')
            ->assertSet('budgetSimulationResult.difference', '0.00')
            ->set('budgetRevisionReason', 'Transfer kebutuhan antarunit')
            ->call('submitBudgetRevision')->assertHasNoErrors();
        $revision = BudgetRevision::sole();
        $this->assertSame($destination, (int) $revision->destination_unit_id);
        $this->assertSame('100.00', $line->fresh()->amount);
        $this->assertSame('50.00', $other->fresh()->amount);
        $page->call('decideBudgetRevision', $revision->id, 'approved')->assertForbidden();

        foreach ([$line, $other] as $reserved) {
            $normal = [['id' => (string) $reserved->id, 'amount' => '40.00']];
            $baseline = $preview->preview($cycle, $maker->id, $reserved->unit_id, $normal);
            $this->denied(fn () => $service->submit($cycle, $maker->id, $reserved->unit_id, $normal, $baseline, 'Tidak boleh tumpang tindih'));
        }
        $other->update(['amount' => '51.00']);
        $this->denied(fn () => $service->decide($cycle, $revision->id, $checker->id, 'approved'));
        $this->assertSame('100.00', $line->fresh()->amount);
        $this->assertSame('51.00', $other->fresh()->amount);
        $this->assertSame('pending', $revision->fresh()->status);
        $service->decide($cycle, $revision->id, $maker->id, 'cancelled');
        $updated = $service->submit($cycle, $maker->id, $unit->id, $inputs, $calculate($inputs), 'Transfer terbaru', $destination);
        $service->decide($cycle, $updated->id, $checker->id, 'approved');
        $this->assertSame('79.99', $line->fresh()->amount);
        $this->assertSame('71.01', $other->fresh()->amount);
        $this->assertSame('151.00', bcadd($line->fresh()->amount, $other->fresh()->amount, 2));
        $this->assertSame('approved', $updated->fresh()->status);
        $this->assertSame('51.00', $updated->fresh()->rows[1]['baseline']);
        $this->assertSame('draft', DB::table('rka_reconciliation_runs')->where('cycle_id', $cycle->id)->latest('version')->value('status'));
    }


    public function test_monthly_revision_reuses_schedule_and_transfers_only_the_selected_allocations(): void
    {
        extract($this->fixture());
        $line->update(['period_amounts' => ['1' => '60.00', '2' => '40.00']]);
        $other->update(['period_amounts' => ['3' => '50.00']]);
        $preview = app(BudgetChangePreview::class);
        $service = app(BudgetRevisionService::class);
        $monitor = app(\App\Services\RkaPlatform\BudgetMonitoringService::class);
        $destination = (int) $other->unit_id;
        $page = Livewire::actingAs($maker)->test(RkaPlatformWorkspace::class)
            ->set('budgetSimulationUnit', (string) $unit->id)
            ->set('budgetSimulationLines.0.id', (string) $line->id)
            ->assertSet('budgetSimulationLines.0.periods.2036-01', '60.00')
            ->assertSet('budgetSimulationLines.0.periods.2036-02', '40.00')
            ->assertSee('Ubah rencana bulanan')
            ->set('budgetSimulationLines.0.periods.2036-01', '35.25')
            ->set('budgetSimulationLines.0.periods.2036-02', '64.75')
            ->call('simulateBudgetChanges')->assertHasNoErrors()
            ->assertSet('budgetSimulationResult.rows.0.proposed', '100.00')
            ->assertSet('budgetSimulationResult.difference', '0.00')
            ->assertSee('Perubahan rencana bulanan')->assertSee('Ajukan revisi')
            ->set('budgetRevisionReason', 'Pindahkan jadwal kegiatan')
            ->call('submitBudgetRevision')->assertHasNoErrors()->assertSee('Menunggu keputusan');
        $revision = BudgetRevision::sole();
        $this->assertSame(['1' => '60.00', '2' => '40.00'], $line->fresh()->period_amounts);
        $this->assertSame('60.00', $revision->rows[0]['baseline_periods']['2036-01']);
        $this->assertSame('35.25', $revision->rows[0]['proposed_periods']['2036-01']);
        $page->call('decideBudgetRevision', $revision->id, 'approved')->assertForbidden();
        Livewire::actingAs($checker)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetRevision', $revision->id)->assertHasNoErrors()
            ->assertSee('2036-01 · Rp 60,00 → Rp 35,25')
            ->call('decideBudgetRevision', $revision->id, 'approved')->assertHasNoErrors()->assertSee('Diterapkan');
        $this->assertSame('100.00', $line->fresh()->amount);
        $this->assertSame('35.25', $line->fresh()->period_amounts['2036-01']);
        $this->assertSame('64.75', $line->fresh()->period_amounts['2036-02']);
        $this->assertSame('approved', $revision->fresh()->status);

        $valid = [['id' => (string) $line->id, 'amount' => '10.25', 'month' => '2036-01'],
            ['id' => (string) $other->id, 'amount' => '', 'month' => '2036-04']];
        $calculate = fn ($inputs) => $preview->preview($cycle, $maker->id, $unit->id, $inputs, $destination);
        $invalid = $valid;
        $invalid[0]['amount'] = '35.26';
        $this->denied(fn () => $calculate($invalid));
        $invalid = $valid;
        unset($invalid[1]['month']);
        $this->denied(fn () => $calculate($invalid));
        $invalid = $valid;
        $invalid[0]['month'] = '2037-01';
        $this->denied(fn () => $calculate($invalid));
        $result = $calculate($valid);
        $this->assertSame('0.00', $result['difference']);
        $this->assertSame('25.00', $result['rows'][0]['proposed_periods']['2036-01']);
        $this->assertSame('10.25', $result['rows'][1]['proposed_periods']['2036-04']);

        $transfer = $service->submit($cycle, $maker->id, $unit->id, $valid, $result, 'Transfer jadwal unit', $destination);
        $line->update(['period_amounts' => ['1' => '36.25', '2' => '63.75']]);
        $this->denied(fn () => $service->decide($cycle, $transfer->id, $checker->id, 'approved'));
        $this->assertSame('50.00', $other->fresh()->amount);
        $this->assertSame('pending', $transfer->fresh()->status);
        $service->decide($cycle, $transfer->id, $maker->id, 'cancelled');
        $new = $service->submit($cycle, $maker->id, $unit->id, $valid, $calculate($valid), 'Transfer jadwal terbaru', $destination);
        $service->decide($cycle, $new->id, $checker->id, 'approved');
        $this->assertSame('89.75', $line->fresh()->amount);
        $this->assertSame('26.00', $line->fresh()->period_amounts['2036-01']);
        $this->assertSame('63.75', $line->fresh()->period_amounts['2036-02']);
        $this->assertSame('60.25', $other->fresh()->amount);
        $this->assertSame('10.25', $other->fresh()->period_amounts['2036-04']);
        $this->assertSame('50.00', $other->fresh()->period_amounts['2036-03']);
        $this->assertSame('150.00', bcadd($line->fresh()->amount, $other->fresh()->amount, 2));
        $this->assertSame('draft', DB::table('rka_reconciliation_runs')->where('cycle_id', $cycle->id)->latest('version')->value('status'));
        $monitored = collect($monitor->view($cycle, $checker->id)['rows'])->firstWhere('unit', 'Unit B');
        $this->assertSame('10.25', collect($monitored['months'])->firstWhere('month', '2036-04')['plan_expense']);
        $increase = $preview->preview($cycle, $maker->id, $unit->id, [
            ['id' => (string) $line->id, 'amount' => '', 'periods' => ['2036-01' => '30.00', '2036-02' => '70.00']],
        ]);
        $this->assertSame('100.00', $increase['rows'][0]['proposed']);
        $this->assertSame('10.25', $increase['difference']);
        $this->denied(fn () => $preview->preview($cycle, $maker->id, $unit->id, [
            ['id' => (string) $line->id, 'amount' => '90.00', 'periods' => ['2036-01' => '100.00']],
        ]));
        Livewire::actingAs($maker)->test(RkaPlatformWorkspace::class)
            ->set('budgetSimulationUnit', (string) $unit->id)
            ->set('budgetSimulationLines.0.id', (string) $line->id)
            ->assertSet('budgetSimulationLines.0.periods.2036-01', '26.00')
            ->set('budgetSimulationLines.0.id', (string) $second->id)
            ->assertSet('budgetSimulationLines.0', ['id' => (string) $second->id, 'amount' => ''])
            ->assertDontSee('Ubah rencana bulanan');
    }


    public function test_activity_only_revision_preserves_financial_approval_and_reuses_independent_review(): void
    {
        extract($this->fixture());
        $line->update(['period_amounts'=>['1'=>'60.00','2'=>'40.00'],'metadata'=>[
            'budget_detail'=>['group'=>'Program','quantity'=>'2.0000','unit_price'=>'50.0000','calculated_amount'=>'100.00'],
            'activity_months'=>['2036-03'],'budget_import_key'=>'original-import',
        ],'approved_at'=>now()->subDays(2)]);
        $line->refresh();
        $financial=$line->only(['amount','period_amounts','approved_by','approved_at','created_by','status']);
        $detail=$line->metadata['budget_detail'];
        $recon=app(FinancialReconciliationService::class);
        $initialRun=$recon->prepare($cycle,$maker->id);
        $before=$recon->calculate($cycle);
        $preview=app(BudgetChangePreview::class);
        $service=app(BudgetRevisionService::class);
        $inputs=[['id'=>(string)$line->id,'amount'=>'','activity_mode'=>'explicit','activity_months'=>['2036-07','2036-05']]];
        $calculate=fn ($data)=>$preview->preview($cycle,$maker->id,$unit->id,$data,null,true);
        $submit=fn ($data,$result)=>$service->submit($cycle,$maker->id,$unit->id,$data,$result,'Perubahan jadwal kegiatan',null,true);
        foreach ([
            ['activity_months'=>['2037-01']],
            ['activity_months'=>['2036-05','2036-05']],
            ['activity_months'=>[]],
            ['amount'=>'101.00'],
            ['periods'=>['2036-01'=>'100']],
        ] as $bad) $this->denied(fn()=>$calculate([array_replace($inputs[0],$bad)]));
        $this->denied(fn()=>$preview->preview($cycle,$maker->id,$unit->id,$inputs,(int)$other->unit_id,true));
        $this->denied(fn()=>$preview->preview($cycle,$maker->id,$unit->id,$inputs));
        $this->denied(fn()=>$preview->preview($cycle,$guest->id,$unit->id,$inputs,null,true),AuthorizationException::class);
        $this->denied(fn()=>$calculate([array_replace($inputs[0],['id'=>(string)$other->id])]));
        $same=[array_replace($inputs[0],['activity_months'=>['2036-03']])];
        $this->denied(fn()=>$submit($same,$calculate($same)));
        $page=Livewire::actingAs($maker)->test(RkaPlatformWorkspace::class)
            ->set('budgetSimulationUnit',(string)$unit->id)->set('budgetSimulationActivityOnly',true)
            ->set('budgetSimulationLines.0.id',(string)$line->id)
            ->assertSet('budgetSimulationLines.0.activity_months',['2036-03'])
            ->assertDontSee('Ubah rencana bulanan')
            ->set('budgetSimulationLines.0.activity_months',['2036-07','2036-05'])
            ->call('simulateBudgetChanges')->assertHasNoErrors()
            ->assertSet('budgetSimulationResult.difference','0.00')
            ->assertSet('budgetSimulationResult.rows.0.proposed_activity',['2036-05','2036-07'])
            ->assertSee('Semula: 2036-03')->assertSee('Usulan: 2036-05, 2036-07')
            ->set('budgetRevisionReason','Perubahan jadwal kegiatan')
            ->call('submitBudgetRevision')->assertHasNoErrors();
        $revision=BudgetRevision::sole();
        $this->assertSame(['2036-03'],$line->fresh()->metadata['activity_months']);
        $this->assertSame($financial,$line->fresh()->only(array_keys($financial)));
        $this->assertSame($before,$recon->calculate($cycle));
        $this->denied(fn()=>$submit($inputs,$calculate($inputs)));
        $page->call('decideBudgetRevision',$revision->id,'approved')->assertForbidden();
        $this->assertContains('budget-revision:'.$revision->id,array_column(app(TaskInboxService::class)->forCycle($org->id,$cycle->id,$checker->id),'key'));
        Livewire::actingAs($checker)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetRevision',$revision->id)->assertHasNoErrors()
            ->assertSee('Nominal dan jadwal pembayaran tetap.')
            ->call('decideBudgetRevision',$revision->id,'approved')->assertHasNoErrors();
        $line->refresh();
        $this->assertSame($financial,$line->only(array_keys($financial)));
        $this->assertSame($detail,$line->metadata['budget_detail']);
        $this->assertSame('original-import',$line->metadata['budget_import_key']);
        $this->assertSame(['2036-05','2036-07'],$line->metadata['activity_months']);
        $this->assertSame('approved',$revision->fresh()->status);
        $this->assertSame($checker->id,$revision->fresh()->decided_by);
        $after=$recon->calculate($cycle);
        $this->assertSame($before['report'],$after['report']);
        // Existing accounting digest binds all approved budget attributes.
        $this->assertNotSame($before['source_hash'],$after['source_hash']);
        $this->assertSame($before['source_hash'],DB::table('rka_reconciliation_runs')->where('id',$initialRun)->value('source_hash'));
        $this->assertSame('draft',DB::table('rka_reconciliation_runs')->where('cycle_id',$cycle->id)->latest('version')->value('status'));

        $copy=[array_replace($inputs[0],['activity_mode'=>'budget','activity_months'=>[]])];
        $stale=$calculate($copy);
        $this->assertSame(['2036-01','2036-02'],$stale['rows'][0]['proposed_activity']);
        $line->update(['metadata'=>array_replace($line->metadata,['activity_months'=>['2036-06']])]);
        $this->denied(fn()=>$submit($copy,$stale));
        $pending=$submit($copy,$calculate($copy));
        $line->update(['metadata'=>array_replace($line->fresh()->metadata,['activity_months'=>['2036-08']])]);
        $this->denied(fn()=>$service->decide($cycle,$pending->id,$checker->id,'approved'));
        $service->decide($cycle,$pending->id,$checker->id,'rejected');
        $this->assertSame(['2036-08'],$line->fresh()->metadata['activity_months']);
        $repaired=$submit($copy,$calculate($copy));
        $service->decide($cycle,$repaired->id,$checker->id,'approved');
        $this->assertSame(['2036-01','2036-02'],$line->fresh()->metadata['activity_months']);
        $this->assertSame($financial,$line->fresh()->only(array_keys($financial)));
        $this->denied(fn()=>$calculate([array_replace($copy[0],['id'=>(string)$second->id])]));
        // Invalid legacy activity metadata can be explicitly repaired without changing valid finance.
        $line->update(['metadata'=>array_replace($line->fresh()->metadata,['activity_months'=>['2037-01']])]);
        $remove=[array_replace($inputs[0],['activity_mode'=>'none','activity_months'=>[]])];
        $this->assertTrue($calculate($remove)['rows'][0]['baseline_activity_invalid']);
        $r=$submit($remove,$calculate($remove));
        $service->decide($cycle,$r->id,$checker->id,'approved');
        $this->assertArrayNotHasKey('activity_months',$line->fresh()->metadata);
        $this->assertSame($financial,$line->fresh()->only(array_keys($financial)));
        $this->assertSame($detail,$line->fresh()->metadata['budget_detail']);
        $cycle->update(['status'=>'closed']);
        $this->denied(fn()=>$submit($inputs,$calculate($inputs)));
    }

}
