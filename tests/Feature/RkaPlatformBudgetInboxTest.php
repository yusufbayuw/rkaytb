<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaPlatformWorkspace;
use App\Models\RkaPlatform\{BudgetLine, Cycle, Membership, Organization};
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RkaPlatformBudgetInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_budget_focus_is_limited_to_independent_finance_in_the_current_cycle_and_organization(): void
    {
        $org = Organization::create(['name' => 'Budget review A', 'slug' => 'budget-review-a']);
        $otherOrg = Organization::create(['name' => 'Budget review B', 'slug' => 'budget-review-b']);
        $createCycle = fn (Organization $owner, int $year) => Cycle::create([
            'organization_id' => $owner->id, 'name' => 'Cycle '.$year, 'year' => $year,
            'starts_on' => $year.'-01-01', 'ends_on' => $year.'-12-31',
        ]);
        $older = $createCycle($org, 2041);
        $current = $createCycle($org, 2042);
        $foreign = $createCycle($otherOrg, 2042);
        $author = User::factory()->create();
        $reviewer = User::factory()->create();
        $contributor = User::factory()->create();
        foreach ([[$author, ['finance']], [$reviewer, ['finance']], [$contributor, ['contributor']]] as [$who, $roles]) {
            Membership::create(['organization_id' => $org->id, 'user_id' => $who->id, 'roles' => $roles, 'active' => true]);
        }
        $make = fn (Cycle $cycle, string $name, string $status = 'draft') => BudgetLine::create([
            'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id,
            'name' => $name, 'category' => 'fictional', 'amount' => '1234.56',
            'status' => $status, 'created_by' => $author->id,
        ]);
        $target = $make($current, 'Same title');
        $nearDuplicate = $make($current, 'Same title', 'approved');
        $olderBudget = $make($older, 'Older cycle only');
        $foreignBudget = $make($foreign, 'Foreign organization only');

        Livewire::actingAs($reviewer)->test(RkaPlatformWorkspace::class)
            ->assertDontSee('Older cycle only')->assertDontSee('Foreign organization only')
            ->call('focusBudgetReview', $olderBudget->id)->assertNotFound();
        Livewire::actingAs($reviewer)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetReview', $foreignBudget->id)->assertNotFound();
        Livewire::actingAs($contributor)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetReview', $target->id)->assertForbidden();
        Livewire::actingAs($author)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetReview', $target->id)->assertNotFound();

        Livewire::actingAs($reviewer)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetReview', $target->id)->assertSet('reviewBudgetId', $target->id)
            ->assertDispatched('rka-budget-review-focused', id: $target->id)
            ->call('approveBudget', $target->id, \App\Services\RkaPlatform\FinancialApprovalService::reviewFingerprint($target->fresh(),$current->fresh()))
            ->call('selectCycle', $older->id)->assertSet('reviewBudgetId', null);

        $this->assertDatabaseHas('rka_budget_lines', ['id' => $target->id, 'status' => 'approved', 'approved_by' => $reviewer->id]);
        $this->assertDatabaseHas('rka_budget_lines', ['id' => $nearDuplicate->id, 'status' => 'approved', 'approved_by' => null]);
        $this->assertDatabaseHas('rka_budget_lines', ['id' => $olderBudget->id, 'status' => 'draft', 'approved_by' => null]);
        $this->assertDatabaseHas('rka_budget_lines', ['id' => $foreignBudget->id, 'status' => 'draft', 'approved_by' => null]);
    }

    public function test_unit_budget_preparation_is_scoped_to_own_unit_and_requires_independent_finance(): void
    {
        $org = Organization::create(['name' => 'Scoped RKA', 'slug' => 'scoped-rka']);
        $a = \App\Models\RkaPlatform\Unit::create(['organization_id' => $org->id, 'code' => 'A', 'name' => 'Unit A']);
        $b = \App\Models\RkaPlatform\Unit::create(['organization_id' => $org->id, 'code' => 'B', 'name' => 'Unit B']);
        $cycle = Cycle::create(['organization_id' => $org->id, 'name' => 'RKA 2037', 'year' => 2037,
            'starts_on' => '2037-01-01', 'ends_on' => '2037-12-31',
            'settings' => ['budget_profile' => ['income_categories' => ['REV'], 'expense_categories' => ['COST']]]]);
        $unitManager = User::factory()->create();
        $finance = User::factory()->create();
        $guest = User::factory()->create();
        foreach ([[$unitManager, 'unit_manager', $a->id], [$finance, 'finance', null], [$guest, 'contributor', $a->id]] as [$who, $role, $unit]) {
            Membership::create(['organization_id' => $org->id, 'user_id' => $who->id, 'roles' => [$role], 'unit_id' => $unit, 'active' => true]);
        }
        $private = BudgetLine::create(['organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $b->id, 'category' => 'COST', 'name' => 'Anggaran privat B', 'amount' => '42.00', 'created_by' => $finance->id]);
        $page = Livewire::actingAs($unitManager)->test(RkaPlatformWorkspace::class)
            ->assertSee('Anggaran unit saya')->assertDontSee('Anggaran privat B')->assertDontSee('Pemetaan Akun dan Klasifikasi Jurnal')
            ->set('lineName', 'Anggaran A')->set('lineCategory', 'COST')->set('lineAmount', '15.00');
        $page->set('lineUnitId', $b->id)->call('addBudget')->assertForbidden();
        $page = Livewire::actingAs($unitManager)->test(RkaPlatformWorkspace::class)
            ->set('lineName', 'Anggaran A')->set('lineCategory', 'INVALID')->set('lineAmount', '15.00')
            ->call('addBudget')->assertHasErrors('lineCategory');
        $page->set('lineCategory', 'COST')->call('addBudget')->assertHasNoErrors()->assertSee('Anggaran A');
        $line = BudgetLine::where('name', 'Anggaran A')->sole();
        $this->assertSame($a->id, $line->unit_id);
        $this->assertSame($unitManager->id, $line->created_by);
        $this->assertSame('15.00', $line->amount);
        $this->assertSame('draft', $line->status);
        $page->call('approveBudget', $line->id)->assertForbidden();
        Livewire::actingAs($guest)->test(RkaPlatformWorkspace::class)
            ->assertDontSee('Anggaran unit saya')->call('addBudget')->assertForbidden();
        Livewire::actingAs($finance)->test(RkaPlatformWorkspace::class)
            ->call('focusBudgetReview', $line->id)->call('approveBudget', $line->id, \App\Services\RkaPlatform\FinancialApprovalService::reviewFingerprint($line->fresh(),$cycle->fresh()))->assertHasNoErrors();
        $this->assertSame('approved', $line->fresh()->status);
        $this->assertSame('draft', $private->fresh()->status);
        $this->assertSame(2, BudgetLine::count());
    }

}
