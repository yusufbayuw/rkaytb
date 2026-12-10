<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaBudget;
use App\Models\RkaPlatform\{BudgetLine,Cycle,Membership,Organization,Unit};
use App\Models\User;
use App\Services\RkaDetailWorkbook;
use App\Services\RkaPlatform\{BudgetDraftService,BudgetSpreadsheetImporter,BudgetTableTotals,BudgetWorkbookExport,BudgetYearCopy,FinancialApprovalService};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\{Spreadsheet,IOFactory};
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use Tests\TestCase;

class RkaUnifiedBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $this->withoutVite();
        $org=Organization::create(['name'=>'Unified QA','slug'=>'unified-qa']);
        $a=Unit::create(['organization_id'=>$org->id,'name'=>'Unit A','code'=>'A']);
        $b=Unit::create(['organization_id'=>$org->id,'name'=>'Unit B','code'=>'B']);
        $cycle=$this->cycle($org,2037);
        $maker=User::factory()->create();
        $finance=User::factory()->create();
        $guest=User::factory()->create();
        foreach ([[$maker,'unit_manager',$a->id],[$finance,'finance',null],[$guest,'contributor',$a->id]] as [$user,$role,$unit]) {
            Membership::create(['organization_id'=>$org->id,'user_id'=>$user->id,'roles'=>[$role],'unit_id'=>$unit,'active'=>true]);
        }
        return compact('org','a','b','cycle','maker','finance','guest');
    }

    private function cycle(Organization $org,int $year): Cycle
    {
        return Cycle::create(['organization_id'=>$org->id,'name'=>'RKA '.$year,'year'=>$year,'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31',
            'settings'=>['budget_profile'=>['income_categories'=>['REV'],'expense_categories'=>['COST','CAPEX'],'investment_categories'=>['CAPEX']]]]);
    }

    private function line(Cycle $cycle,User $actor,Unit $unit,array $fields=[]): BudgetLine
    {
        return app(BudgetDraftService::class)->create($cycle,$actor->id,array_replace([
            'lineUnitId'=>$unit->id,'lineName'=>'QA Internet','lineCategory'=>'COST','lineGroup'=>'Operasional','lineSubgroup'=>'IT',
            'lineAccountCode'=>'0042','lineCalculationMode'=>'manual','lineAmount'=>'30.00','linePeriods'=>[$cycle->year.'-01'=>'10',$cycle->year.'-02'=>'20'],
            'lineActivityMode'=>'explicit','lineActivityMonths'=>[$cycle->year.'-03'],
        ],$fields));
    }

    private function workbook(array $rows): UploadedFile
    {
        $book=new Spreadsheet();
        $sheet=$book->getActiveSheet()->setTitle('Detail');
        foreach ([RkaDetailWorkbook::headers(),...$rows] as $r=>$row) foreach ($row as $c=>$value) {
            $sheet->setCellValueExplicit([$c+1,$r+1],(string)$value,DataType::TYPE_STRING);
        }
        $path=tempnam(sys_get_temp_dir(),'rka-unified-');
        try {
            IOFactory::createWriter($book,'Xlsx')->save($path);
            return UploadedFile::fake()->createWithContent('detail.xlsx',file_get_contents($path));
        } finally { $book->disconnectWorksheets(); unlink($path); }
    }

    private function download($response): UploadedFile
    {
        ob_start();
        try {
            $response->sendContent();
            return UploadedFile::fake()->createWithContent('anggaran.xlsx',(string)ob_get_contents());
        } finally { ob_end_clean(); }
    }

    private function reject(callable $operation,string $message): void
    {
        try { $operation(); $this->fail('Unsafe operation accepted'); }
        catch (ValidationException $e) { $this->assertStringContainsString($message,implode(' ',collect($e->errors())->flatten()->all())); }
    }

    public function test_same_data_three_views_scope_pagination_and_preference(): void
    {
        extract($this->fixture());
        $line=$this->line($cycle,$maker,$a);
        $this->line($cycle,$finance,$b,['lineName'=>'Private Unit B']);
        for ($i=0;$i<51;$i++) $this->line($cycle,$maker,$a,['lineName'=>'QA Row '.$i,'lineAmount'=>'1.00','linePeriods'=>[]]);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->assertSee('Tabel anggaran bulanan')->assertSee('QA Internet')->assertDontSee('Private Unit B')
            ->assertSee('52 rincian sesuai filter')
            ->call('setBudgetView','detail')->assertSee('Tabel rincian anggaran')->assertSee('Harga satuan')
            ->call('setBudgetView','summary')->assertSee('Ringkasan anggaran')->assertSee('81,00')->assertSee('51')
            ->call('setBudgetView','monthly')->call('changePage',1)->assertSet('budgetPage',2)
            ->set('budgetDraftSearch','QA Internet')->assertSet('budgetPage',1)->assertSee('1 rincian sesuai filter')
            ->call('setBudgetView','detail');
        Livewire::actingAs($maker)->test(RkaBudget::class)->assertSet('budgetView','detail');
        $this->assertSame(53,BudgetLine::count());
        $this->actingAs($maker)->get(RkaBudget::getUrl())->assertOk();
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        session()->invalidate();
        $this->actingAs($guest)->get(RkaBudget::getUrl())->assertForbidden();
        Livewire::actingAs($finance)->test(RkaBudget::class)->set('unitFilter',(string)$b->id)->assertSee('Private Unit B')
            ->set('unitFilter',(string)$a->id)->assertDontSee('Private Unit B');
    }

    public function test_native_detail_table_actions_keep_scope_and_stale_approval_guard(): void
    {
        extract($this->fixture());
        $line=$this->line($cycle,$maker,$a);
        $private=$this->line($cycle,$finance,$b,['lineName'=>'Other unit private']);
        $ownerPage=Livewire::actingAs($maker)->test(RkaBudget::class)->call('setBudgetView','detail');
        $ownerPage->assertCanSeeTableRecords([$line])->assertCanNotSeeTableRecords([$private])
            ->assertTableActionHidden('approveDraft',$line)
            ->callTableAction('editDraft',$line)->assertSet('editBudgetDraftId',$line->id)
            ->call('closeAuthor');
        $review=Livewire::actingAs($finance)->test(RkaBudget::class)->call('setBudgetView','detail');
        $review->assertCanSeeTableRecords([$line,$private])->assertTableActionHidden('approveDraft',$private)
            ->mountTableAction('approveDraft',$line)
            ->assertTableActionDataSet(['fingerprint'=>FinancialApprovalService::reviewFingerprint($line->fresh(),$cycle->fresh())]);
        $line->update(['name'=>'Changed after modal']);
        $review->callMountedTableAction()->assertHasErrors('budget');
        $this->assertSame('draft',$line->fresh()->status);
        $review->unmountTableAction()->mountTableAction('approveDraft',$line->fresh())->callMountedTableAction()->assertHasNoActionErrors();
        $this->assertSame('approved',$line->fresh()->status);
        $this->assertSame('draft',$private->fresh()->status);
    }

    public function test_month_edit_paste_uses_existing_draft_and_independent_approval(): void
    {
        extract($this->fixture());
        $line=$this->line($cycle,$maker,$a);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->call('beginMonthly',$line->id)
            ->assertSet('monthlyAmounts.2037-01','10.00')
            ->set('pasteMonths',implode("\t",['11.25','22.75',...array_fill(0,10,'0')]))
            ->call('applyMonthPaste')->assertHasNoErrors()->assertSee('34,00')
            ->call('saveMonthly')->assertHasNoErrors()->assertSet('monthlyEditId',null);
        $line->refresh();
        $this->assertSame('34.00',$line->amount);
        $this->assertSame('11.25',$line->period_amounts['2037-01']);
        $this->assertSame(['2037-03'],$line->metadata['activity_months']);
        $this->assertSame('IT',$line->metadata['budget_detail']['subgroup']);
        $this->assertTrue($line->isMaker($maker->id));
        $page->call('beginMonthly',$line->id);
        $line->update(['name'=>'Changed independently']);
        $page->set('monthlyAmounts.2037-01','12.25')->call('saveMonthly')->assertHasErrors('budgetDraft');
        $this->assertSame('34.00',$line->fresh()->amount);
        $page->call('cancelMonthly')->call('duplicateLine',$line->id)->assertSet('lineName','Changed independently (Salinan)')
            ->assertSet('lineAmount','34.00')->assertSet('editBudgetDraftId',null);
        $this->assertSame(1,BudgetLine::count(),'Duplicate only prefills the form.');
        app(FinancialApprovalService::class)->approveBudget($line->fresh(),$finance->id);
        $page->call('beginMonthly',$line->id)->assertHasErrors('budgetDraft');
        $this->assertSame('approved',$line->fresh()->status);
        $private=$this->line($cycle,$finance,$b,['lineName'=>'Private']);
        Livewire::actingAs($maker)->test(RkaBudget::class)->call('beginMonthly',$private->id)->assertNotFound();
        $cycle->update(['status'=>'closed']);
        Livewire::actingAs($maker)->test(RkaBudget::class)->assertSee('Anggaran hanya dapat dibaca')->assertDontSee('Tambah rincian');
    }

    public function test_quantity_calculation_is_not_silently_replaced_by_monthly_edit(): void
    {
        extract($this->fixture());
        $line=$this->line($cycle,$maker,$a,['lineCalculationMode'=>'quantity_price','lineQuantity'=>'3','lineUnitPrice'=>'10','lineMeasure'=>'paket']);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->call('beginMonthly',$line->id)
            ->set('monthlyAmounts.2037-01','11')->call('saveMonthly')->assertHasErrors('monthlyAmounts');
        $this->assertSame('30.00',$line->fresh()->amount);
        $page->set('monthlyAmounts.2037-02','19')->call('saveMonthly')->assertHasNoErrors();
        $this->assertSame('3.0000',$line->fresh()->metadata['budget_detail']['quantity']);
    }

    public function test_detail_import_preview_and_full_xlsx_roundtrip_on_workspace_only(): void
    {
        extract($this->fixture());
        $file=$this->workbook([
            [1,'','','RKA unit QA'],[2,1,'','COST'],[3,2,'0042','Induk langsung','10','20'],
            [4,3,'0042','Anak','5','15'],[5,1,'','CAPEX'],[6,5,'0001','Pengadaan','20'],
        ]);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->call('openImport')
            ->set('budgetImportFormat','detail')->set('budgetFile',$file)
            ->call('inspectDetailImport')->assertHasNoErrors()->assertSee('Induk langsung')
            ->assertSet('detailMapping.2','COST')->assertSet('detailMapping.5','CAPEX')
            ->call('previewBudgetImport')->assertHasErrors('budgetFile');
        $this->assertSame(0,BudgetLine::count());
        $page->set('acceptDetailMixed',true)->call('previewBudgetImport')->assertHasNoErrors()
            ->assertSee('3 rincian untuk Unit A')->call('commitBudgetImport')->assertHasNoErrors();
        $this->assertSame(3,BudgetLine::count());
        $this->assertSame(0,\App\Models\RkaEntry::count());
        $direct=BudgetLine::where('name','Induk langsung (Anggaran langsung)')->sole();
        $this->assertSame('30.00',$direct->amount);
        $this->assertSame('0042',$direct->account_code);
        $this->assertSame('Induk langsung',$direct->metadata['budget_detail']['group']);
        $import=app(BudgetSpreadsheetImporter::class);
        $this->reject(fn()=>$import->preview($cycle,$maker->id,null,$file,[2=>'COST',5=>'CAPEX'],true),'sudah memiliki anggaran');
        $export=app(BudgetWorkbookExport::class);
        $complete=$this->download($export->download($cycle,$maker->id,null,true));
        $parsed=app(RkaDetailWorkbook::class)->read($complete);
        $this->assertSame('70.00',$parsed['total']);
        $this->assertSame([],$parsed['mixed']);
        $preview=$import->preview($cycle,$finance->id,$b->id,$complete);
        $this->assertSame(['CAPEX'=>'20.00','COST'=>'50.00'],$preview['totals']);
        $this->assertSame(3,$import->commit($cycle,$finance->id,$b->id,$complete,$preview['fingerprint']));
        $this->assertSame(6,BudgetLine::count());
        $this->assertSame('0042',BudgetLine::where('unit_id',$b->id)->where('name','Anak')->sole()->account_code);
    }

    public function test_copy_prior_approved_year_and_export_incomplete_plan_safely(): void
    {
        extract($this->fixture());
        $prior=$this->cycle($org,2036);
        $approved=$this->line($prior,$maker,$a);
        app(FinancialApprovalService::class)->approveBudget($approved,$finance->id);
        $this->line($prior,$maker,$a,['lineName'=>'Not yet approved']);
        $copy=app(BudgetYearCopy::class);
        $this->assertSame(1,$copy->copy($cycle,$maker->id,null));
        $new=BudgetLine::where('cycle_id',$cycle->id)->sole();
        $this->assertSame('draft',$new->status);
        $this->assertNull($new->approved_by);
        $this->assertSame('10.00',$new->period_amounts['2037-01']);
        $this->assertSame(['2037-03'],$new->metadata['activity_months']);
        $this->assertSame($approved->id,$new->metadata['copied_from_line_id']);
        $this->reject(fn()=>$copy->copy($cycle,$maker->id,null),'sudah memiliki anggaran');
        $this->line($cycle,$maker,$a,['lineName'=>'Unscheduled','linePeriods'=>[]]);
        $totals=BudgetTableTotals::visible($cycle,BudgetLine::where('cycle_id',$cycle->id)->get());
        $this->assertSame('60.00',$totals['amount']);
        $this->assertNull($totals['months']);
        $export=app(BudgetWorkbookExport::class);
        $this->reject(fn()=>$export->download($cycle,$maker->id,null,true),'belum memiliki rencana');
        $file=$this->download($export->download($cycle,$maker->id,null));
        $preview=app(BudgetSpreadsheetImporter::class)->preview($cycle,$finance->id,$b->id,$file);
        $this->assertSame(2,$preview['count']);
        $this->assertSame(['COST'=>'60.00'],$preview['totals']);
    }
}
