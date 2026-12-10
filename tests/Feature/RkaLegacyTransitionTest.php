<?php

namespace Tests\Feature;

use App\Filament\Pages\{RkaBudget,RkaPlatformWorkspace};
use App\Filament\Resources\{AkunResource,RkaCategoryResource,RkaResource,UnitResource};
use App\Models\{Akun,RkaCategory,RkaEntry,Setting,Unit as LegacyUnit,User};
use App\Models\RkaPlatform\{BudgetLine,Cycle,Membership,Organization,Unit};
use App\Services\RkaPlatform\{BudgetDraftService,BudgetSummaryService,FinancialApprovalService,LegacyBudgetTransfer,LegacyMasterSetup,LegacyTransition};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RkaLegacyTransitionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->withoutVite();
        $org=Organization::create(['name'=>'Transition QA','slug'=>'transition-qa']);
        $other=Organization::create(['name'=>'Other QA','slug'=>'transition-other']);
        $admin=User::factory()->create()->assignRole(Role::findOrCreate('superadmin','web'));
        $finance=User::factory()->create();
        $guest=User::factory()->create();
        $target=Unit::create(['organization_id'=>$org->id,'code'=>'TARGET','name'=>'Unit tujuan']);
        $otherTarget=Unit::create(['organization_id'=>$org->id,'code'=>'OTHER','name'=>'Unit lain']);
        foreach ([[$admin,$org,'owner',null],[$admin,$other,'owner',null],[$finance,$org,'finance',null],[$finance,$other,'finance',null],
            [$guest,$org,'unit_manager',$target->id]] as [$person,$tenant,$role,$unit]) {
            Membership::create(['organization_id'=>$tenant->id,'user_id'=>$person->id,'roles'=>[$role],'unit_id'=>$unit,'active'=>true]);
        }
        $cycle=$this->cycle($org,2037);
        $otherCycle=$this->cycle($other,2037);
        $source=LegacyUnit::create(['nama'=>'Unit sumber']);
        $category=RkaCategory::where('code','investment')->sole();
        $entry=$this->entry($source,$category);
        return compact('org','other','admin','finance','guest','target','otherTarget','cycle','otherCycle','source','category','entry');
    }

    private function cycle(Organization $org,int $year,bool $configured=true): Cycle
    {
        return Cycle::create(['organization_id'=>$org->id,'name'=>'RKA '.$year,'year'=>$year,'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31',
            'settings'=>$configured?['budget_profile'=>['income_categories'=>['REV'],'expense_categories'=>['COST']]]:[]]);
    }

    private function entry(LegacyUnit $unit,RkaCategory $category): RkaEntry
    {
        return RkaEntry::create(['category_id'=>$category->id,'unit_nama'=>(string)$unit->id,
            'uraian'=>'Anggaran contoh','volume'=>'2','harga_satuan'=>'5','januari'=>'10']);
    }

    private function reject(callable $action,string $class=ValidationException::class): void
    {
        try { $action(); $this->fail('Unsafe transition accepted'); }
        catch (\Throwable $e) { $this->assertInstanceOf($class,$e); }
    }

    public function test_adopt_units_once_reuses_existing_mapping_and_keeps_source_unchanged(): void
    {
        extract($this->fixture());
        $service=app(LegacyMasterSetup::class);
        $old=LegacyUnit::count();
        $this->reject(fn()=>$service->adoptUnit($org->id,$finance->id,$source->id,$target->id),AuthorizationException::class);
        $before=LegacyUnit::findOrFail($source->id)->getAttributes();
        $page=Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class)
            ->set('legacyMasterUnitId',$source->id)->set('legacyMasterTargetUnitId',$target->id)
            ->call('adoptLegacyUnit')->assertHasNoErrors()
            ->assertSet('legacyMapping.targetUnit',(string)$target->id)->assertSee('terhubung ke unit lama');
        $this->assertSame($source->id,$target->fresh()->attributes['legacy_unit_id']);
        $this->assertSame($target->id,$service->adoptUnit($org->id,$admin->id,$source->id,null)->id);
        $this->assertSame(2,Unit::where('organization_id',$org->id)->count());
        $this->reject(fn()=>$service->adoptUnit($org->id,$admin->id,$source->id,$otherTarget->id));
        $this->reject(fn()=>$service->adoptUnit($other->id,$admin->id,$source->id,null));
        $transfer=app(LegacyBudgetTransfer::class);
        $this->reject(fn()=>$transfer->preview($cycle,$admin->id,$source->id,$category->id,$otherTarget->id,'COST'));
        $p=$transfer->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST');
        $this->assertSame('10.00',$p['total']);
        $newSource=LegacyUnit::create(['nama'=>'Unit baru']);
        $new=$service->adoptUnit($org->id,$admin->id,$newSource->id,null);
        $this->assertSame('unit-baru',$new->code);
        $this->assertSame($new->id,$service->adoptUnit($org->id,$admin->id,$newSource->id,null)->id);
        $duplicate=LegacyUnit::create(['nama'=>'Unit lain']);
        $this->reject(fn()=>$service->adoptUnit($org->id,$admin->id,$duplicate->id,null));
        $this->assertSame($old+2,LegacyUnit::count());
        $this->assertSame($before,LegacyUnit::findOrFail($source->id)->getAttributes());
    }

    public function test_native_master_unit_table_only_reads_selected_organization_for_managers(): void
    {
        extract($this->fixture());
        $private=Unit::create(['organization_id'=>$other->id,'code'=>'PRIVATE','name'=>'Private other organization']);
        $page=Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class);
        $page->assertCanSeeTableRecords([$target,$otherTarget])->assertCanNotSeeTableRecords([$private])
            ->searchTable($target->name)->assertCanSeeTableRecords([$target])->assertCanNotSeeTableRecords([$otherTarget])
            ->call('selectOrganization',$other->id)->assertCanSeeTableRecords([$private])
            ->assertCanNotSeeTableRecords([$target]);
        $page=Livewire::actingAs($guest)->test(RkaPlatformWorkspace::class);
        $this->assertSame(0,$page->instance()->getTableRecords()->count());
    }

    public function test_category_defaults_are_explicit_and_role_navigation_is_scoped(): void
    {
        extract($this->fixture());
        $cycle=$this->cycle($org,2038,false);
        $page=Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class)
            ->call('selectCycle',$cycle->id)->assertSee('Pintasan pekerjaan RKA')
            ->assertSeeHtml('href="#rka-master"')->assertSeeHtml('href="#rka-legacy"')
            ->call('loadLegacyCategories')->assertHasNoErrors()
            ->assertSet('budgetInvestmentMode','unclassified');
        $profile=json_decode($page->get('budgetProfileJson'),true,512,JSON_THROW_ON_ERROR);
        $this->assertContains('investment',$profile['expense_categories']);
        $this->assertNull(BudgetSummaryService::profileFor($cycle->fresh()));
        $page->set('budgetInvestmentMode','split')->set('budgetInvestmentCategories','investment')
            ->call('saveBudgetProfile')->assertHasNoErrors();
        $this->assertSame(['investment'],BudgetSummaryService::profileFor($cycle->fresh())['investment_categories']);
        $page->call('loadLegacyCategories')->assertHasErrors('budgetProfileJson');
        $page->set('cycleName','RKA 2039')->set('cycleYear',2039)->set('cycleStart','2039-01-01')->set('cycleEnd','2039-12-31')
            ->call('createCycle')->assertHasNoErrors();
        $new=Cycle::where('organization_id',$org->id)->where('year',2039)->sole();
        $this->assertSame(BudgetSummaryService::profileFor($cycle->fresh()),BudgetSummaryService::profileFor($new));
        Livewire::actingAs($guest)->test(RkaPlatformWorkspace::class)
            ->assertSee('Pintasan pekerjaan RKA')->assertDontSeeHtml('href="#rka-master"')
            ->assertDontSeeHtml('href="#rka-legacy"')->assertDontSeeHtml('href="#rka-journal"')
            ->assertDontSee('Status transisi RKA lama');
        $this->reject(fn()=>app(LegacyTransition::class)->report($org->id,$guest->id),AuthorizationException::class);
    }

    public function test_archive_waits_for_all_scopes_and_independent_approval_then_preserves_read_access(): void
    {
        extract($this->fixture());
        $source2=LegacyUnit::create(['nama'=>'Unit sumber organisasi kedua']);
        $entry2=$this->entry($source2,$category);
        $target2=Unit::create(['organization_id'=>$other->id,'code'=>'OTHER-ORG','name'=>'Tujuan organisasi kedua']);
        $service=app(LegacyTransition::class);
        $transfer=app(LegacyBudgetTransfer::class);
        $report=$service->report($org->id,$admin->id);
        $this->assertSame(2,$report['counts']['pending']);
        $this->assertFalse($report['ready']);
        $this->reject(fn()=>$service->archive($org->id,$admin->id,$report['fingerprint'],true));
        $this->assertFalse(Setting::flag(1));
        foreach ([[$cycle,$source,$target],[$otherCycle,$source2,$target2]] as [$c,$s,$t]) {
            $p=$transfer->preview($c,$admin->id,$s->id,$category->id,$t->id,'COST');
            $this->assertSame(1,$transfer->transfer($c,$admin->id,$s->id,$category->id,$t->id,'COST',$p['fingerprint'],true));
        }
        $report=$service->report($org->id,$admin->id);
        $this->assertSame(2,$report['counts']['review']);
        $this->assertFalse($report['ready']);
        $line=BudgetLine::where('cycle_id',$cycle->id)->sole();
        app(FinancialApprovalService::class)->approveBudget($line,$finance->id);
        $report=$service->report($org->id,$admin->id);
        $this->assertSame(1,$report['counts']['review']);
        $this->assertSame(1,$report['counts']['verified']);
        $this->reject(fn()=>$service->archive($org->id,$admin->id,$report['fingerprint'],true));
        app(FinancialApprovalService::class)->approveBudget(BudgetLine::where('cycle_id',$otherCycle->id)->sole(),$finance->id);
        $ready=$service->report($org->id,$admin->id);
        $this->assertTrue($ready['ready']);
        $this->assertSame(2,$ready['counts']['verified']);
        $this->reject(fn()=>$service->archive($org->id,$admin->id,$report['fingerprint'],true));
        $this->reject(fn()=>$service->archive($org->id,$admin->id,$ready['fingerprint'],false));
        $page=Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class)->call('inspectLegacyTransition')->assertHasNoErrors()
            ->assertSee('Arsipkan RKA Lama')->assertSet('legacyTransition.ready',true);
        $page->set('legacyArchiveConfirmed',true)->call('archiveLegacy')->assertHasNoErrors()
            ->assertSee('RKA lama sudah diarsipkan');
        $this->assertTrue(Setting::flag(1));
        $this->assertTrue($service->archived());
        $this->assertFalse(RkaResource::shouldRegisterNavigation());
        $this->assertFalse(UnitResource::shouldRegisterNavigation());
        $this->assertFalse(AkunResource::shouldRegisterNavigation());
        $this->assertFalse(RkaCategoryResource::shouldRegisterNavigation());
        $this->assertTrue(RkaResource::canView($entry));
        $this->assertFalse(RkaResource::canEdit($entry));
        $this->assertFalse(UnitResource::canCreate());
        $this->assertFalse(UnitResource::canEdit($source));
        $this->assertFalse(UnitResource::canDeleteAny());
        $this->assertFalse(RkaCategoryResource::canEdit($category));
        $this->reject(fn()=>$this->entry($source,$category));
        $this->reject(fn()=>$entry->fresh()->delete());
        $this->assertSame(2,RkaEntry::count());
        $this->assertSame('10.00',$entry2->fresh()->total);
        $this->assertSame(1,DB::table('rka_audit_events')->where('action','legacy.archive_finalized')->count());
        // Old global lock must not interfere with new-year Workspace authoring.
        $new=$this->cycle($org,2038);
        $created=app(BudgetDraftService::class)->create($new,$admin->id,['lineUnitId'=>$target->id,'lineName'=>'RKA baru',
            'lineCategory'=>'COST','lineCalculationMode'=>'manual','lineAmount'=>'5']);
        $this->assertSame('5.00',$created->amount);
        $legacyOnly=User::factory()->create(['unit_id'=>$source->id]);
        $this->actingAs($legacyOnly);
        $this->assertTrue(RkaResource::shouldRegisterNavigation());
        $this->assertSame('Arsip RKA',RkaResource::getNavigationLabel());
        $this->assertFalse(RkaResource::canEdit($entry));
        // A temporary unlock and new scope must not reuse a stale global archive decision.
        $this->actingAs($admin);
        Setting::findOrFail(1)->update(['valbool'=>false]);
        $extra=LegacyUnit::create(['nama'=>'Unit belum dialihkan']);
        $this->entry($extra,$category);
        Setting::findOrFail(1)->update(['valbool'=>true]);
        $this->assertFalse($service->archived());
        $this->assertTrue(RkaResource::shouldRegisterNavigation());
        $this->assertSame(1,$service->report($org->id,$admin->id)['counts']['pending']);
        $this->assertFalse(RkaResource::canEdit($entry));
    }

    public function test_provenance_damage_blocks_archiving_and_stale_state_clears_on_context_switch(): void
    {
        extract($this->fixture());
        $transfer=app(LegacyBudgetTransfer::class);
        $p=$transfer->preview($cycle,$admin->id,$source->id,$category->id,$target->id,'COST');
        $transfer->transfer($cycle,$admin->id,$source->id,$category->id,$target->id,'COST',$p['fingerprint'],true);
        $line=BudgetLine::sole();
        app(FinancialApprovalService::class)->approveBudget($line,$finance->id);
        $service=app(LegacyTransition::class);
        $this->assertTrue($service->report($org->id,$admin->id)['ready']);
        $metadata=$line->fresh()->metadata;
        $line->update(['metadata'=>array_merge($metadata,['legacy_source_hash'=>'invalid'])]);
        $report=$service->report($org->id,$admin->id);
        $this->assertSame(1,$report['counts']['blocked']);
        $this->reject(fn()=>$service->archive($org->id,$admin->id,$report['fingerprint'],true));
        $this->assertFalse(Setting::flag(1));
        $line->update(['metadata'=>$metadata]);
        $page=Livewire::actingAs($admin)->test(RkaPlatformWorkspace::class)
            ->call('inspectLegacyTransition')->set('legacyArchiveConfirmed',true)
            ->call('selectOrganization',$other->id)->assertSet('legacyTransition',[])->assertSet('legacyArchiveConfirmed',false)
            ->call('archiveLegacy')->assertHasErrors('legacyArchive');
        $this->assertFalse(Setting::flag(1));
    }
}
