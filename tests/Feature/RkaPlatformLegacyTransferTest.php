<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaPlatformWorkspace;
use App\Models\{Akun, RkaCategory, RkaEntry, Unit as LegacyUnit, User};
use App\Models\RkaPlatform\{BudgetLine, Cycle, Membership, Organization, Unit};
use App\Services\RkaPlatform\{BudgetImportReview, BudgetSummaryService, LegacyBudgetTransfer};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RkaPlatformLegacyTransferTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('superadmin','web'));
        $finance = User::factory()->create();
        $org = Organization::create(['name'=>'Mapping fixture','slug'=>'mapping-fixture']);
        foreach ([[$admin,'owner'],[$finance,'finance']] as [$user,$role]) {
            Membership::create(['organization_id'=>$org->id,'user_id'=>$user->id,'roles'=>[$role],'active'=>true]);
        }
        $target = Unit::create(['organization_id'=>$org->id,'name'=>'Unit tujuan','code'=>'A']);
        $other = Unit::create(['organization_id'=>$org->id,'name'=>'Unit lain','code'=>'B']);
        $cycle = Cycle::create(['organization_id'=>$org->id,'name'=>'RKA 2037','year'=>2037,
            'starts_on'=>'2037-01-01','ends_on'=>'2037-12-31',
            'settings'=>['budget_profile'=>['income_categories'=>['REV'],'expense_categories'=>['COST']]]]);
        $source = LegacyUnit::create(['nama'=>'Unit lama']);
        $category = RkaCategory::where('code','investment')->firstOrFail();
        $account = Akun::create(['nama'=>'0042']);
        $base = ['category_id'=>$category->id,'unit_nama'=>(string)$source->id];
        $parent = RkaEntry::create($base + ['uraian'=>'Program','is_parent'=>true]);
        $sub = RkaEntry::create($base + ['uraian'=>'Acara','is_parent'=>true,'parent_id'=>$parent->id]);
        $leaf = RkaEntry::create($base + ['uraian'=>'Market Day','parent_id'=>$sub->id,'nomor_akun'=>(string)$account->id,
            'volume'=>'7','harga_satuan'=>'1.25','satuan'=>'paket','januari'=>'5','februari'=>'3.75']);
        $withoutPlan = RkaEntry::create($base + ['uraian'=>'Tanpa alokasi','parent_id'=>$parent->id,'volume'=>'2','harga_satuan'=>'5']);
        return compact('admin','finance','org','target','other','cycle','source','category','account','parent','sub','leaf','withoutPlan');
    }

    private function invalid(callable $callback, string $class = ValidationException::class): void
    {
        try { $callback(); $this->fail('Unexpected legacy transfer.'); }
        catch (\Throwable $e) { $this->assertInstanceOf($class,$e); }
    }

    public function test_active_legacy_mapping_preserves_leaves_exact_amounts_and_independent_review(): void
    {
        extract($this->fixture());
        $service = app(LegacyBudgetTransfer::class);
        $before = DB::table('rka_entries')->orderBy('id')->get()->toJson();
        $mapping = ['sourceUnit'=>(string)$source->id,'sourceCategory'=>(string)$category->id,
            'targetUnit'=>(string)$target->id,'targetCategory'=>'COST'];
        $page = Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class)
            ->set('legacyMapping',$mapping)->call('previewLegacyMapping')->assertHasNoErrors();
        $preview = $page->get('legacyMappingPreview');
        $this->assertSame(2,$preview['count']);
        $this->assertSame(2,$preview['parents']);
        $this->assertSame('18.75',$preview['total']);
        $this->assertSame(1,$preview['unscheduled']);
        $this->assertSame('0042',$preview['accounts'][$account->id]);
        $this->assertSame(0,BudgetLine::count());
        $this->assertSame(0,DB::table('rka_legacy_cutovers')->count());
        $this->assertSame($before,DB::table('rka_entries')->orderBy('id')->get()->toJson());
        $page->call('transferLegacyBudget')->assertHasErrors('legacyMapping');
        $this->assertSame(0,DB::table('rka_legacy_cutovers')->count());
        $page->set('legacyMappingConfirmed',true)->call('transferLegacyBudget')->assertHasNoErrors();
        $this->assertSame(2,BudgetLine::count());
        $line = BudgetLine::where('name','Market Day')->sole();
        $this->assertSame('8.75',$line->amount);
        $this->assertSame('0042',$line->account_code);
        $this->assertSame('5.00',$line->period_amounts['2037-01']);
        $this->assertSame('3.75',$line->period_amounts['2037-02']);
        $this->assertSame('Program',$line->metadata['budget_detail']['group']);
        $this->assertSame('Acara',$line->metadata['budget_detail']['subgroup']);
        $this->assertSame($leaf->id,$line->metadata['legacy_entry_id']);
        $this->assertSame($target->id,$line->unit_id);
        $this->assertSame('draft',$line->status);
        $this->assertNull(BudgetLine::where('name','Tanpa alokasi')->sole()->period_amounts);
        $this->assertSame($before,DB::table('rka_entries')->orderBy('id')->get()->toJson());
        $this->assertSame(1,DB::table('rka_audit_events')->where('action','budget.legacy_imported')->count());
        $review = app(BudgetImportReview::class);
        $this->assertCount(0,$review->preview($cycle,$admin->id,$target->id)['lines']);
        $work = $review->preview($cycle,$finance->id,$target->id);
        $this->assertSame(['COST'=>'18.75'],$work['totals']);
        $this->assertSame(2,$review->approve($cycle,$finance->id,$target->id,$work['fingerprint']));
        $this->assertSame('18.75',app(BudgetSummaryService::class)->preview($cycle,BudgetSummaryService::profileFor($cycle))['cost']);
        $this->invalid(fn () => $service->preview($cycle,$admin->id,$source->id,$category->id,$other->id,'COST'));
        $this->assertSame(2,BudgetLine::count());
    }

    public function test_explicit_destination_survives_batched_source_changes_and_preview_is_invalidated(): void
    {
        extract($this->fixture());
        // Livewire may send nested changes in a different order from the UI selection order.
        $page=Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class)
            ->set('legacyMapping.targetUnit',(string)$target->id)
            ->set('legacyMapping.targetCategory','COST')
            ->set('legacyMapping.sourceCategory',(string)$category->id)
            ->set('legacyMapping.sourceUnit',(string)$source->id)
            ->assertSet('legacyMapping.targetUnit',(string)$target->id)
            ->assertSet('legacyMapping.targetCategory','COST')
            ->call('previewLegacyMapping')->assertHasNoErrors()
            ->assertSet('legacyMappingPreview.total','18.75');
        $page->set('legacyMappingConfirmed',true)
            ->set('legacyMapping.targetUnit',(string)$other->id)
            ->assertSet('legacyMappingPreview',[])
            ->assertSet('legacyMappingConfirmed',false)
            ->call('transferLegacyBudget')->assertHasErrors('legacyMapping')
            ->call('previewLegacyMapping')->assertHasNoErrors()
            ->assertSet('legacyMappingPreview.target_unit',$other->name);
        $this->assertSame(0,BudgetLine::count());
        $this->assertSame(0,DB::table('rka_legacy_cutovers')->count());
        // Explicit scope navigation still suggests the adopted unit.
        $target->update(['attributes'=>['legacy_unit_id'=>$source->id]]);
        $page->call('selectLegacyScope',$source->id,$category->id)
            ->assertSet('legacyMapping.targetUnit',(string)$target->id)
            ->assertSet('legacyMappingPreview',[])
            ->assertSet('legacyMappingConfirmed',false);
    }

    public function test_invalid_mapping_stale_source_and_occupied_target_never_write(): void
    {
        extract($this->fixture());
        $service = app(LegacyBudgetTransfer::class);
        $this->invalid(fn () => $service->preview($cycle,$finance->id,$source->id,$category->id,$target->id,'COST'),AuthorizationException::class);
        $this->invalid(fn () => $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'REV'));
        $preview = $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST');
        $leaf->update(['uraian'=>'Market Day edited']);
        $this->invalid(fn () => $service->transfer($cycle,$admin->id,$source->id,$category->id,$target->id,'COST',$preview['fingerprint'],true));
        $this->assertSame(0,BudgetLine::count());
        DB::table('rka_entries')->where('id',$parent->id)->update(['total'=>'99.00']);
        $this->invalid(fn () => $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST'));
        DB::table('rka_entries')->where('id',$parent->id)->update(['total'=>'18.75']);
        DB::table('rka_entries')->where('id',$leaf->id)->update(['nomor_akun'=>'999999']);
        $this->invalid(fn () => $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST'));
        DB::table('rka_entries')->where('id',$leaf->id)->update(['nomor_akun'=>(string)$account->id]);
        $withoutPlan->refresh()->update(['januari'=>'1.00']);
        $this->invalid(fn () => $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST'));
        $withoutPlan->refresh()->update(['januari'=>'0.00']);
        $preview = $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST');
        $existing = BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$target->id,
            'category'=>'COST','name'=>'Existing','amount'=>'9.00','created_by'=>$finance->id]);
        $this->invalid(fn () => $service->transfer($cycle,$admin->id,$source->id,$category->id,$target->id,'COST',$preview['fingerprint'],true));
        $this->assertSame(1,BudgetLine::count());
        $this->assertSame('9.00',$existing->fresh()->amount);
        $this->assertSame(0,DB::table('rka_audit_events')->where('action','budget.legacy_imported')->count());
        $this->assertSame(0,DB::table('rka_legacy_cutovers')->count());
    }

    public function test_confirmed_cutover_blocks_every_legacy_mutation_but_not_other_scopes_or_draft_correction(): void
    {
        extract($this->fixture());
        $service = app(LegacyBudgetTransfer::class);
        $drafts = app(\App\Services\RkaPlatform\BudgetDraftService::class);
        $approval = app(\App\Services\RkaPlatform\FinancialApprovalService::class);
        $review = app(BudgetImportReview::class);
        $legacyOther = LegacyUnit::create(['nama'=>'Legacy lain']);
        $otherLine = RkaEntry::create(['category_id'=>$category->id,'unit_nama'=>(string)$legacyOther->id,
            'uraian'=>'Tetap bisa diubah','volume'=>'1','harga_satuan'=>'2']);
        $preloaded = $leaf->fresh();
        $preview = $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST');
        $this->assertSame(2,$service->transfer($cycle,$admin->id,$source->id,$category->id,$target->id,'COST',$preview['fingerprint'],true));
        $this->assertDatabaseHas('rka_legacy_cutovers', [
            'source_unit_id'=>$source->id,'source_category_id'=>$category->id,'cycle_id'=>$cycle->id,
            'target_unit_id'=>$target->id,'source_fingerprint'=>$preview['fingerprint'],
        ]);
        $before = DB::table('rka_entries')->where('unit_nama',(string)$source->id)->orderBy('id')->get()->toJson();
        $this->invalid(fn () => $preloaded->update(['volume'=>'8']));
        $this->invalid(fn () => $leaf->fresh()->update(['januari'=>'1.00']));
        $this->invalid(fn () => $leaf->fresh()->delete());
        $this->invalid(fn () => $parent->fresh()->update(['uraian'=>'Changed group']));
        $this->invalid(fn () => $withoutPlan->fresh()->update(['parent_id'=>null,'unit_nama'=>(string)$legacyOther->id]));
        $this->invalid(fn () => $otherLine->fresh()->update(['unit_nama'=>(string)$source->id]));
        $this->invalid(fn () => RkaEntry::create(['category_id'=>$category->id,'unit_nama'=>(string)$source->id,'uraian'=>'New','volume'=>'1','harga_satuan'=>'1']));
        $this->invalid(fn () => RkaEntry::create(['category_id'=>$category->id,'unit_nama'=>'0'.$source->id,'uraian'=>'Alias','volume'=>'1','harga_satuan'=>'1']));
        $this->invalid(fn () => $leaf->replicate(['document_number','origin_id','origin_source','origin_snapshot','migration_issues','migration_hash'])->save());
        $this->assertSame($before,DB::table('rka_entries')->where('unit_nama',(string)$source->id)->orderBy('id')->get()->toJson());
        $otherLine->refresh()->update(['volume'=>'3']);
        $this->assertSame('6.00',$otherLine->fresh()->total);
        $salary = RkaCategory::where('code','salary')->firstOrFail();
        $this->assertNotNull(RkaEntry::create(['category_id'=>$salary->id,'unit_nama'=>(string)$source->id,'uraian'=>'Kategori lain','total'=>'5']));
        $this->actingAs($admin);
        $this->assertTrue(\App\Filament\Resources\RkaResource::canView($leaf->fresh()));
        $this->assertFalse(\App\Filament\Resources\RkaResource::canEdit($leaf->fresh()));
        $this->assertFalse(\App\Filament\Resources\RkaResource::canDelete($leaf->fresh()));
        $this->assertTrue(\App\Filament\Resources\RkaResource::canEdit($otherLine->fresh()));
        $this->assertArrayNotHasKey($source->id,\App\Support\RkaEntryAccess::writableUnits($category->id));
        $this->assertArrayHasKey($legacyOther->id,\App\Support\RkaEntryAccess::writableUnits($category->id));
        $this->invalid(fn () => app(\App\Services\RkaConsolidation::class)->import(), \RuntimeException::class);
        $this->invalid(fn () => app(\App\Services\RkaConsolidation::class)->assertRollbackSafe(), \RuntimeException::class);
        $migration = require database_path('migrations/2026_12_08_000004_create_rka_legacy_cutovers.php');
        $this->invalid(fn () => $migration->down(), \RuntimeException::class);
        $this->invalid(fn () => $cycle->delete(), \Illuminate\Database\QueryException::class);
        $line = BudgetLine::where('name','Market Day')->sole();
        $oldHash = $drafts->fingerprint($line);
        $oldKey = $line->metadata['budget_import_key'];
        $this->invalid(fn () => $drafts->editable($cycle,User::factory()->create()->id,$line->id),AuthorizationException::class);
        $page = Livewire::actingAs($finance)->test(RkaPlatformWorkspace::class)
            ->call('beginBudgetDraftEdit',$line->id)->assertHasNoErrors()
            ->assertSet('lineName','Market Day')->assertSet('lineQuantity','7.0000')
            ->set('lineQuantity','8')->set('linePeriods',['2037-01'=>'5.00','2037-02'=>'5.00'])
            ->call('addBudget')->assertHasNoErrors()->assertSet('editBudgetDraftId',null);
        $line->refresh();
        $this->assertSame('10.00',$line->amount);
        $this->assertSame($finance->id,$line->created_by);
        $this->assertSame($oldKey,$line->metadata['budget_import_key']);
        $this->assertSame($leaf->id,$line->metadata['legacy_entry_id']);
        $this->assertSame([$admin->id,$finance->id],$line->metadata['draft_makers']);
        $this->assertSame('draft',$line->status);
        $this->invalid(fn () => $drafts->update($cycle,$finance->id,$line->id,$oldHash,[]));
        $this->invalid(fn () => $approval->approveBudget($line,$finance->id),AuthorizationException::class);
        $this->invalid(fn () => $approval->approveBudget($line,$admin->id),AuthorizationException::class);
        $this->assertCount(0,$review->preview($cycle,$admin->id,$target->id)['lines']);
        $this->assertCount(1,$review->preview($cycle,$finance->id,$target->id)['lines']);
        $third = User::factory()->create();
        Membership::create(['organization_id'=>$org->id,'user_id'=>$third->id,'roles'=>['finance'],'active'=>true]);
        $this->invalid(fn () => $approval->approveBudget($line,$third->id,$oldHash));
        $freshReview = $review->preview($cycle,$third->id,$target->id);
        $this->assertSame(['COST'=>'20.00'],$freshReview['totals']);
        $this->assertSame(2,$review->approve($cycle,$third->id,$target->id,$freshReview['fingerprint']));
        $this->assertSame('approved',$line->fresh()->status);
        $this->invalid(fn () => $drafts->editable($cycle,$finance->id,$line->id));
        $this->assertSame(1,DB::table('rka_audit_events')->where('action','budget.draft_updated')->count());
    }

    public function test_explicit_investment_mapping_is_required_and_cutover_classification_cannot_be_reversed(): void
    {
        extract($this->fixture());
        $manual=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$other->id,
            'category'=>'COST','name'=>'Review stale','amount'=>'2.00','created_by'=>$admin->id]);
        $imported=BudgetLine::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,'unit_id'=>$other->id,
            'category'=>'COST','name'=>'Review impor stale','amount'=>'3.00','created_by'=>$admin->id,
            'metadata'=>['budget_import_key'=>'test-review-stale']]);
        $approval=app(\App\Services\RkaPlatform\FinancialApprovalService::class);
        $review=app(BudgetImportReview::class);
        $oldSingle=$approval->reviewFingerprint($manual->fresh(),$cycle->fresh());
        $oldBulk=$review->preview($cycle,$finance->id,$other->id)['fingerprint'];
        $page=Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class)
            ->set('budgetIncomeCategories','REV')->set('budgetExpenseCategories','COST, CAPEX')
            ->set('budgetInvestmentMode','split')->set('budgetInvestmentCategories','REV')
            ->call('saveBudgetProfile')->assertHasErrors('budgetProfileJson')
            ->set('budgetInvestmentCategories','CAPEX')->call('saveBudgetProfile')->assertHasNoErrors();
        $cycle->refresh();
        $this->assertSame(['CAPEX'],BudgetSummaryService::profileFor($cycle)['investment_categories']);
        $this->invalid(fn () => $approval->approveBudget($manual,$finance->id,$oldSingle));
        $this->invalid(fn () => $review->approve($cycle,$finance->id,$other->id,$oldBulk));
        $this->assertSame('draft',$manual->fresh()->status);
        $this->assertSame('draft',$imported->fresh()->status);
        $service=app(LegacyBudgetTransfer::class);
        // A custom legacy spending category has no hardcoded investment meaning.
        $custom=RkaCategory::create(['name'=>'Pengadaan khusus','code'=>'custom_equipment','direction'=>'expense',
            'calculation_mode'=>'quantity_price','document_prefix'=>'CUS','sort_order'=>100]);
        RkaEntry::create(['category_id'=>$custom->id,'unit_nama'=>(string)$source->id,
            'uraian'=>'Peralatan khusus','nomor_akun'=>(string)$account->id,'volume'=>'1','harga_satuan'=>'5']);
        $customPreview=$service->preview($cycle,$admin->id,$source->id,$custom->id,$target->id,'CAPEX');
        $this->assertSame('5.00',$customPreview['total']);
        $this->invalid(fn () => $service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST'));
        $preview=$service->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'CAPEX');
        $this->assertSame(2,$service->transfer($cycle,$admin->id,$source->id,$category->id,$target->id,'CAPEX',$preview['fingerprint'],true));
        $page->set('budgetInvestmentMode','none')->call('saveBudgetProfile')->assertHasErrors('budgetProfileJson');
        $this->assertSame(['CAPEX'],BudgetSummaryService::profileFor($cycle->fresh())['investment_categories']);
        $page->set('budgetInvestmentMode','unclassified')->call('saveBudgetProfile')->assertHasErrors('budgetProfileJson');
        $review=app(BudgetImportReview::class);
        $work=$review->preview($cycle,$finance->id,$target->id);
        $review->approve($cycle,$finance->id,$target->id,$work['fingerprint']);
        $summary=app(BudgetSummaryService::class)->preview($cycle,BudgetSummaryService::profileFor($cycle));
        $this->assertSame('0.00',$summary['cost']);
        $this->assertSame('18.75',$summary['investment']);
        $page->set('budgetInvestmentMode','unclassified')->call('saveBudgetProfile')->assertHasErrors('budgetProfileJson');
        $this->assertSame(['CAPEX'],BudgetSummaryService::profileFor($cycle->fresh())['investment_categories']);
    }

}
