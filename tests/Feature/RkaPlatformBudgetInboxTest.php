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
            ->call('approveBudget', $target->id)
            ->call('selectCycle', $older->id)->assertSet('reviewBudgetId', null);

        $this->assertDatabaseHas('rka_budget_lines', ['id' => $target->id, 'status' => 'approved', 'approved_by' => $reviewer->id]);
        $this->assertDatabaseHas('rka_budget_lines', ['id' => $nearDuplicate->id, 'status' => 'approved', 'approved_by' => null]);
        $this->assertDatabaseHas('rka_budget_lines', ['id' => $olderBudget->id, 'status' => 'draft', 'approved_by' => null]);
        $this->assertDatabaseHas('rka_budget_lines', ['id' => $foreignBudget->id, 'status' => 'draft', 'approved_by' => null]);
    }
}
