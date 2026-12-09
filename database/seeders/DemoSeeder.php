<?php

namespace Database\Seeders;

use App\Models\RkaPlatform\{
    Cycle, JournalBatch, JournalLine, Membership,
    Organization, Question, QuestionInstance, SharedPool, Unit
};
use App\Models\User;
use App\Services\RkaPlatform\{
    AuditTrail, BookDraftFactory, BookPublishingService, BudgetChangePreview, BudgetDraftService,
    BudgetRevisionService, ContributionService, FinancialApprovalService, FinancialClosingService,
    FinancialReconciliationService, PlanningBookReport, SharedCostAllocator, SharedPoolUnitConsentService
};
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** An isolated, explicitly opted-in rehearsal dataset. Never seed business data. */
class DemoSeeder extends Seeder
{
    public const SLUG = 'ytb-demo';
    public const DOMAIN = '@rka-demo.example.test';

    public static function allowed(): bool
    {
        return app()->environment('local', 'testing', 'staging');
    }

    public function needsSeed(?int $administratorId): bool
    {
        if (!self::allowed()) {
            throw ValidationException::withMessages(['demo'=>'Data demo hanya diizinkan di environment local, testing, atau staging terisolasi.']);
        }

        $demo = Organization::where('slug', self::SLUG)->first();
        if ($demo && ($demo->settings['demo_seeded'] ?? false) === true) {
            return false;
        }

        if (Organization::exists() || User::query()->when($administratorId !== null,
                fn ($query) => $query->where('id', '!=', $administratorId))->exists()) {
            $this->occupied();
        }
        foreach (['units','akun','rka_entries','rkas','rka_gajis','rka_maintenances',
            'rka_consumables','rka_operasionals','rka_pendapatans'] as $table) {
            if (DB::table($table)->exists()) $this->occupied();
        }
        return true;
    }

    private function occupied(): never
    {
        throw ValidationException::withMessages(['demo'=>'Database sudah berisi data pengguna/organisasi/anggaran. Gunakan database demo kosong yang terpisah.']);
    }

