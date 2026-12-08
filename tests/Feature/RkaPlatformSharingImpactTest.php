<?php

namespace Tests\Feature;

use App\Models\User;
use App\Filament\Pages\RkaPlatformWorkspace;
use Livewire\Livewire;
use App\Models\RkaPlatform\{Organization, Membership, Unit, Cycle, SharedPool};
use App\Services\RkaPlatform\{
    SharingImpactGovernance, SharedPoolUnitConsentService,
    SharedCostAllocator, FinancialApprovalService, TenantAccess, AuditTrail
};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RkaPlatformSharingImpactTest extends TestCase
{
    use RefreshDatabase;

    private function member(Organization $org, array $roles, ?Unit $unit = null): User
    {
        $user = User::factory()->create();
        Membership::create(['organization_id'=>$org->id,'user_id'=>$user->id,
            'roles'=>$roles,'unit_id'=>$unit?->id,'active'=>true]);
        return $user;
    }

    private function fixture(): array
    {
        $org = Organization::create(['name'=>'Independent Holding','slug'=>'independent-holding']);
        $a = Unit::create(['organization_id'=>$org->id,'code'=>'A','name'=>'Division A']);
        $b = Unit::create(['organization_id'=>$org->id,'code'=>'B','name'=>'Division B']);
        $cycle = Cycle::create([
            'organization_id'=>$org->id,'name'=>'Budget Year','year'=>2041,
            'starts_on'=>'2041-01-01','ends_on'=>'2041-12-31',
            'settings'=>['sharing_unit_approval_policy'=>'impact_based'],
        ]);
        $maker = $this->member($org,['finance']);
        $checker = $this->member($org,['finance']);
        $owner = $this->member($org,['owner']);
        $admin = $this->member($org,['admin']);
        $headA = $this->member($org,['unit_manager'],$a);
        $headB = $this->member($org,['unit_manager'],$b);
        $pool = SharedPool::create([
            'organization_id'=>$org->id,'cycle_id'=>$cycle->id,
            'code'=>'OPS','name'=>'Central operating cost','amount'=>'120.00',
            'method'=>'weighted','drivers'=>[(string)$a->id=>1,(string)$b->id=>2],
            'created_by'=>$maker->id,
        ]);
        app(SharedCostAllocator::class)->saveDraft(
            $pool,$maker->id,app(TenantAccess::class),app(AuditTrail::class)
        );
        $pool->refresh();
        // A closed earlier-year, independently approved pool is the verified
        // baseline for routine/parameter changes in the impact-based workflow.
        $prior = Cycle::create([
            'organization_id'=>$org->id,'name'=>'Prior Budget Year','year'=>2034,
            'starts_on'=>'2034-01-01','ends_on'=>'2034-12-31','status'=>'closed',
        ]);
        SharedPool::create([
            'organization_id'=>$org->id,'cycle_id'=>$prior->id,
            'code'=>$pool->code,'name'=>'Prior central operating cost',
            'amount'=>$pool->amount,'method'=>$pool->method,
            'drivers'=>$pool->drivers,'allocations'=>$pool->allocations,
            'version'=>1,'status'=>'approved','created_by'=>$maker->id,
            'approved_by'=>$checker->id,'approved_at'=>now(),
        ]);
        return compact('org','a','b','cycle','maker','checker','owner','admin','headA','headB','pool');
    }

    public function test_routine_information_tier_requires_independent_review_but_not_unit_signatures(): void
    {
        $f = $this->fixture();
        $govern = app(SharingImpactGovernance::class);
        try {
            app(FinancialApprovalService::class)->approvePool($f['pool'],$f['checker']->id);
            $this->fail('Impact classification is mandatory');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
        $id = $govern->propose($f['pool'],$f['maker']->id,'routine','inform',
            'A routine allocation under the existing approved operational formula.');
        try {
            $govern->approveAssessment($f['pool'],$id,$f['maker']->id);
            $this->fail('Maker cannot approve impact policy.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        $govern->approveAssessment($f['pool'],$id,$f['owner']->id);
        app(FinancialApprovalService::class)->approvePool($f['pool'],$f['checker']->id);
        $this->assertSame('approved',$f['pool']->fresh()->status);
        $this->assertSame(0,DB::table('rka_shared_pool_unit_consents')->count());
    }

    public function test_baseline_and_responsibility_transfer_cannot_be_classified_as_information_only(): void
    {
        $f = $this->fixture();
        $g = app(SharingImpactGovernance::class);
        foreach ([['baseline','inform'],['transfer','review'],['parameters','inform']] as [$type,$tier]) {
            try {
                $g->propose($f['pool'],$f['maker']->id,$type,$tier,
                    'Classification attempted with inadequate affected-unit involvement.');
                $this->fail($type.' should not allow '.$tier);
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
        $assessment = $g->propose($f['pool'],$f['maker']->id,'baseline','approve',
            'First budget sharing baseline requires both recipient units to formally approve.');
        $g->approveAssessment($f['pool'],$assessment,$f['owner']->id);
        $units = app(SharedPoolUnitConsentService::class);
        $units->sign($f['pool'],$f['headA']->id);
        $units->sign($f['pool'],$f['headB']->id);
        app(FinancialApprovalService::class)->approvePool($f['pool'],$f['checker']->id);
        $this->assertSame('approved',$f['pool']->fresh()->status);
    }

    public function test_review_may_escalate_after_deadline_only_with_two_distinct_officers(): void
    {
        Carbon::setTestNow('2035-02-01 08:00:00');
        try {
            $f = $this->fixture();
            $g = app(SharingImpactGovernance::class);
            $assessment = $g->propose($f['pool'],$f['maker']->id,'parameters','review',
                'Approved finance parameter revision with a limited unit operational impact.',
                '2035-02-02 12:00:00');
            $g->approveAssessment($f['pool'],$assessment,$f['owner']->id);
            app(SharedPoolUnitConsentService::class)->sign($f['pool'],$f['headA']->id);
            try {
                $g->proposeEscalation($f['pool'],$f['b']->id,$f['owner']->id,
                    'No acknowledgement yet, but the deadline has not been reached.');
                $this->fail('Escalation before deadline must be blocked.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
            Carbon::setTestNow('2035-02-03 09:00:00');
            $case = $g->proposeEscalation($f['pool'],$f['b']->id,$f['owner']->id,
                'Review window passed after documented reminders and no formal objection.');
            try {
                $g->approveEscalation($f['pool'],$case,$f['owner']->id);
                $this->fail('Self approval of an escalation is forbidden.');
            } catch (AuthorizationException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
            try {
                app(FinancialApprovalService::class)->approvePool($f['pool'],$f['checker']->id);
                $this->fail('Pending escalation is not sufficient.');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
            $g->approveEscalation($f['pool'],$case,$f['admin']->id);
            app(FinancialApprovalService::class)->approvePool($f['pool'],$f['checker']->id);
            $this->assertSame('approved',$f['pool']->fresh()->status);
            $this->assertSame('approved',DB::table('rka_shared_pool_escalations')->find($case)->status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_stale_assessment_after_recalculation_cannot_authorize_financial_approval(): void
    {
        $f = $this->fixture();
        $g = app(SharingImpactGovernance::class);
        $assessment = $g->propose($f['pool'],$f['maker']->id,'routine','inform',
            'Routine allocation classified and independently reviewed at original version.');
        $g->approveAssessment($f['pool'],$assessment,$f['owner']->id);
        app(SharedCostAllocator::class)->saveDraft(
            $f['pool'],$f['maker']->id,app(TenantAccess::class),app(AuditTrail::class)
        );
        $this->expectException(ValidationException::class);
        app(FinancialApprovalService::class)->approvePool($f['pool'],$f['checker']->id);
    }

    public function test_outside_owner_cannot_approve_another_organization_impact_assessment(): void
    {
        $f = $this->fixture();
        $assessment = app(SharingImpactGovernance::class)->propose(
            $f['pool'],$f['maker']->id,'routine','inform',
            'Normal operating charge under an established organizational policy.');
        $other = Organization::create(['name'=>'Other','slug'=>'other']);
        $outsider = $this->member($other,['owner']);
        $this->expectException(AuthorizationException::class);
        app(SharingImpactGovernance::class)->approveAssessment($f['pool'],$assessment,$outsider->id);
    }
    public function test_livewire_workflow_shows_financial_assessment_and_unit_information(): void
    {
        $f = $this->fixture();
        Livewire::actingAs($f['maker'])->test(RkaPlatformWorkspace::class)
            ->call('selectCycle', $f['cycle']->id)
            ->assertSee('Penilaian Dampak Sharing Budget')
            ->set('impactPoolId', $f['pool']->id)
            ->set('impactChangeType','routine')
            ->set('impactTier','inform')
            ->set('impactReason','Routine yearly pool uses a previously approved and closed allocation baseline.')
            ->call('proposeSharingImpact')
            ->assertHasNoErrors();

        $impact = DB::table('rka_shared_pool_impact_assessments')
            ->where('pool_id',$f['pool']->id)->first();
        $this->assertNotNull($impact);

        Livewire::actingAs($f['owner'])->test(RkaPlatformWorkspace::class)
            ->call('selectCycle', $f['cycle']->id)
            ->call('approveSharingImpact', $impact->id)
            ->assertHasNoErrors();

        Livewire::actingAs($f['headA'])->test(RkaPlatformWorkspace::class)
            ->call('selectCycle', $f['cycle']->id)
            ->assertSee('Persetujuan Sharing Budget untuk Unit Saya')
            ->assertSee('Informasi rutin');
    }

    public function test_routine_tier_is_blocked_without_a_closed_approved_baseline(): void
    {
        $f = $this->fixture();
        Cycle::query()->where('organization_id',$f['org']->id)
            ->where('year',2034)->update(['status'=>'draft']);
        $this->expectException(ValidationException::class);
        app(SharingImpactGovernance::class)->propose($f['pool'],$f['maker']->id,
            'routine','inform','A claimed routine cost allocation without a closed source baseline.');
    }

    public function test_open_unit_dispute_cannot_be_replaced_by_review_escalation(): void
    {
        Carbon::setTestNow('2035-04-01 09:00:00');
        try {
            $f = $this->fixture();
            $g = app(SharingImpactGovernance::class);
            $assessment = $g->propose($f['pool'],$f['maker']->id,'parameters','review',
                'An operational driver change that the affected unit should inspect.',
                '2035-04-02 09:00:00');
            $g->approveAssessment($f['pool'],$assessment,$f['owner']->id);
            app(\App\Services\RkaPlatform\FinancialClosingService::class)
                ->raiseDispute($f['cycle'],$f['headB']->id,$f['pool']->id,$f['b']->id,
                    'The allocation method does not match the local unit cost center records.');
            Carbon::setTestNow('2035-04-03 09:00:00');
            $this->expectException(ValidationException::class);
            $g->proposeEscalation($f['pool'],$f['b']->id,$f['owner']->id,
                'Attempt to bypass an unresolved recorded unit objection after deadline.');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_large_routine_cost_change_cannot_be_treated_as_information_only(): void
    {
        $f = $this->fixture();
        $f['pool']->update(['amount' => '12000.00']);
        app(SharedCostAllocator::class)->saveDraft(
            $f['pool'], $f['maker']->id, app(TenantAccess::class), app(AuditTrail::class)
        );
        $this->expectException(ValidationException::class);
        app(SharingImpactGovernance::class)->propose(
            $f['pool']->fresh(), $f['maker']->id, 'routine', 'inform',
            'Attempt to classify a one-hundred-fold cost increase as information only.'
        );
    }

    public function test_small_changed_routine_cost_still_requires_unit_review_or_approval(): void
    {
        $f = $this->fixture();
        $f['pool']->update(['amount' => '120.01']);
        app(SharedCostAllocator::class)->saveDraft(
            $f['pool'], $f['maker']->id, app(TenantAccess::class), app(AuditTrail::class)
        );
        try {
            app(SharingImpactGovernance::class)->propose(
                $f['pool']->fresh(), $f['maker']->id, 'routine', 'inform',
                'Even minor differences require explicit review in the absence of limits.'
            );
            $this->fail('Changed unit amounts may not silently downgrade to information.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('impact', $e->errors());
        }
        $case = app(SharingImpactGovernance::class)->propose(
            $f['pool']->fresh(), $f['maker']->id, 'routine', 'review',
            'A small cost variance must be reviewed and acknowledged by affected units.',
            now()->addDays(2)->toDateTimeString()
        );
        $this->assertNotNull(DB::table('rka_shared_pool_impact_assessments')->find($case));
    }


    public function test_revision_retains_approved_baseline_and_reuses_existing_unit_and_central_approval(): void
    {
        extract($this->fixture());
        $govern = app(SharingImpactGovernance::class);
        $consent = app(SharedPoolUnitConsentService::class);
        $finance = app(FinancialApprovalService::class);
        $service = app(\App\Services\RkaPlatform\SharedPoolRevisionService::class);
        $recon = app(\App\Services\RkaPlatform\FinancialReconciliationService::class);
        $baselineAssessment = $govern->propose($pool, $maker->id, 'baseline', 'approve', 'Original approval of all receiving units.');
        $govern->approveAssessment($pool, $baselineAssessment, $owner->id);
        $consent->sign($pool, $headA->id, (int) $pool->version);
        $consent->sign($pool, $headB->id, (int) $pool->version);
        $pool = $finance->approvePool($pool, $checker->id, (int) $pool->version);
        $baselineVersion = $pool->version;
        $baselineHash = $consent->allocationHash($pool);
        $baselineRunId = $recon->prepare($cycle, $maker->id);
        $baselineRun = (array) DB::table('rka_reconciliation_runs')->find($baselineRunId);
        foreach ([
            ['150.00', [$a->id => '1'], $baselineHash],
            ['150.00', [$a->id => '1', $b->id => '2'], str_repeat('0', 64)],
            ['0.00', [$a->id => '1', $b->id => '2'], $baselineHash],
        ] as [$amount, $drivers, $hash]) {
            try {
                $service->submit($cycle, $pool->id, $maker->id, $amount, 'weighted', $drivers, 'Invalid revision request', $hash);
                $this->fail('Invalid allocation revision was accepted.');
            } catch (ValidationException $expected) {
                $this->assertNotEmpty($expected->errors());
            }
        }
        $this->assertSame('approved', $pool->fresh()->status);
        $this->assertSame(0, \App\Models\RkaPlatform\SharedPoolRevision::count());

        $page = Livewire::actingAs($maker)->test(RkaPlatformWorkspace::class)
            ->call('selectCycle', $cycle->id)
            ->call('beginPoolRevision', $pool->id)->assertHasNoErrors()
            ->assertSet('poolAmount', '120.00')
            ->set('poolAmount', '150.00')
            ->set('poolRevisionReason', 'Penyesuaian biaya bersama')
            ->call('createPool')->assertHasNoErrors()
            ->assertSee('Revisi menunggu keputusan')->assertSee('Pagu berlaku: 120,00');
        $revision = \App\Models\RkaPlatform\SharedPoolRevision::sole();
        $pool->refresh();
        $this->assertSame('draft', $pool->status);
        $this->assertSame('150.00', $pool->amount);
        $this->assertSame('120.00', $revision->baselinePool()->amount);
        $this->assertSame($baselineVersion + 1, $pool->version);
        $pending = $recon->calculate($cycle)['report'];
        $this->assertContains('PENDING_SHARING_REVISION', array_column($pending['blockers'], 'code'));
        $this->assertSame('40.00', collect($pending['unit_managerial'])->firstWhere('unit', $a->name)['plan_sharing']);
        $this->assertSame('80.00', collect($pending['unit_managerial'])->firstWhere('unit', $b->name)['plan_sharing']);
        $this->assertSame($baselineRun, (array) DB::table('rka_reconciliation_runs')->find($baselineRunId));

        $assessment = $govern->forPool($pool);
        $this->assertSame('approve', $assessment->review_tier);
        $this->assertSame('draft', $assessment->status);
        $this->assertSame('pending', $revision->status);
        try {
            $finance->approvePool($pool, $checker->id, (int) $pool->version);
            $this->fail('Existing signatures must not approve a new revision.');
        } catch (ValidationException $expected) {
            $this->assertNotEmpty($expected->errors());
        }
        try {
            app(SharedCostAllocator::class)->saveDraft($pool, $maker->id, app(TenantAccess::class), app(AuditTrail::class));
            $this->fail('Pending revision must not be overwritten.');
        } catch (ValidationException $expected) {
            $this->assertNotEmpty($expected->errors());
        }
        Livewire::actingAs($headA)->test(RkaPlatformWorkspace::class)
            ->call('selectCycle', $cycle->id)
            ->assertSee('Berlaku 40.00')->assertSee('Usulan 50.00')->assertDontSee('Ajukan revisi alokasi');
        $govern->approveAssessment($pool, $assessment->id, $owner->id);
        $consent->sign($pool, $headA->id, (int) $pool->version);

        // A withdrawal restores the exact previous version and all its original signatures.
        Livewire::actingAs($maker)->test(RkaPlatformWorkspace::class)->call('selectCycle', $cycle->id)
            ->call('withdrawPoolRevision', $pool->id, $revision->id)->assertHasNoErrors();
        $this->assertSame('cancelled', $revision->fresh()->status);
        $pool->refresh();
        $this->assertSame('approved', $pool->status);
        $this->assertSame($baselineVersion, $pool->version);
        $this->assertSame($baselineHash, $consent->allocationHash($pool));
        $consent->requireAll($pool, $cycle);
        $this->assertNotContains('PENDING_SHARING_REVISION', array_column($recon->calculate($cycle)['report']['blockers'], 'code'));

        $next = $service->submit($cycle, $pool->id, $maker->id, '150.00', 'weighted',
            [$a->id => '1', $b->id => '2'], 'Revisi setelah pembatalan', $baselineHash);
        $pool->refresh();
        $this->assertGreaterThan($revision->version, $next->version);
        $nextAssessment = $govern->forPool($pool);
        $govern->approveAssessment($pool, $nextAssessment->id, $owner->id);
        try {
            $consent->sign($pool, $headA->id, (int) $revision->version);
            $this->fail('A stale browser must not sign a different revision.');
        } catch (ValidationException $expected) {
            $this->assertStringContainsString('Versi alokasi berubah', $expected->getMessage());
        }
        $consent->sign($pool, $headB->id, (int) $pool->version);
        try {
            $finance->approvePool($pool, $checker->id, (int) $pool->version);
            $this->fail('Cancelled-version signature must never be reused.');
        } catch (ValidationException $expected) {
            $this->assertNotEmpty($expected->errors());
        }
        $consent->sign($pool, $headA->id, (int) $pool->version);
        try {
            $finance->approvePool($pool, $checker->id, (int) $revision->version);
            $this->fail('A stale browser must not approve a different revision.');
        } catch (ValidationException $expected) {
            $this->assertStringContainsString('Versi alokasi berubah', $expected->getMessage());
        }
        Livewire::actingAs($checker)->test(RkaPlatformWorkspace::class)
            ->call('selectCycle', $cycle->id)
            ->call('focusSharingPool', $pool->id)->assertHasNoErrors()
            ->call('approvePool', $pool->id, (int) $pool->version)->assertHasNoErrors()
            ->assertSee('Riwayat revisi');
        $this->assertSame('approved', $next->fresh()->status);
        $this->assertSame($checker->id, $next->fresh()->decided_by);
        $this->assertSame('150.00', $pool->fresh()->amount);
        $final = $recon->calculate($cycle)['report'];
        $this->assertSame('50.00', collect($final['unit_managerial'])->firstWhere('unit', $a->name)['plan_sharing']);
        $this->assertSame('100.00', collect($final['unit_managerial'])->firstWhere('unit', $b->name)['plan_sharing']);
        $this->assertNotContains('PENDING_SHARING_REVISION', array_column($final['blockers'], 'code'));
        $this->assertSame('draft', DB::table('rka_reconciliation_runs')->where('cycle_id', $cycle->id)->latest('version')->value('status'));
        $this->assertSame($baselineRun, (array) DB::table('rka_reconciliation_runs')->find($baselineRunId));
    }

}
