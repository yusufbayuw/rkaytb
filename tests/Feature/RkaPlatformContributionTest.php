<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\RkaPlatform\{Organization, Membership, Cycle, Question, QuestionInstance, Answer};
use App\Services\RkaPlatform\{ContributionService, TenantAccess};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RkaPlatformContributionTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(string $slug): Organization
    {
        return Organization::create(['name' => $slug, 'slug' => $slug]);
    }

    private function enroll(Organization $org, User $user, string $role): void
    {
        Membership::create(['organization_id' => $org->id, 'user_id' => $user->id, 'roles' => [$role]]);
    }

    public function test_invitation_is_tenant_scoped_and_answers_are_revisioned(): void
    {
        $org = $this->createOrganization('org-a');
        $otherOrg = $this->createOrganization('org-b');
        $owner = User::factory()->create();
        $contributor = User::factory()->create();
        $outsider = User::factory()->create();
        $reviewer = User::factory()->create();
        $this->enroll($org, $owner, 'owner');
        $this->enroll($org, $contributor, 'contributor');
        $this->enroll($org, $reviewer, 'reviewer');
        $this->enroll($otherOrg, $outsider, 'contributor');

        $cycle = Cycle::create(['organization_id' => $org->id, 'name' => 'Budget Cycle',
            'year' => 2028, 'starts_on' => '2028-01-01', 'ends_on' => '2028-12-31']);
        $question = Question::create(['organization_id' => $org->id, 'code' => 'Q-A',
            'prompt' => 'Explain the activity.', 'evidence_policy' => []]);
        $instance = QuestionInstance::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'question_id' => $question->id, 'owner_user_id' => $owner->id,
            'prompt_snapshot' => $question->prompt,
        ]);
        $service = app(ContributionService::class);
        try {
            $service->invite($instance, $owner->id, $outsider->id);
            $this->fail('Cross-organization invite must be denied.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $invite = $service->invite($instance, $owner->id, $contributor->id, 7);
        $service->accept($invite, $contributor->id);
        $first = $service->submitAnswer($instance, $contributor->id, 'Initial fact.', 0);
        $second = $service->submitAnswer($instance, $contributor->id, 'Revised fact.', 1);
        $this->assertSame(2, $second->revision);
        $this->assertSame(2, Answer::where('instance_id', $instance->id)->count());
        $this->expectException(ValidationException::class);
        $service->submitAnswer($instance, $contributor->id, 'Stale edit.', 1);
    }

    public function test_synthesis_cannot_be_self_approved(): void
    {
        $org = $this->createOrganization('org-c');
        $owner = User::factory()->create();
        $contributor = User::factory()->create();
        $this->enroll($org, $owner, 'owner');
        $this->enroll($org, $contributor, 'contributor');
        $cycle = Cycle::create(['organization_id' => $org->id, 'name' => 'Cycle',
            'year' => 2029, 'starts_on' => '2029-01-01', 'ends_on' => '2029-12-31']);
        $question = Question::create(['organization_id' => $org->id, 'code' => 'Q1',
            'prompt' => 'Why?', 'evidence_policy' => []]);
        $instance = QuestionInstance::create(['organization_id' => $org->id,
            'cycle_id' => $cycle->id, 'question_id' => $question->id,
            'owner_user_id' => $owner->id, 'prompt_snapshot' => 'Why?']);
        $svc = app(ContributionService::class);
        $invite = $svc->invite($instance, $owner->id, $contributor->id);
        $svc->accept($invite, $contributor->id);
        $answer = $svc->submitAnswer($instance, $contributor->id, 'Explanation.', 0);
        $synthesis = $svc->synthesize($instance, $owner->id, 'Final draft.', [$answer->id]);
        $this->expectException(AuthorizationException::class);
        $svc->verify($synthesis, $owner->id);
    }

    public function test_tenant_access_requires_membership_even_for_privileged_role(): void
    {
        $org = $this->createOrganization('org-d');
        $user = User::factory()->create();
        $this->expectException(AuthorizationException::class);
        app(TenantAccess::class)->requireRole($org->id, $user->id, ['owner']);
    }

    public function test_contribution_handoff_returns_stale_sources_to_the_assigned_owner_and_preserves_scope(): void
    {
        $org=$this->createOrganization('handoff');
        $owner=User::factory()->create();
        $contributor=User::factory()->create();
        $reviewer=User::factory()->create();
        $this->enroll($org,$owner,'unit_manager');
        $this->enroll($org,$contributor,'contributor');
        $this->enroll($org,$reviewer,'reviewer');
        $cycle=Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2040','year'=>2040,
            'starts_on'=>'2040-01-01','ends_on'=>'2040-12-31']);
        $previous=Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2039','year'=>2039,
            'starts_on'=>'2039-01-01','ends_on'=>'2039-12-31']);
        $question=Question::create(['organization_id'=>$org->id,'code'=>'HANDOFF','prompt'=>'Sumber program','evidence_policy'=>[]]);
        $prompt=str_repeat('Jelaskan rencana kegiatan unit secara rinci. ',4).'Kalimat terakhir wajib tampil.';
        $make=fn ($cycleId)=>QuestionInstance::create(['organization_id'=>$org->id,'cycle_id'=>$cycleId,
            'question_id'=>$question->id,'owner_user_id'=>$owner->id,'reviewer_user_id'=>$reviewer->id,
            'prompt_snapshot'=>$prompt]);
        $instance=$make($cycle->id);
        $oldInstance=$make($previous->id);
        $closed=$make($cycle->id);
        $svc=app(ContributionService::class);
        $invite=$svc->invite($instance,$owner->id,$contributor->id);
        $oldInvite=$svc->invite($oldInstance,$owner->id,$contributor->id);
        $closedInvite=$svc->invite($closed,$owner->id,$contributor->id);
        $closed->update(['status'=>'verified']);
        $tasks=fn($user)=>collect(app(\App\Services\RkaPlatform\TaskInboxService::class)
            ->forCycle($org->id,$cycle->id,$user->id))->keyBy('key');
        $this->assertSame(['invite:'.$invite->id],$tasks($contributor)->keys()->all());
        $page=\Livewire\Livewire::actingAs($contributor)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('acceptInvite',$oldInvite->id)->assertNotFound();
        \Livewire\Livewire::actingAs($contributor)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('acceptInvite',$closedInvite->id)->assertForbidden();
        $this->assertSame('invited',$oldInvite->fresh()->status);
        $this->assertSame('invited',$closedInvite->fresh()->status);
        $page=\Livewire\Livewire::actingAs($contributor)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('acceptInvite',$invite->id)->assertHasNoErrors()
            ->assertSet('instanceId',$instance->id)->assertDispatched('rka-question-focused')
            ->assertSee($prompt)->assertSee('Kirim Jawaban')->assertDontSee('Ajukan Sintesis')
            ->set('answerText','Jawaban awal kontributor.')->call('submitAnswer')->assertHasNoErrors()
            ->assertSet('answerRevision',1);
        $answer=Answer::where('instance_id',$instance->id)->sole();
        $this->assertCount(0,$tasks($contributor));
        $this->assertSame('Tinjau draf sintesis',$tasks($owner)->get('synthesis:'.$instance->id)['title']);
        $ownerPage=\Livewire\Livewire::actingAs($owner)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('selectInstance',$instance->id)->assertDispatched('rka-question-focused')
            ->assertSet('synthesisAnswerIds',[$answer->id])->assertSee('Jawaban awal kontributor.')
            ->set('synthesisText','Sintesis awal.')->call('synthesize')->assertHasNoErrors();
        $first=\App\Models\RkaPlatform\Synthesis::where('instance_id',$instance->id)->sole();
        $this->assertTrue($tasks($reviewer)->has('review:'.$instance->id));
        $this->assertFalse($tasks($owner)->has('synthesis:'.$instance->id));
        // The contributor legitimately revises their own answer while the instance is open.
        $revision=$svc->submitAnswer($instance,$contributor->id,'Jawaban terbaru kontributor.',1);
        $this->assertSame('Perbarui draf sintesis',$tasks($owner)->get('synthesis:'.$instance->id)['title']);
        $this->assertFalse($tasks($reviewer)->has('review:'.$instance->id));
        $this->assertSame('pending_review',$first->fresh()->status);
        \Livewire\Livewire::actingAs($reviewer)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('selectInstance',$instance->id)->assertSee('Sumber jawaban sudah berubah.')
            ->assertDontSee('Verifikasi (jika berwenang)')
            ->call('verifySynthesis',$first->id)->assertHasErrors('synthesis')
            ->assertSee('Jawaban sumber sudah diperbarui.');
        \Livewire\Livewire::actingAs($owner)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('selectInstance',$instance->id)
            ->assertSet('synthesisAnswerIds',[$revision->id])
            ->call('refreshSynthesisDraft')->assertSet('synthesisAnswerIds',[$revision->id])
            ->set('synthesisText','Sintesis terbaru terverifikasi.')->call('synthesize')->assertHasNoErrors();
        $new=\App\Models\RkaPlatform\Synthesis::where('instance_id',$instance->id)->latest('version')->firstOrFail();
        $this->assertTrue($tasks($reviewer)->has('review:'.$instance->id));
        $this->assertFalse($tasks($owner)->has('synthesis:'.$instance->id));
        \Livewire\Livewire::actingAs($reviewer)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('selectInstance',$instance->id)->assertSee('Sintesis terbaru terverifikasi.')
            ->call('verifySynthesis',$new->id)->assertHasNoErrors()
            ->assertDontSee('Verifikasi (jika berwenang)');
        $this->assertSame('verified',$instance->fresh()->status);
        $this->assertSame('pending_review',$first->fresh()->status);
        $this->assertSame('verified',$new->fresh()->status);
        $this->assertCount(0,$tasks($reviewer));
        $this->assertCount(0,$tasks($owner));
        \Livewire\Livewire::actingAs($contributor)->test(\App\Filament\Pages\RkaPlatformWorkspace::class)
            ->call('selectInstance',$instance->id)->assertSee('Sintesis terbaru terverifikasi.')
            ->assertDontSee('Sintesis awal.')->assertDontSee('Kirim Jawaban');
    }

}
