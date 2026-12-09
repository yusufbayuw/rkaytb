<?php

namespace Tests\Feature;

use App\Models\RkaPlatform\{Organization, Unit, Cycle, BudgetLine, SharedPool};
use App\Services\RkaPlatform\BudgetSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RkaPlatformBudgetSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_white_label_budget_summary_is_preview_only_and_does_not_double_count_shared_cost(): void
    {
        $org = Organization::create(['name' => 'Generic Company', 'slug' => 'generic-company']);
        $unit = Unit::create(['organization_id' => $org->id, 'code' => 'U-1', 'name' => 'Department One']);
        $cycle = Cycle::create([
            'organization_id' => $org->id, 'name' => 'Annual Budget', 'year' => 2033,
            'starts_on' => '2033-01-01', 'ends_on' => '2033-12-31',
        ]);
        BudgetLine::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $unit->id, 'category' => 'REV_CUSTOM', 'name' => 'Income',
            'amount' => '101.50', 'status' => 'approved',
        ]);
        BudgetLine::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $unit->id, 'category' => 'COST_CUSTOM', 'name' => 'Direct Cost',
            'amount' => '41.25', 'status' => 'approved',
        ]);
        BudgetLine::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'unit_id' => $unit->id, 'category' => 'COST_CUSTOM', 'name' => 'Unapproved',
            'amount' => '900.00', 'status' => 'draft',
        ]);
        SharedPool::create([
            'organization_id' => $org->id, 'cycle_id' => $cycle->id,
            'code' => 'POOL-1', 'name' => 'Shared Office Cost',
            'amount' => '500.00', 'method' => 'equal',
        ]);

        $result = app(BudgetSummaryService::class)->preview($cycle, [
            'income_categories' => ['REV_CUSTOM'],
            'expense_categories' => ['COST_CUSTOM'],
        ]);

        $this->assertSame('101.50', $result['income']);
        $this->assertSame('41.25', $result['cost']);
        $this->assertSame('60.25', $result['surplus_before_sharing']);
        $this->assertSame('60.25', $result['rows'][0]['surplus_before_sharing']);
        $this->assertSame('PREVIEW_ONLY', $result['status']);
        $this->assertSame(1, $result['pending_lines']);
        $this->assertSame(1, $result['shared_pools']);
    }

    public function test_profile_reads_legacy_settings_without_mutating_them_and_prefers_new_key(): void
    {
        $old = ['income_categories' => ['OLD_REV'], 'expense_categories' => ['OLD_COST']];
        $new = ['income_categories' => ['NEW_REV'], 'expense_categories' => ['NEW_COST']];
        $cycle = new Cycle(['settings' => ['kpi_profile' => $old]]);
        $before = $cycle->settings;
        $this->assertSame($old, BudgetSummaryService::profileFor($cycle));
        $this->assertSame($before, $cycle->settings);
        $cycle->settings = ['kpi_profile' => $old, 'budget_profile' => $new];
        $this->assertSame($new, BudgetSummaryService::profileFor($cycle));
        $this->assertNull(BudgetSummaryService::profileFor(null));
        $cycle->settings = ['kpi_profile' => $old, 'budget_profile' => null];
        $this->assertNull(BudgetSummaryService::profileFor($cycle));
    }

    public function test_profile_disallows_overlapping_income_and_expense_categories(): void
    {
        $this->expectException(ValidationException::class);
        app(BudgetSummaryService::class)->validateProfile([
            'income_categories' => ['CATEGORY-A'],
            'expense_categories' => ['CATEGORY-A'],
        ]);
    }

    public function test_investment_classification_is_optional_or_an_explicit_unique_subset_of_expense_categories(): void
    {
        $service=app(BudgetSummaryService::class);
        $base=['income_categories'=>['REV'],'expense_categories'=>['COST','CAPEX']];
        $service->validateProfile($base);
        $this->assertFalse($service::separatesInvestment($base));
        $none=$base+['investment_categories'=>[]];
        $service->validateProfile($none);
        $this->assertTrue($service::separatesInvestment($none));
        $this->assertFalse($service::isInvestment($none,'CAPEX'));
        $split=$base+['investment_categories'=>['CAPEX']];
        $service->validateProfile($split);
        $this->assertTrue($service::isInvestment($split,'CAPEX'));
        $this->assertFalse($service::isInvestment($split,'COST'));
        foreach ([null,['REV'],['CAPEX','CAPEX'],['UNKNOWN'],['code'=>'CAPEX'],[1],[['CAPEX']]] as $invalid) {
            try {
                $service->validateProfile($base+['investment_categories'=>$invalid]);
                $this->fail('Invalid investment classification accepted.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('budgetProfileJson',$e->errors());
            }
        }
    }

}
