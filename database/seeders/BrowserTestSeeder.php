<?php

namespace Database\Seeders;

use App\Models\{Akun, Rka, RkaConsumable, RkaGaji, RkaMaintenance, RkaOperasional, RkaPendapatan, Setting, Unit, User};
use App\Models\RkaPlatform\{BudgetLine, Cycle, Membership, Organization, SharedPool, Unit as OrganizationUnit};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class BrowserTestSeeder extends Seeder
{
    public function run(): void
    {
        if (!app()->environment('testing', 'browser-testing') || DB::getDefaultConnection() !== 'sqlite' ||
            basename(DB::connection()->getDatabaseName()) !== 'rka_browser.sqlite') {
            throw new \RuntimeException('Browser fixtures require the isolated rka_browser.sqlite test database.');
        }
        DB::transaction(function () {
        Setting::initializeDefaults();
        \App\Support\StandardPermissions::sync();
        \Spatie\Permission\Models\Permission::findOrCreate('Keep:Browser', 'web');
        // Keep the synthetic event inside the log viewer's rolling date window.
        $logFixture = storage_path('logs/browser-plugin-fixture.log');
        $logLine = '['.now()->format('Y-m-d H:i:s').'] browser-testing.ERROR: Browser plugin log'.PHP_EOL;
        if (file_put_contents($logFixture, $logLine) !== strlen($logLine)) {
            throw new \RuntimeException('Could not write the isolated browser log fixture.');
        }
        $password = Hash::make('Browser-test-password-2026!');
        $a = Unit::create(['nama' => 'Unit Uji A']);
        $b = Unit::create(['nama' => 'Unit Uji B']);
        $account = Akun::create(['nama' => 'Akun Uji']);
        $admin = User::create(['name' => 'Administrator Uji', 'email' => 'admin@example.test', 'password' => $password]);
        $admin->assignRole(Role::findOrCreate('superadmin', 'web'));
        $finance = User::create(['name' => 'Keuangan Uji', 'email' => 'finance@example.test', 'password' => $password, 'unit_id' => $a->id]);
        $finance->assignRole(Role::findOrCreate('admin-keuangan', 'web'));
        User::create(['name' => 'Pengguna Unit A', 'email' => 'unit-a@example.test', 'password' => $password, 'unit_id' => $a->id]);
        User::create(['name' => 'Pengguna Unit B', 'email' => 'unit-b@example.test', 'password' => $password, 'unit_id' => $b->id]);
        $member = User::create(['name' => 'Anggota Organisasi A', 'email' => 'member@example.test', 'password' => $password]);
        $reviewer = User::create(['name' => 'Reviewer Uji', 'email' => 'reviewer@example.test', 'password' => $password]);
        foreach ([Rka::class, RkaMaintenance::class, RkaConsumable::class, RkaOperasional::class, RkaPendapatan::class] as $model) {
            foreach ([$a, $b] as $unit) {
                $root = $model::create(['uraian' => 'Anggaran '.$unit->nama, 'unit_nama' => (string) $unit->id, 'is_parent' => true]);
                $model::create(['uraian' => 'Rincian '.$unit->nama, 'unit_nama' => (string) $unit->id, 'parent_id' => $root->id,
                    'is_parent' => false, 'is_detail' => true, 'volume' => 2, 'harga_satuan' => 1250.5, 'januari' => 2501,
                    'nomor_akun' => (string) $account->id]);
            }
        }
        foreach ([$a, $b] as $unit) RkaGaji::create(['uraian' => 'Gaji '.$unit->nama, 'unit_nama' => (string) $unit->id,
            'is_detail' => true, 'total' => 2501, 'januari' => 2501, 'nomor_akun' => (string) $account->id]);
        $root = Rka::where('unit_nama', $a->id)->where('is_parent', true)->firstOrFail();
        $rows = [];
        for ($i = 0; $i < 500; $i++) $rows[] = ['uraian' => 'Pagination '.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'unit_nama' => (string) $a->id, 'parent_id' => $root->id, 'is_parent' => false, 'is_detail' => true,
            'volume' => 0, 'harga_satuan' => 0, 'total' => 0, 'nomor_akun' => (string) $account->id,
            'created_at' => now(), 'updated_at' => now()];
        // Zero-value fixture rows preserve the root's financial aggregate.
        DB::table('rkas')->insert($rows);
        app(\App\Services\RkaConsolidation::class)->import();
        foreach (['A', 'B'] as $suffix) {
            $org = Organization::create(['name' => 'Organisasi Uji '.$suffix, 'brand_name' => 'Organisasi Uji '.$suffix,
                'slug' => 'organization-'.$suffix, 'currency' => 'IDR', 'locale' => 'id', 'timezone' => 'Asia/Jakarta']);
            Membership::create(['organization_id' => $org->id, 'user_id' => $admin->id, 'roles' => ['owner'], 'active' => true]);
            if ($suffix === 'A') {
                Membership::create(['organization_id' => $org->id, 'user_id' => $member->id, 'roles' => ['owner'], 'active' => true]);
                Membership::create(['organization_id' => $org->id, 'user_id' => $reviewer->id, 'roles' => ['finance', 'reviewer'], 'active' => true]);
            }
            $unit = OrganizationUnit::create(['organization_id' => $org->id, 'code' => 'UNIT-'.$suffix, 'name' => 'Unit Organisasi '.$suffix]);
            $cycle = Cycle::create(['organization_id' => $org->id, 'name' => 'Siklus Uji '.$suffix, 'year' => 2026,
                'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'settings' => ['sharing_unit_approval_policy' => 'impact_based']]);
            BudgetLine::create(['organization_id' => $org->id, 'cycle_id' => $cycle->id, 'unit_id' => $unit->id,
                'name' => 'Anggaran Platform '.$suffix, 'account_code' => 'EXPENSE', 'category' => 'expense', 'amount' => 2501]);
        }
        // Separate synthetic tenant so recent-list padding cannot affect other browser scenarios.
        $reviewOrg = Organization::create(['name' => 'Organisasi Uji Inbox', 'slug' => 'budget-inbox-uji']);
        $reviewMaker = User::create(['name' => 'Penyusun Inbox Uji', 'email' => 'inbox-maker@example.test', 'password' => $password]);
        $reviewUser = User::create(['name' => 'Keuangan Inbox Uji', 'email' => 'inbox-reviewer@example.test', 'password' => $password]);
        Membership::create(['organization_id' => $reviewOrg->id, 'user_id' => $reviewMaker->id, 'roles' => ['owner'], 'active' => true]);
        Membership::create(['organization_id' => $reviewOrg->id, 'user_id' => $reviewUser->id, 'roles' => ['finance'], 'active' => true]);
        $reviewUnit = OrganizationUnit::create(['organization_id' => $reviewOrg->id, 'code' => 'INBOX-A', 'name' => 'Unit Inbox A']);
        $otherUnit = OrganizationUnit::create(['organization_id' => $reviewOrg->id, 'code' => 'INBOX-B', 'name' => 'Unit Inbox B']);
        Cycle::create(['organization_id' => $reviewOrg->id, 'name' => 'Siklus Inbox Lama', 'year' => 2025,
            'starts_on' => '2025-01-01', 'ends_on' => '2025-12-31']);
        // Stateful browser retries must not read amounts or pending revisions written by a failed attempt.
        foreach (['desktop' => 2023, 'mobile' => 2024] as $viewport => $year) {
            $retryCycle = Cycle::create([
                'organization_id' => $reviewOrg->id, 'name' => 'Siklus Ulang '.$viewport, 'year' => $year,
                'starts_on' => $year.'-01-01', 'ends_on' => $year.'-12-31',
                'settings' => ['budget_profile' => ['income_categories' => ['INCOME'],
                    'expense_categories' => ['operasional'], 'sharing_already_in_expense' => false]],
            ]);
            foreach ([[$reviewUnit, 'Pagu revisi fiktif ', '250000.00'], [$otherUnit, 'Tujuan transfer fiktif ', '100000.00']] as [$unit, $name, $amount]) {
                BudgetLine::create([
                    'organization_id' => $reviewOrg->id, 'cycle_id' => $retryCycle->id, 'unit_id' => $unit->id,
                    'category' => 'operasional', 'name' => $name.$viewport, 'amount' => $amount,
                    'status' => 'approved', 'created_by' => $reviewMaker->id, 'approved_by' => $reviewUser->id,
                ]);
            }
        }
        // Imported rows must not change the recent-list fixture used by independent inbox scenarios.
        Cycle::create(['organization_id' => $reviewOrg->id, 'name' => 'Siklus Impor Uji', 'year' => 2022,
            'starts_on' => '2022-01-01', 'ends_on' => '2022-12-31',
            'settings' => ['budget_profile' => ['income_categories' => ['INCOME'],
                'expense_categories' => ['operasional'], 'sharing_already_in_expense' => false]]]);
        $reviewCycle = Cycle::create(['organization_id' => $reviewOrg->id, 'name' => 'Siklus Inbox Aktif', 'year' => 2026,
            'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31',
            'settings' => ['budget_profile' => ['income_categories' => ['INCOME'],
                'expense_categories' => ['operasional', 'tunjangan', 'fixture-expense'], 'sharing_already_in_expense' => false]]]);
        // One independent pool per viewport and retry; no test changes another attempt's baseline.
        foreach (['desktop', 'mobile', 'desktop-retry', 'mobile-retry'] as $viewport) {
            SharedPool::create([
                'organization_id' => $reviewOrg->id, 'cycle_id' => $reviewCycle->id,
                'code' => 'POOL-'.$viewport, 'name' => 'Biaya bersama fiktif '.$viewport,
                'amount' => '120000.00', 'method' => 'weighted',
                'drivers' => [$reviewUnit->id => 1, $otherUnit->id => 2],
                'allocations' => [$reviewUnit->id => '40000.00', $otherUnit->id => '80000.00'],
                'status' => 'approved', 'version' => 2, 'created_by' => $reviewMaker->id,
                'approved_by' => $reviewUser->id, 'approved_at' => now(),
            ]);
        }
        $reviewBudget = ['organization_id' => $reviewOrg->id, 'cycle_id' => $reviewCycle->id,
            'unit_id' => $reviewUnit->id, 'account_code' => 'TEST-EXP',
            'category' => 'fixture-expense', 'amount' => '1234.56', 'created_by' => $reviewMaker->id];
        foreach ([[$reviewUnit, 'operasional', '12000000.00'], [$reviewUnit, 'tunjangan', '0.00'],
            [$otherUnit, 'operasional', '5000000.00']] as [$simUnit, $simCategory, $simAmount]) {
            BudgetLine::create(array_replace($reviewBudget, ['unit_id' => $simUnit->id,
                'name' => 'Pagu simulasi fiktif', 'category' => $simCategory, 'amount' => $simAmount, 'status' => 'approved']));
        }
        BudgetLine::create(array_replace($reviewBudget, [
            'name' => 'Rencana bulanan fiktif', 'category' => 'operasional',
            'status' => 'approved', 'amount' => '100000.00',
            'period_amounts' => ['2026-01' => '60000.00', '2026-02' => '40000.00'],
        ]));
        foreach (['desktop', 'mobile'] as $viewport) {
            BudgetLine::create(array_replace($reviewBudget, ['name' => 'Uji anggaran sama '.$viewport]));
            BudgetLine::create(array_replace($reviewBudget, ['name' => 'Pagu revisi fiktif '.$viewport,
                'category' => 'operasional', 'status' => 'approved', 'amount' => '250000.00']));
        }
        foreach (['desktop', 'mobile'] as $viewport) {
            BudgetLine::create(array_replace($reviewBudget, [
                'unit_id' => $otherUnit->id, 'name' => 'Tujuan transfer fiktif '.$viewport,
                'category' => 'operasional', 'status' => 'approved', 'amount' => '100000.00',
            ]));
        }
        foreach (['desktop', 'mobile'] as $viewport) {
            BudgetLine::create(array_replace($reviewBudget, [
                'unit_id' => $otherUnit->id, 'name' => 'Uji anggaran sama '.$viewport, 'status' => 'approved',
            ]));
        }
        for ($i = 1; $i <= 28; $i++) {
            BudgetLine::create(array_replace($reviewBudget, ['unit_id' => $otherUnit->id, 'name' => 'Uji arsip '.$i, 'status' => 'approved']));
        }
        // Dedicated planning fixtures do not affect existing financial and recent-list scenarios.
        $planOrg = Organization::create(['name'=>'Organisasi Perencanaan Uji','slug'=>'planning-browser']);
        $planOwner = User::create(['name'=>'Editor RKA Uji','email'=>'plan-owner@example.test','password'=>$password]);
        $planReviewer = User::create(['name'=>'Reviewer RKA Uji','email'=>'plan-reviewer@example.test','password'=>$password]);
        foreach ([[$planOwner,'owner'],[$planReviewer,'reviewer']] as [$person,$role]) {
            Membership::create(['organization_id'=>$planOrg->id,'user_id'=>$person->id,'roles'=>[$role],'active'=>true]);
        }
        $planUnit = OrganizationUnit::create(['organization_id'=>$planOrg->id,'code'=>'PLAN','name'=>'Unit Perencanaan']);
        $planCycle = Cycle::create(['organization_id'=>$planOrg->id,'name'=>'RKA Perencanaan Uji','year'=>2037,
            'starts_on'=>'2037-01-01','ends_on'=>'2037-12-31','settings'=>['budget_profile'=>[
                'income_categories'=>['INCOME'],'expense_categories'=>['EXPENSE'],'investment_categories'=>[],
                'sharing_already_in_expense'=>false]]]);
        foreach ([['INCOME','Pendapatan uji','1000.00','2037-02'],['EXPENSE','Kegiatan uji','250.50','2037-01']] as [$category,$name,$amount,$month]) {
            BudgetLine::create(['organization_id'=>$planOrg->id,'cycle_id'=>$planCycle->id,'unit_id'=>$planUnit->id,
                'category'=>$category,'name'=>$name,'amount'=>$amount,'status'=>'approved','period_amounts'=>[$month=>$amount],
                'metadata'=>$category==='EXPENSE' ? ['activity_months'=>['2037-03','2037-07']] : null,
                'created_by'=>$planOwner->id,'approved_by'=>$planReviewer->id,'approved_at'=>now()]);
        }
        $planQuestion = \App\Models\RkaPlatform\Question::create([
            'organization_id'=>$planOrg->id,'code'=>'PROGRAM-UJI','prompt'=>'Program unit untuk siklus ini','evidence_policy'=>[],
        ]);
        $planInstance = \App\Models\RkaPlatform\QuestionInstance::create([
            'organization_id'=>$planOrg->id,'cycle_id'=>$planCycle->id,'unit_id'=>$planUnit->id,
            'question_id'=>$planQuestion->id,'owner_user_id'=>$planOwner->id,'reviewer_user_id'=>$planReviewer->id,
            'prompt_snapshot'=>$planQuestion->prompt,
        ]);
        $contribution = app(\App\Services\RkaPlatform\ContributionService::class);
        $answer = $contribution->submitAnswer($planInstance,$planOwner->id,'Jawaban mentah khusus pengujian',0);
        $verified = $contribution->synthesize($planInstance,$planOwner->id,'Narasi program unit terverifikasi untuk pengujian.',[$answer->id]);
        $contribution->synthesize($planInstance,$planOwner->id,'Narasi belum terverifikasi khusus pengujian',[$answer->id]);
        $contribution->verify($verified,$planReviewer->id);
        $planTemplate = \App\Models\RkaPlatform\BookTemplate::create(['organization_id'=>$planOrg->id,'name'=>'Template Perencanaan Uji',
            'sections'=>[['code'=>'intro','title'=>'Pengantar','block_type'=>'narrative','required'=>true]]]);
        // Frozen prior-year planning fixture; browser seeding never uses a production organization.
        $priorCycle = Cycle::create(['organization_id'=>$planOrg->id,'name'=>'RKA Uji 2036','year'=>2036,
            'starts_on'=>'2036-01-01','ends_on'=>'2036-12-31','settings'=>$planCycle->settings]);
        foreach ([['INCOME','Pendapatan historis uji','800.00'],['EXPENSE','Kegiatan historis uji','200.00']] as [$category,$name,$amount]) {
            BudgetLine::create(['organization_id'=>$planOrg->id,'cycle_id'=>$priorCycle->id,'unit_id'=>$planUnit->id,
                'category'=>$category,'name'=>$name,'amount'=>$amount,'status'=>'approved',
                'created_by'=>$planOwner->id,'approved_by'=>$planReviewer->id,'approved_at'=>now()]);
        }
        $snapshot=app(\App\Services\RkaPlatform\PlanningBookReport::class)->capture($priorCycle)+[
            'planning_version'=>1,'supersedes_book_id'=>null,'template_id'=>$planTemplate->id,'title'=>'RKA Historis Uji','sections'=>[],
        ];
        $snapshot['sha256']=\App\Services\RkaPlatform\BookPublishingService::snapshotHash($snapshot);
        $priorBook=\App\Models\RkaPlatform\Book::create(['organization_id'=>$planOrg->id,'cycle_id'=>$priorCycle->id,
            'template_id'=>$planTemplate->id,'title'=>$snapshot['title'],'kind'=>'planning','status'=>'published',
            'snapshot'=>$snapshot,'published_at'=>now(),'approved_by'=>$planOwner->id]);
        app(\App\Services\RkaPlatform\AuditTrail::class)->record($planOrg->id,$planOwner->id,'book.published','book',$priorBook->id,
            ['sha256'=>$snapshot['sha256'],'kind'=>'planning']);
        // Separate role-based narrative rehearsal; never touch the planning-book fixture.
        $narrativeOrg = Organization::create(['name'=>'Organisasi Narasi Uji','slug'=>'narrative-handoff-browser']);
        $narrativeCycle = Cycle::create(['organization_id'=>$narrativeOrg->id,'name'=>'Siklus Narasi Uji','year'=>2041,
            'starts_on'=>'2041-01-01','ends_on'=>'2041-12-31']);
        $narrativeUnit = OrganizationUnit::create(['organization_id'=>$narrativeOrg->id,'code'=>'NAR','name'=>'Unit Narasi']);
        $narrativeOwner = User::create(['name'=>'Penanggung Jawab Narasi Uji','email'=>'narrative-owner@example.test','password'=>$password]);
        $narrativeContributor = User::create(['name'=>'Kontributor Narasi Uji','email'=>'narrative-contributor@example.test','password'=>$password]);
        $narrativeReviewer = User::create(['name'=>'Pemeriksa Narasi Uji','email'=>'narrative-reviewer@example.test','password'=>$password]);
        foreach ([[$narrativeOwner,'unit_manager'],[$narrativeContributor,'contributor'],[$narrativeReviewer,'reviewer']] as [$person,$role]) {
            Membership::create(['organization_id'=>$narrativeOrg->id,'user_id'=>$person->id,'roles'=>[$role],
                'unit_id'=>$narrativeUnit->id,'active'=>true]);
        }
        $narrativeQuestion = \App\Models\RkaPlatform\Question::create(['organization_id'=>$narrativeOrg->id,
            'code'=>'NARRATIVE','prompt'=>'Rencana program unit','evidence_policy'=>[]]);
        foreach (['desktop-0','desktop-1','mobile-0','mobile-1'] as $fixture) {
            $instance = \App\Models\RkaPlatform\QuestionInstance::create([
                'organization_id'=>$narrativeOrg->id,'cycle_id'=>$narrativeCycle->id,'unit_id'=>$narrativeUnit->id,
                'question_id'=>$narrativeQuestion->id,'owner_user_id'=>$narrativeOwner->id,'reviewer_user_id'=>$narrativeReviewer->id,
                'prompt_snapshot'=>'Kontribusi '.$fixture.': jelaskan rencana kegiatan, sasaran, jadwal pelaksanaan, dan sumber data yang dapat diperiksa. Akhir pertanyaan lengkap.',
            ]);
            $contribution->invite($instance,$narrativeOwner->id,$narrativeContributor->id);
        }
        // Isolated finance handoff fixtures; one cycle per viewport/retry.
        $financeOrg = Organization::create(['name'=>'Organisasi Keuangan Handoff','slug'=>'finance-handoff-browser']);
        $financeMaker = User::create(['name'=>'Penyusun Keuangan','email'=>'handoff-finance-maker@example.test','password'=>$password]);
        $financeChecker = User::create(['name'=>'Pemeriksa Keuangan','email'=>'handoff-finance-checker@example.test','password'=>$password]);
        $closeReviewer = User::create(['name'=>'Pemeriksa Closing','email'=>'handoff-close-reviewer@example.test','password'=>$password]);
        $closeOwner = User::create(['name'=>'Pengesah Closing','email'=>'handoff-close-owner@example.test','password'=>$password]);
        foreach ([[$financeMaker,'finance'],[$financeChecker,'finance'],[$closeReviewer,'reviewer'],[$closeOwner,'owner']] as [$person,$role]) {
            Membership::create(['organization_id'=>$financeOrg->id,'user_id'=>$person->id,'roles'=>[$role],'active'=>true]);
        }
        $financial = app(\App\Services\RkaPlatform\FinancialReconciliationService::class);
        $unit = OrganizationUnit::create(['organization_id'=>$financeOrg->id,'code'=>'FIN','name'=>'Unit Keuangan Handoff']);
        $closing = app(\App\Services\RkaPlatform\FinancialClosingService::class);
        // Policy is activated independently by a separate manager.
        $policyAdmin = User::create(['name'=>'Admin Kebijakan Uji','email'=>'handoff-policy@example.test','password'=>$password]);
        Membership::create(['organization_id'=>$financeOrg->id,'user_id'=>$policyAdmin->id,'roles'=>['admin'],'active'=>true]);
        $policy = $closing->proposePolicy($financeOrg->id,$closeOwner->id,'cycle.close',[
            ['label'=>'Pemeriksaan','roles'=>['reviewer']],['label'=>'Pengesahan','roles'=>['owner']],
        ]);
        $closing->activatePolicy($policy,$policyAdmin->id);
        foreach (['desktop-0','desktop-1','mobile-0','mobile-1'] as $i=>$fixture) {
            $year = 2045+$i;
            $cycle = Cycle::create(['organization_id'=>$financeOrg->id,'name'=>'Handoff '.$fixture,'year'=>$year,
                'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','settings'=>['budget_profile'=>[
                    'income_categories'=>['REV'],'expense_categories'=>['COST'],'sharing_already_in_expense'=>false]]]);
            BudgetLine::create(['organization_id'=>$financeOrg->id,'cycle_id'=>$cycle->id,'unit_id'=>$unit->id,
                'category'=>'REV','name'=>'Pendapatan uji','amount'=>'100.00','status'=>'approved']);
            $batch = \App\Models\RkaPlatform\JournalBatch::create(['organization_id'=>$financeOrg->id,'source'=>'handoff',
                'fingerprint'=>hash('sha256',$fixture),'row_count'=>2,'status'=>'staged','imported_by'=>$financeMaker->id]);
            foreach ([['CASH','100.00','0.00'],['REV','0.00','100.00']] as [$account,$debit,$credit]) {
                \App\Models\RkaPlatform\JournalLine::create(['organization_id'=>$financeOrg->id,'batch_id'=>$batch->id,
                    'source'=>'handoff','external_line_id'=>$fixture.'-'.$account,'journal_no'=>$fixture,
                    'posted_on'=>$year.'-01-01','account_code'=>$account,'unit_id'=>$unit->id,
                    'debit'=>$debit,'credit'=>$credit,'entry_kind'=>'source_expense','posting_status'=>'posted']);
            }
            $cash = $financial->createMapping($cycle,$financeMaker->id,'handoff','CASH','non_pnl');
            $financial->approveMapping($financeOrg->id,$cash,$financeChecker->id);
            $financial->createMapping($cycle,$financeMaker->id,'handoff','REV','income');
        }
        // Isolated authoring cycles prevent browser retries from altering other scenarios.
        $gridOrg=Organization::create(['name'=>'Organisasi Tabel Uji','slug'=>'budget-grid-browser']);
        $gridUnit=OrganizationUnit::create(['organization_id'=>$gridOrg->id,'code'=>'GRID','name'=>'Unit Tabel Uji']);
        $gridMaker=User::create(['name'=>'Penyusun Tabel Uji','email'=>'grid-maker@example.test','password'=>$password]);
        Membership::create(['organization_id'=>$gridOrg->id,'user_id'=>$gridMaker->id,'unit_id'=>$gridUnit->id,'roles'=>['unit_manager'],'active'=>true]);
        $gridReviewer=User::create(['name'=>'Pemeriksa Tabel Uji','email'=>'grid-reviewer@example.test','password'=>$password]);
        $reviewUnit=OrganizationUnit::create(['organization_id'=>$gridOrg->id,'code'=>'CHECK','name'=>'Unit Pemeriksa Uji']);
        Membership::create(['organization_id'=>$gridOrg->id,'user_id'=>$gridReviewer->id,'roles'=>['finance'],'active'=>true]);
        foreach (['desktop-0','desktop-1','mobile-0','mobile-1'] as $i=>$fixture) {
            $year=2050+$i;
            $cycle=Cycle::create(['organization_id'=>$gridOrg->id,'name'=>'Tabel '.$fixture,'year'=>$year,
                'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','settings'=>['budget_profile'=>[
                    'income_categories'=>['REV'],'expense_categories'=>['COST','CAPEX'],'investment_categories'=>['CAPEX']]]]);
            app(\App\Services\RkaPlatform\BudgetDraftService::class)->create($cycle,$gridMaker->id,[
                'lineUnitId'=>$gridUnit->id,'lineName'=>'Internet contoh','lineCategory'=>'COST','lineGroup'=>'Layanan IT',
                'lineAccountCode'=>'0042','lineCalculationMode'=>'manual','lineAmount'=>'30.00',
                'linePeriods'=>[$year.'-01'=>'10',$year.'-02'=>'20'],
            ]);
            app(\App\Services\RkaPlatform\BudgetDraftService::class)->create($cycle,$gridReviewer->id,[
                'lineUnitId'=>$reviewUnit->id,'lineName'=>'Draf pemeriksa sendiri','lineCategory'=>'COST',
                'lineCalculationMode'=>'manual','lineAmount'=>'5.00',
            ]);
        }
        foreach (['desktop-0','desktop-1','mobile-0','mobile-1'] as $i=>$fixture) {
            $year=2060+$i;
            $sheet=Cycle::create(['organization_id'=>$gridOrg->id,'name'=>'Spreadsheet '.$fixture,'year'=>$year,
                'starts_on'=>$year.'-01-01','ends_on'=>$year.'-12-31','settings'=>['budget_profile'=>[
                    'income_categories'=>['REV'],'expense_categories'=>['COST','CAPEX'],'investment_categories'=>['CAPEX']]]]);
            foreach (['Sheet Internet','Sheet ATK'] as $name) {
                app(\App\Services\RkaPlatform\BudgetDraftService::class)->create($sheet,$gridMaker->id,[
                    'lineUnitId'=>$gridUnit->id,'lineName'=>$name,'lineCategory'=>'COST','lineGroup'=>'Sheet Operasional',
                    'lineSubgroup'=>'IT','lineAccountCode'=>'0042','lineCalculationMode'=>'manual','lineAmount'=>'30.00',
                    'linePeriods'=>[$year.'-01'=>'10',$year.'-02'=>'20'],
                ]);
            }
        }
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $routes = [];
        foreach (\Filament\Facades\Filament::getPanel('admin')->getResources() as $resource) {
            $routes[class_basename($resource)] = parse_url($resource::getUrl('index', panel: 'admin'), PHP_URL_PATH);
        }
        file_put_contents(base_path('.tools/browser-fixtures.json'), json_encode(['resources' => $routes], JSON_PRETTY_PRINT));
        });
    }
}
