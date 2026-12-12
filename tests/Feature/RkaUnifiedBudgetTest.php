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

    public function test_workbench_category_tabs_context_columns_and_filtered_group_totals(): void
    {
        extract($this->fixture());
        $line=$this->line($cycle,$maker,$a);
        for ($i=0;$i<51;$i++) {
            $this->line($cycle,$maker,$a,['lineName'=>'Rincian '.$i,'lineAmount'=>'1.00','linePeriods'=>['2037-01'=>'1']]);
        }
        $this->line($cycle,$maker,$a,['lineName'=>'Capital QA','lineCategory'=>'CAPEX']);
        $this->line($cycle,$finance,$b,['lineName'=>'Private unit B','lineCategory'=>'UNCONFIGURED-PRIVATE']);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->assertSee('Kategori anggaran')->assertSee('Harga satuan')
            ->assertDontSee('UNCONFIGURED-PRIVATE')
            ->call('selectBudgetCategory','COST')->assertSet('categoryFilter','COST')
            ->assertSee('52 rincian sesuai filter')->assertDontSee('Capital QA')
            ->assertSee('81,00')->call('changePage',1)->assertSet('budgetPage',2)
            ->assertSee('81,00')->assertSee('Subtotal sesuai filter')
            ->call('toggleBudgetColumn','basis')->assertDontSee('Harga satuan')
            ->call('toggleBudgetColumn','months')->assertDontSee('Jan 2037');
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->assertSet('categoryFilter','COST')->assertSet('budgetColumns',[])
            ->call('openAuthor')->assertSet('lineCategory','COST')->assertSet('lineUnitId',$a->id)
            ->call('closeAuthor')->call('addChild',$line->id,true)
            ->assertSet('lineGroup','Operasional')->assertSet('lineSubgroup','IT')
            ->assertSet('lineCategory','COST')->assertSet('lineUnitId',$a->id)
            ->assertSet('lineName','')->assertSet('lineAmount','')->assertSee('Kelompok tujuan: Operasional / IT');
        $this->assertSame(54,BudgetLine::count(),'Add child prefills a form and does not create a financial parent.');
        $page->set('lineName','Anak baru QA')->set('lineAmount','12.50')->call('addBudget')->assertHasNoErrors();
        $child=BudgetLine::where('name','Anak baru QA')->sole();
        $this->assertSame($a->id,$child->unit_id);
        $this->assertSame('COST',$child->category);
        $this->assertSame('IT',$child->metadata['budget_detail']['subgroup']);
        $this->assertSame('12.50',$child->amount);
        $this->assertSame(55,BudgetLine::count());
        $page->call('closeAuthor')->call('addChild',$line->id,false)->assertSet('lineGroup','Operasional')->assertSet('lineSubgroup','');
        $other=BudgetLine::where('category','UNCONFIGURED-PRIVATE')->sole();
        Livewire::actingAs($maker)->test(RkaBudget::class)->call('addChild',$other->id)->assertNotFound();
        Livewire::actingAs($finance)->test(RkaBudget::class)->set('unitFilter',(string)$b->id)
            ->call('selectBudgetCategory','UNCONFIGURED-PRIVATE')->assertSee('Private unit B');
        Livewire::actingAs($finance)->test(RkaBudget::class)
            ->assertSet('unitFilter',(string)$b->id)->assertSet('categoryFilter','UNCONFIGURED-PRIVATE');
    }

    public function test_inline_row_updates_description_basis_and_schedule_atomically_and_preserves_metadata(): void
    {
        extract($this->fixture());
        $line=$this->line($cycle,$maker,$a,['lineCalculationMode'=>'quantity_price','lineQuantity'=>'3','lineUnitPrice'=>'10','lineMeasure'=>'paket']);
        $line->update(['metadata'=>array_merge($line->metadata,['legacy_entry_id'=>42,'test_provenance'=>'preserve'])]);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->call('beginInline',$line->id)
            ->assertSet('inlineRow',true)->assertSet('inlineFields.lineName','QA Internet')
            ->assertSee('Simpan baris')->assertSee('Volume baris')
            ->set('inlineFields.lineName','Internet diperbarui')
            ->set('inlineFields.lineAccountCode','0011')
            ->set('inlineFields.lineQuantity','4')
            ->set('inlineFields.lineUnitPrice','10')
            ->set('inlineFields.lineGroup','Operasional baru')
            ->set('inlineFields.lineSubgroup','IT baru')
            ->call('saveInline')->assertHasErrors('linePeriods');
        $this->assertSame('QA Internet',$line->fresh()->name);
        $this->assertSame('30.00',$line->fresh()->amount);
        $page->set('monthlyAmounts.2037-01','20')->call('saveInline')->assertHasNoErrors()->assertSet('inlineRow',false);
        $line->refresh();
        $this->assertSame('Internet diperbarui',$line->name);
        $this->assertSame('40.00',$line->amount);
        $this->assertSame('0011',$line->account_code);
        $this->assertSame('20.00',$line->period_amounts['2037-01']);
        $this->assertSame('4.0000',$line->metadata['budget_detail']['quantity']);
        $this->assertSame('IT baru',$line->metadata['budget_detail']['subgroup']);
        $this->assertSame(['2037-03'],$line->metadata['activity_months']);
        $this->assertSame(42,$line->metadata['legacy_entry_id']);
        $this->assertSame('preserve',$line->metadata['test_provenance']);
        $page->call('beginInline',$line->id)->set('inlineFields.lineName','Canceled')->call('cancelMonthly');
        $this->assertSame('Internet diperbarui',$line->fresh()->name);
        $page->call('beginInline',$line->id);
        $line->update(['name'=>'Changed independently']);
        $page->set('inlineFields.lineName','Stale')->call('saveInline')->assertHasErrors('budgetDraft');
        $this->assertSame('Changed independently',$line->fresh()->name);
        $page->call('cancelMonthly');
        app(FinancialApprovalService::class)->approveBudget($line->fresh(),$finance->id);
        $page->call('beginInline',$line->id)->assertHasErrors('budgetDraft');
        $other=$this->line($cycle,$finance,$b);
        $page->call('beginInline',$other->id)->assertNotFound();
        $cycle->update(['status'=>'closed']);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->assertDontSee('Edit baris');
        $page->call('beginInline',$line->id)->assertHasErrors('cycle');
    }

    public function test_inline_manual_amount_without_schedule_and_paste_derive_total_without_losing_activity(): void
    {
        extract($this->fixture());
        $line=$this->line($cycle,$maker,$a,['linePeriods'=>[]]);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->call('beginInline',$line->id)
            ->set('inlineFields.lineAmount','25.50')->call('saveInline')->assertHasNoErrors();
        $this->assertSame('25.50',$line->fresh()->amount);
        $this->assertNull($line->fresh()->period_amounts);
        $page->call('beginInline',$line->id)->set('pasteMonths',implode("\t",['10.25','21.75',...array_fill(0,10,'0')]))
            ->call('applyMonthPaste')->assertHasNoErrors()->assertSee('32,00')
            ->call('saveInline')->assertHasNoErrors();
        $this->assertSame('32.00',$line->fresh()->amount);
        $this->assertSame(['2037-03'],$line->fresh()->metadata['activity_months']);
    }

    public function test_deep_hierarchy_prefix_totals_and_detail_roundtrip(): void
    {
        extract($this->fixture());
        $one=$this->line($cycle,$maker,$a,['lineName'=>'Listrik aula','lineGroup'=>'Gedung','lineSubgroup'=>'Lantai 3 / Aula / Listrik']);
        $two=$this->line($cycle,$maker,$a,['lineName'=>'Kursi aula','lineGroup'=>'Gedung','lineSubgroup'=>'Lantai 3 / Aula / Perabot','lineAmount'=>'20','linePeriods'=>['2037-01'=>'20']]);
        $this->line($cycle,$maker,$a,['lineName'=>'Tangga','lineGroup'=>'Gedung','lineSubgroup'=>'Lantai 2','lineAmount'=>'5','linePeriods'=>['2037-01'=>'5']]);
        $this->line($cycle,$finance,$b,['lineName'=>'Private','lineGroup'=>'Gedung','lineSubgroup'=>'Lantai 3 / Aula']);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->assertSee('Tambah anak Aula')->assertSee('Tambah anak Listrik')->assertDontSee('Private')
            ->call('addChildAt',$one->id,3)->assertSet('lineGroup','Gedung')->assertSet('lineSubgroup','Lantai 3 / Aula');
        $lines=BudgetLine::where('unit_id',$a->id)->get();
        $totals=BudgetTableTotals::grouped($cycle,$lines,[$one]);
        $this->assertSame('55.00',$totals[BudgetTableTotals::key($one,['Gedung'])]['amount']);
        $this->assertSame('50.00',$totals[BudgetTableTotals::key($one,['Gedung','Lantai 3','Aula'])]['amount']);
        $this->assertSame('30.00',$totals[BudgetTableTotals::key($one,['Gedung','Lantai 3','Aula','Listrik'])]['amount']);
        $this->assertSame('30.00',$totals[BudgetTableTotals::key($one,['Gedung','Lantai 3','Aula'])]['months']['2037-01']);
        $file=$this->download(app(BudgetWorkbookExport::class)->download($cycle,$maker->id,null,true));
        $parsed=app(RkaDetailWorkbook::class)->read($file);
        $this->assertSame('55.00',$parsed['total']);
        $names=array_column($parsed['nodes'],'name');
        $this->assertContains('Lantai 3',$names);
        $this->assertContains('Aula',$names);
        $this->assertNotContains('Lantai 3 / Aula / Listrik',$names);
        $scope=app(BudgetDraftService::class)->scope($cycle,$finance->id,$b->id,true);
        // Use another empty category scope to check re-imported parent paths.
        $groupId=$parsed['groups'][0]['id'];
        $rows=app(\App\Services\RkaPlatform\DetailBudgetFormat::class)->rows($cycle,$scope,$file,[$groupId=>'CAPEX'],false);
        $this->assertSame('Lantai 3 / Aula / Listrik',collect($rows)->firstWhere('name','Listrik aula')['metadata']['budget_detail']['subgroup']);
    }

    public function test_batch_edit_paste_is_ordered_atomic_and_preserves_scope_and_provenance(): void
    {
        extract($this->fixture());
        $first=$this->line($cycle,$maker,$a,['lineName'=>'First']);
        $second=$this->line($cycle,$maker,$a,['lineName'=>'Second','lineCalculationMode'=>'quantity_price','lineQuantity'=>'3','lineUnitPrice'=>'10','lineMeasure'=>'paket']);
        $second->update(['metadata'=>array_merge($second->metadata,['legacy_entry_id'=>99])]);
        $private=$this->line($cycle,$finance,$b,['lineName'=>'Private']);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->set('batchSelected',[(string)$second->id,(string)$first->id])->call('beginBatch')
            ->assertHasNoErrors()->assertSet('batchIds',[$first->id,$second->id])
            ->assertSee('Tabel edit beberapa baris')->assertSee('Simpan semua baris');
        $initial=$page->get('batchRows');
        $page->set('batchPaste','10')->call('applyBatchPaste')->assertHasErrors('batchPaste')->assertSet('batchRows',$initial);
        $block=implode("\t",['15','20',...array_fill(0,10,'0')])."\r\n".implode("\t",['20','20',...array_fill(0,10,'0')]);
        $page->set('batchPaste',$block)->call('applyBatchPaste')->assertHasNoErrors()
            ->assertSet('batchRows.'.$first->id.'.months.2037-01','15.00')
            ->set('batchRows.'.$first->id.'.fields.lineName','First edited')
            ->call('saveBatch')->assertHasErrors('batch');
        $this->assertSame('First',$first->fresh()->name);
        $this->assertSame('30.00',$first->fresh()->amount);
        $this->assertSame('30.00',$second->fresh()->amount);
        $page->set('batchRows.'.$second->id.'.fields.lineQuantity','4')
            ->call('saveBatch')->assertHasNoErrors()->assertSet('batchIds',[]);
        $this->assertSame('First edited',$first->fresh()->name);
        $this->assertSame('35.00',$first->fresh()->amount);
        $this->assertSame('40.00',$second->fresh()->amount);
        $this->assertSame(['2037-03'],$second->fresh()->metadata['activity_months']);
        $this->assertSame(99,$second->fresh()->metadata['legacy_entry_id']);
        $page->set('batchSelected',[$first->id,$second->id])->call('beginBatch')
            ->set('batchRows.'.$first->id.'.fields.lineName','Do not persist');
        $second->update(['name'=>'Independent change']);
        $page->call('saveBatch')->assertHasErrors('batch')->call('cancelBatch');
        $this->assertSame('First edited',$first->fresh()->name);
        $this->assertSame('Independent change',$second->fresh()->name);
        $page->set('batchSelected',[$private->id])->call('beginBatch')->assertNotFound();
        app(FinancialApprovalService::class)->approveBudget($second->fresh(),$finance->id);
        Livewire::actingAs($maker)->test(RkaBudget::class)
            ->set('batchSelected',[$first->id,$second->id])->call('beginBatch')->assertHasErrors('budgetDraft');
        $cycle->update(['status'=>'closed']);
        Livewire::actingAs($maker)->test(RkaBudget::class)
            ->assertDontSee('Edit beberapa baris')->set('batchSelected',[$first->id])->call('beginBatch')->assertHasErrors('cycle');
    }

    public function test_spreadsheet_edit_page_add_and_save_atomically_with_locked_scope(): void
    {
        extract($this->fixture());
        $one=$this->line($cycle,$maker,$a,['lineName'=>'First']);
        $two=$this->line($cycle,$maker,$a,['lineName'=>'Approved']);
        app(FinancialApprovalService::class)->approveBudget($two,$finance->id);
        $private=$this->line($cycle,$finance,$b,['lineName'=>'Private']);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->call('beginSheet')
            ->assertHasNoErrors()->assertSet('sheetMode',true)->assertSet('batchIds',[$one->id])
            ->assertSee('Mode spreadsheet')->assertSee('Tambah baris')
            ->set('batchRows.'.$one->id.'.fields.lineSubgroup','IT / Lab')
            ->call('appendSheetRow',(string)$one->id)->assertHasNoErrors()
            ->assertSet('batchRows.new-1.fields.lineSubgroup','IT / Lab')
            ->assertSet('batchSnapshots.new-1.unit',$a->id)
            ->assertSet('batchSnapshots.new-1.category','COST')
            ->set('batchRows.'.$one->id.'.fields.lineName','Edited')
            ->call('saveBatch')->assertHasErrors('batch');
        $this->assertSame('First',$one->fresh()->name);
        $this->assertSame(3,BudgetLine::count());
        $page->set('batchRows.new-1.fields.lineName','New spreadsheet line')
            ->set('batchRows.new-1.fields.lineAccountCode','000123')
            ->set('batchRows.new-1.months.2037-01','15.50')
            ->set('batchRows.new-1.months.2037-02','20')
            ->set('batchRows.new-1.fields.lineUnitId',$b->id)
            ->set('batchRows.new-1.fields.lineCategory','CAPEX')
            ->call('saveBatch')->assertHasNoErrors()->assertSet('sheetMode',false);
        $new=BudgetLine::where('name','New spreadsheet line')->sole();
        $this->assertSame('35.50',$new->amount);
        $this->assertSame('000123',$new->account_code);
        $this->assertSame('COST',$new->category);
        $this->assertSame($a->id,$new->unit_id);
        $this->assertSame('draft',$new->status);
        $this->assertSame('IT / Lab',$new->metadata['budget_detail']['subgroup']);
        $this->assertSame('Edited',$one->fresh()->name);
        $this->assertSame(['2037-03'],$one->fresh()->metadata['activity_months']);
        $this->assertSame('approved',$two->fresh()->status);
        $this->assertSame('Private',$private->fresh()->name);
        $page->call('beginSheet')->call('appendSheetRow',(string)$one->id)
            ->call('discardSheetRow','new-1')->assertSet('batchIds',[$one->id,$new->id]);
        $page->call('cancelBatch')->assertSet('sheetMode',false);
        $this->assertSame(4,BudgetLine::count());
        $page->call('selectBudgetCategory','CAPEX')->call('beginSheet')
            ->assertSet('batchIds',['new-1'])->assertSet('batchSnapshots.new-1.category','CAPEX')
            ->call('discardSheetRow','new-1')->assertSet('sheetMode',false);
        $page->call('beginSheet')->set('batchRows.new-1.fields.lineName','Blocked')
            ->set('batchRows.new-1.fields.lineAmount','10');
        $cycle->update(['status'=>'closed']);
        $page->call('saveBatch')->assertHasErrors('batch');
        $this->assertSame(4,BudgetLine::count());
    }

    public function test_sheet_localized_numbers_and_extension_preserve_scope_and_atomic_save(): void
    {
        extract($this->fixture());
        $one=$this->line($cycle,$maker,$a,['lineName'=>'Source']);
        $other=$this->line($cycle,$finance,$b,['lineName'=>'Private']);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)->call('beginSheet')
            ->call('extendSheet',(string)$one->id,2)->assertHasNoErrors()
            ->assertSet('batchIds',[$one->id,'new-1','new-2'])
            ->assertSet('batchSnapshots.new-1.unit',$a->id)
            ->assertSet('batchSnapshots.new-2.category','COST')
            ->assertSet('batchRows.new-2.fields.lineSubgroup','IT')
            ->set('batchRows.new-1.fields.lineName','Nominal Indonesia')
            ->set('batchRows.new-1.fields.lineAccountCode','000123')
            ->set('batchRows.new-1.months.2037-01','1.500.000,50')
            ->set('batchRows.new-1.months.2037-02','2.000')
            ->set('batchRows.new-2.fields.lineName','Volume Indonesia')
            ->set('batchRows.new-2.fields.lineCalculationMode','quantity_price')
            ->set('batchRows.new-2.fields.lineQuantity','2,5')
            ->set('batchRows.new-2.fields.lineUnitPrice','1.200,50')
            ->set('batchRows.new-2.months.2037-01','3.001,25')
            ->set('batchRows.'.$one->id.'.months.2037-01','1,2,3')
            ->call('saveBatch')->assertHasErrors('batch');
        $this->assertSame(2,BudgetLine::count());
        $page->set('batchRows.'.$one->id.'.months.2037-01','10,00')
            ->call('saveBatch')->assertHasNoErrors()->assertSet('sheetMode',false);
        $local=BudgetLine::where('name','Nominal Indonesia')->sole();
        $this->assertSame('1502000.50',$local->amount);
        $this->assertSame('000123',$local->account_code);
        $this->assertSame($a->id,$local->unit_id);
        $calc=BudgetLine::where('name','Volume Indonesia')->sole();
        $this->assertSame('3001.25',$calc->amount);
        $this->assertSame('2.5000',$calc->metadata['budget_detail']['quantity']);
        $this->assertSame('1200.5000',$calc->metadata['budget_detail']['unit_price']);
        $this->assertSame('Private',$other->fresh()->name);
        $this->assertSame('30.00',$one->fresh()->amount);
        $this->assertSame('1500.00',\App\Support\RkaDecimal::sheetInput('1.500','amount'));
        $this->assertSame('1.5000',\App\Support\RkaDecimal::sheetInput('1.500','volume',4));
        try {
            \App\Support\RkaDecimal::input('1.500.000,50','amount');
            $this->fail('Strict API/import parser must not change.');
        } catch (ValidationException) { $this->assertTrue(true); }
    }

    public function test_sheet_page_size_preference_and_extension_limit(): void
    {
        extract($this->fixture());
        $one=$this->line($cycle,$maker,$a);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->assertSet('budgetPageSize',50)->call('setBudgetPageSize',100)
            ->assertSet('budgetPageSize',100)->assertSet('budgetPage',1);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->assertSet('budgetPageSize',100)->call('beginSheet')
            ->call('extendSheet',(string)$one->id,99)->assertHasNoErrors();
        $this->assertCount(100,$page->get('batchIds'));
        $page->call('extendSheet',(string)$one->id,1)->assertHasErrors('batch');
        $this->assertCount(100,$page->get('batchIds'));
        $this->assertSame(1,BudgetLine::count());
        $page->call('cancelBatch')->assertSet('sheetMode',false)
            ->call('setBudgetPageSize',25)->assertSet('budgetPageSize',25);
        Livewire::actingAs($maker)->test(RkaBudget::class)->assertSet('budgetPageSize',25)
            ->call('setBudgetPageSize',500)->assertStatus(422);
    }

    public function test_duplicate_complete_group_only_prepares_new_drafts_and_preserves_activity(): void
    {
        extract($this->fixture());
        $one=$this->line($cycle,$maker,$a,['lineName'=>'Internet','lineSubgroup'=>'IT / Lab']);
        $two=$this->line($cycle,$maker,$a,['lineName'=>'Printer','lineSubgroup'=>'IT / Lab / Printer']);
        $outside=$this->line($cycle,$maker,$a,['lineName'=>'Other','lineSubgroup'=>'Office']);
        $private=$this->line($cycle,$finance,$b,['lineName'=>'Private','lineSubgroup'=>'IT / Lab']);
        app(FinancialApprovalService::class)->approveBudget($two,$finance->id);
        $page=Livewire::actingAs($maker)->test(RkaBudget::class)
            ->set('budgetDraftSearch','Internet')->call('duplicateSheetGroup',$one->id,2)
            ->assertHasNoErrors()->assertSet('sheetMode',true)
            ->assertSet('batchIds',['new-1','new-2'])
            ->assertSet('batchRows.new-1.fields.lineSubgroup','IT (Salinan) / Lab')
            ->assertSet('batchRows.new-2.fields.lineSubgroup','IT (Salinan) / Lab / Printer');
        $this->assertSame(4,BudgetLine::count());
        $page->call('saveBatch')->assertHasNoErrors();
        $this->assertSame(6,BudgetLine::count());
        $copies=BudgetLine::where('id','>',$private->id)->get();
        $this->assertTrue($copies->every(fn($line)=>$line->status==='draft' && $line->unit_id===$a->id && $line->created_by===$maker->id));
        $this->assertSame(['2037-03'],$copies->first()->metadata['activity_months']);
        $this->assertSame('approved',$two->fresh()->status);
        $this->assertSame('IT / Lab',$one->fresh()->metadata['budget_detail']['subgroup']);
        $page->call('duplicateSheetGroup',$one->id,2)->assertSet('batchRows.new-1.fields.lineSubgroup','IT (Salinan 2) / Lab')->call('cancelBatch');
        $this->assertSame(6,BudgetLine::count());
    }

    public function test_review_mode_is_finance_only_and_lists_independent_drafts(): void
    {
        extract($this->fixture());
        $independent=$this->line($cycle,$maker,$a,['lineName'=>'Ready for review']);
        $own=$this->line($cycle,$finance,$a,['lineName'=>'Own draft']);
        $history=$this->line($cycle,$maker,$a,['lineName'=>'Previously edited']);
        $history->update(['metadata'=>array_merge($history->metadata,['draft_makers'=>[$finance->id]])]);
        $approved=$this->line($cycle,$maker,$a,['lineName'=>'Already approved']);
        app(FinancialApprovalService::class)->approveBudget($approved,$finance->id);
        $page=Livewire::actingAs($finance)->test(RkaBudget::class)
            ->call('setReviewMode',true)->assertSet('budgetView','detail')->assertSet('reviewMode',true)
            ->assertCanSeeTableRecords([$independent])->assertCanNotSeeTableRecords([$own,$history,$approved])
            ->assertTableActionHidden('editDraft',$independent)->assertTableActionHidden('duplicateDraft',$independent)
            ->assertDontSee('Tambah rincian')->assertTableActionVisible('approveDraft',$independent);
        $page->callTableAction('approveDraft',$independent)->assertHasNoActionErrors();
        $this->assertSame('approved',$independent->fresh()->status);
        $page->call('setReviewMode',false)->assertSet('budgetView','monthly')->assertSee('Tambah rincian');
        Livewire::actingAs($maker)->test(RkaBudget::class)->assertDontSee('Tinjau draf')->call('setReviewMode',true)->assertForbidden();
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