    public function run(?int $administratorId = null, ?string $password = null): void
    {
        if (!$this->needsSeed($administratorId)) return;
        if (!$administratorId || !User::findOrFail($administratorId)->hasRole('superadmin') ||
            !is_string($password) || mb_strlen($password) < 12) {
            throw ValidationException::withMessages(['demo'=>'Gunakan rka:install dan kata sandi demo minimal 12 karakter.']);
        }

        DB::transaction(function () use ($administratorId, $password) {
            // Recheck before writing; never reuse matching existing users or overwrite data.
            if (!$this->needsSeed($administratorId)) return;
            $org = Organization::create([
                'name'=>'Yayasan Taruna Bakti (DEMO)', 'brand_name'=>'RKA YTB — DATA DEMO',
                'slug'=>self::SLUG, 'currency'=>'IDR', 'locale'=>'id',
            ]);
            Membership::create(['organization_id'=>$org->id,'user_id'=>$administratorId,
                'roles'=>['admin'],'active'=>true]);
            $hash = Hash::make($password);
            $actor = function (string $login, string $name, string $role, ?int $unit = null) use ($org, $hash): int {
                $user = User::create(['name'=>$name.' (Demo)','email'=>$login.self::DOMAIN,'password'=>$hash]);
                Membership::create(['organization_id'=>$org->id,'user_id'=>$user->id,
                    'roles'=>[$role],'unit_id'=>$unit,'active'=>true]);
                return (int)$user->id;
            };
            $users = [
                'owner'=>$actor('owner','Pemilik Organisasi','owner'),
                'admin'=>$actor('admin','Administrator Organisasi','admin'),
                'finance'=>$actor('finance','Penyusun Keuangan','finance'),
                'checker'=>$actor('finance-review','Pemeriksa Keuangan','finance'),
                'reviewer'=>$actor('reviewer','Pemeriksa Narasi','reviewer'),
                'editor'=>$actor('editor','Editor Buku','editor'),
                'publisher'=>$actor('publisher','Penerbit Buku','publisher'),
                'contributor'=>$actor('contributor','Kontributor','contributor'),
            ];
            $units = $managers = [];
            foreach (['YAYASAN'=>'Yayasan','TK'=>'TK','SD'=>'SD','SMP'=>'SMP','SMA'=>'SMA','UNIV'=>'Universitas'] as $code=>$name) {
                $unit = Unit::create(['organization_id'=>$org->id,'code'=>$code,'name'=>$name,
                    'parent_id'=>$code === 'YAYASAN' ? null : $units['YAYASAN']->id]);
                $units[$code] = $unit;
                $managers[$code] = $actor('unit-'.strtolower($code),'Penanggung Jawab '.$name,'unit_manager',(int)$unit->id);
                // Master legacy only, not a second copy of the financial amounts.
                \App\Models\Unit::create(['nama'=>$name.' (Demo)']);
            }
            foreach (['1100 Kas','4100 Pendapatan pendidikan','5100 Operasional','5200 Gaji','1500 Investasi'] as $account) {
                \App\Models\Akun::create(['nama'=>$account.' (Demo)']);
            }
            $closing = app(FinancialClosingService::class);
            $steps = [['label'=>'Pemeriksaan keuangan','roles'=>['finance']],
                ['label'=>'Pengesahan organ','roles'=>['owner']]];
            foreach (['cycle.close'=>'normal','cycle.reopen'=>'high'] as $action=>$risk) {
                $policy = $closing->proposePolicy($org->id,$users['owner'],$action,$steps,$risk);
                $closing->activatePolicy($policy,$users['admin']);
            }

            $year = (int)now()->format('Y');
            $profile = ['income_categories'=>['PENDAPATAN'],'expense_categories'=>['OPERASIONAL','GAJI','INVESTASI'],
                'investment_categories'=>['INVESTASI'],'sharing_already_in_expense'=>false];
            $drafts = app(BudgetDraftService::class);
            $approval = app(FinancialApprovalService::class);
            $recon = app(FinancialReconciliationService::class);
            foreach ([$year-1,$year] as $period) {
                $historical = $period < $year;
                $cycle = Cycle::create(['organization_id'=>$org->id,'name'=>'RKA Demo '.$period,'year'=>$period,
                    'starts_on'=>$period.'-01-01','ends_on'=>$period.'-12-31','settings'=>[
                        'budget_profile'=>$profile,'sharing_unit_approval_policy'=>'required',
                    ]]);
                $activityLine = null;
                $journal = [];
                foreach (array_values($units) as $i=>$unit) {
                    $weight = $i + 1;
                    $code = $unit->code;
                    $entries = [
                        ['PENDAPATAN','4100','Pendapatan pendidikan',10000000 * $weight],
                        ['OPERASIONAL','5100','Program dan operasional',2000000 * $weight],
                        ['GAJI','5200','Gaji dan tunjangan',5000000 * $weight],
                        ['INVESTASI','1500','Pengadaan sarana',1000000 * $weight],
                    ];
                    foreach ($entries as [$category,$account,$name,$monthly]) {
                        $months = [];
                        for ($month=1;$month<=12;$month++) $months[sprintf('%d-%02d',$period,$month)] = (string)$monthly;
                        $line = $drafts->create($cycle,$managers[$code],[
                            'lineUnitId'=>$unit->id,'lineName'=>$name.' '.$unit->name,'lineCategory'=>$category,
                            'lineAccountCode'=>$account,'lineGroup'=>$category,'lineCalculationMode'=>'manual',
                            'lineAmount'=>(string)($monthly*12),'linePeriods'=>$months,
                            'lineActivityMode'=>$category==='OPERASIONAL'?'explicit':'none',
                            'lineActivityMonths'=>$category==='OPERASIONAL'?[$period.'-03']:[],
                        ]);
                        $line = $approval->approveBudget($line,$users['checker']);
                        if ($code==='SD' && $category==='OPERASIONAL') $activityLine = $line;
                        // A full synthetic historical year and up to three elapsed active months.
                        // Never present these examples as actual YTB source transactions.
                        $actual = (string)intdiv($monthly * 9, 10);
                        $income = $category==='PENDAPATAN';
                        $actualMonths = $historical ? 12 : min(3,(int)now()->format('n'));
                        for ($month=1;$month<=$actualMonths;$month++) {
                            $date = sprintf('%d-%02d-01',$period,$month);
                            $number = $date.'-'.$code.'-'.$account;
                            foreach ([[$account,$income?'0':$actual,$income?$actual:'0'],
                                ['1100',$income?$actual:'0',$income?'0':$actual]] as [$acc,$debit,$credit]) {
                                $journal[] = ['organization_id'=>$org->id,'source'=>'demo-ledger',
                                    'external_line_id'=>$number.'-'.count($journal),'journal_no'=>$number,
                                    'posted_on'=>$date,'account_code'=>$acc,'unit_id'=>$unit->id,
                                    'debit'=>$debit,'credit'=>$credit,'entry_kind'=>'source_expense','posting_status'=>'posted'];
                            }
                        }
                    }
                }

                $drivers = [];
                foreach ($units as $unit) $drivers[$unit->id] = 1;
                $pool = SharedPool::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,
                    'code'=>'LAYANAN','name'=>'Sharing layanan pusat (demo)','amount'=>'60000000.00',
                    'method'=>'equal','drivers'=>$drivers,'created_by'=>$users['finance']]);
                $pool->update(['allocations'=>app(SharedCostAllocator::class)->preview($pool)]);
                $pool->refresh();
                foreach ($managers as $manager) app(SharedPoolUnitConsentService::class)->sign($pool,$manager);
                $approval->approvePool($pool,$users['checker']);

                // An approved, activity-only revision keeps the financial source valid.
                if (!$historical && $activityLine) {
                    $inputs = [['id'=>(string)$activityLine->id,'amount'=>'','activity_mode'=>'explicit',
                        'activity_months'=>[$period.'-05',$period.'-07']]];
                    $preview = app(BudgetChangePreview::class)->preview($cycle,$users['finance'],$units['SD']->id,$inputs,null,true);
                    $revision = app(BudgetRevisionService::class)->submit($cycle,$users['finance'],$units['SD']->id,
                        $inputs,$preview,'Penyesuaian jadwal program demo',null,true);
                    app(BudgetRevisionService::class)->decide($cycle,$revision->id,$users['checker'],'approved');
                }

                foreach ([['1100','non_pnl',null],['4100','income','PENDAPATAN'],['5100','expense','OPERASIONAL'],
                    ['5200','expense','GAJI'],['1500','non_pnl','INVESTASI']] as [$account,$class,$category]) {
                    $mapping = $recon->createMapping($cycle,$users['finance'],'demo-ledger',$account,$class,null,null,null,$category);
                    $recon->approveMapping($org->id,$mapping,$users['checker']);
                }
                $batch = JournalBatch::create(['organization_id'=>$org->id,'source'=>'demo-ledger',
                    'fingerprint'=>hash('sha256','ytb-demo-'.$period),'row_count'=>count($journal),
                    'status'=>'staged','imported_by'=>$users['finance'],
                    'metadata'=>['filename'=>'Jurnal-sintetis-'.$period.'.xlsx','unbalanced_count'=>0]]);
                foreach ($journal as $row) JournalLine::create($row+['batch_id'=>$batch->id]);
                $recon->verifyBatch($batch,$users['checker']);
                $run = $recon->prepare($cycle,$users['finance']);
                if ($historical) $recon->verify($cycle,$run,$users['checker']);

                $this->narratives($org,$cycle,$units,$managers,$users,$historical);
                $book = app(BookDraftFactory::class)->standard($cycle,$users['editor']);
                $books = app(BookPublishingService::class);
                $books->saveSection($book->sections()->where('code','intro')->sole(),$users['editor'],
                    'DATA DEMO — rencana penguatan layanan pendidikan dan sarana, bukan dokumen anggaran resmi YTB.');
                if ($historical) {
                    $source = app(PlanningBookReport::class)->capture($cycle)['planning_source_hash'];
                    foreach ($book->sections()->get() as $section) {
                        $books->approveSection($section,$users['reviewer'],BookPublishingService::reviewFingerprint($section,$source));
                    }
                    // Publish a synthetic historical snapshot only in this guarded demo transaction.
                    // Do not modify .env, settings, or the publication gate of the running application.
                    $enabled = config('rka_platform.enable_official_publication',false);
                    try {
                        config()->set('rka_platform.enable_official_publication',true);
                        $books->publish($book,$users['publisher'],
                            BookPublishingService::publicationFingerprint($book->fresh(),$book->sections()->get(),$source));
                    } finally {
                        config()->set('rka_platform.enable_official_publication',$enabled);
                    }
                    $request = $closing->request($cycle,$users['finance'],'cycle.close','Closing historis data sintetis demo.');
                    $closing->decide($request,$users['checker'],true);
                    $closing->decide($request,$users['owner'],true);
                }
            }
            $org->update(['settings'=>array_replace($org->settings ?? [],['demo_seeded'=>true])]);
            app(AuditTrail::class)->record($org->id,$administratorId,'demo.seeded','organization',$org->id);
        });
    }

    private function narratives(Organization $org, Cycle $cycle, array $units, array $managers, array $users, bool $historical): void
    {
        $service = app(ContributionService::class);
        $question = Question::firstOrCreate(['organization_id'=>$org->id,'code'=>'PROGRAM-DEMO'],
            ['prompt'=>'Jelaskan program kerja, sasaran, dan jadwal pelaksanaan unit.','evidence_policy'=>[]]);
        foreach (['SD','SMP','SMA','UNIV'] as $i=>$code) {
            $instance = QuestionInstance::create(['organization_id'=>$org->id,'cycle_id'=>$cycle->id,
                'unit_id'=>$units[$code]->id,'question_id'=>$question->id,
                'owner_user_id'=>$managers[$code],'reviewer_user_id'=>$users['reviewer'],
                'prompt_snapshot'=>$question->prompt]);
            $invite = $service->invite($instance,$managers[$code],$users['contributor']);
            if (!$historical && $i===0) continue; // Contributor has an open task.
            $service->accept($invite,$users['contributor']);
            $answer = $service->submitAnswer($instance,$users['contributor'],
                'Contoh sintetis: penguatan program pembelajaran '.$units[$code]->name.' dan evaluasi kegiatan berkala.',0);
            if (!$historical && $i===1) continue; // Unit manager has a synthesis task.
            $synthesis = $service->synthesize($instance,$managers[$code],
                'Narasi demo '.$units[$code]->name.': program pembelajaran dan evaluasi terjadwal.',[$answer->id]);
            if ($historical || $i===3) $service->verify($synthesis,$users['reviewer']);
        }
    }
}
