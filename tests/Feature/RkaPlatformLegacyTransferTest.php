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
        $this->assertSame($before,DB::table('rka_entries')->orderBy('id')->get()->toJson());
        $page->call('transferLegacyBudget')->assertHasErrors('legacyMapping');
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
    }
}
