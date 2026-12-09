<?php

namespace Tests\Feature;

use App\Models\RkaPlatform\{Book, BudgetLine, Cycle, Membership, Organization, Unit};
use App\Models\User;
use App\Services\RkaPlatform\{BudgetMonitoringService, FinancialReconciliationService, OrganizationRoleCatalog, TaskInboxService};
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RkaDemoInstallTest extends TestCase
{
    use RefreshDatabase;

    private function install(): void
    {
        $this->artisan('rka:install')
            ->expectsQuestion('Nama administrator','QA administrator')
            ->expectsQuestion('Email administrator','qa-admin@example.test')
            ->expectsConfirmation('Isi data demo lengkap untuk UAT? (database demo terpisah)','yes')
            ->expectsQuestion('Kata sandi administrator (minimal 12 karakter)','administrator-test-pass')
            ->expectsQuestion('Ulangi kata sandi','administrator-test-pass')
            ->expectsQuestion('Kata sandi bersama akun demo (minimal 12 karakter)','demo-test-password')
            ->expectsQuestion('Ulangi kata sandi','demo-test-password')
            ->assertSuccessful();
    }

    public function test_demo_install_creates_realistic_scoped_workflows_without_enabling_publication_or_resetting(): void
    {
        config()->set('rka_platform.enable_official_publication',false);
        $this->install();
        $org = Organization::sole();
        $this->assertSame(DemoSeeder::SLUG,$org->slug);
        $this->assertSame(6,Unit::count());
        $this->assertSame(15,User::count());
        $this->assertSame(15,Membership::count());
        $roles = Membership::pluck('roles')->flatten()->unique()->sort()->values()->all();
        $expected = array_keys(OrganizationRoleCatalog::BASE);
        sort($expected);
        $this->assertSame($expected,$roles);
        $historical = Cycle::where('status','closed')->sole();
        $current = Cycle::where('status','draft')->sole();
        $this->assertSame($historical->year+1,$current->year);
        $this->assertSame(48,BudgetLine::where('status','approved')->count());
        $this->assertSame(0,DB::table('rka_entries')->count(),'Do not duplicate Workspace budgets into legacy.');
        $this->assertSame(2,DB::table('rka_shared_pools')->where('status','approved')->count());
        $this->assertSame(1,DB::table('rka_budget_revisions')->where('status','approved')->count());
        $this->assertSame(48*(12+min(3,(int)now()->format('n'))),DB::table('rka_journal_lines')->count());
        $this->assertSame(1,DB::table('rka_cycle_closings')->count());
        $this->assertSame(1,Book::where('status','published')->count());
        $this->assertSame(1,Book::where('status','draft')->count());
        $this->assertFalse(config('rka_platform.enable_official_publication'));
        $this->assertSame(0,app(FinancialReconciliationService::class)->calculate($current)['report']['blocker_count']);
        $this->assertSame(0,app(FinancialReconciliationService::class)->calculate($historical)['report']['blocker_count']);
        $finance = User::where('email','finance-review'.DemoSeeder::DOMAIN)->sole();
        $this->assertTrue(Hash::check('demo-test-password',$finance->password));
        $this->assertFalse($finance->hasRole('superadmin'));
        $this->assertSame('closed',app(BudgetMonitoringService::class)->view($historical,$finance->id)['status']);
        $inbox = app(TaskInboxService::class);
        foreach (['finance-review','contributor','unit-smp','reviewer'] as $login) {
            $user = User::where('email',$login.DemoSeeder::DOMAIN)->sole();
            $this->assertTrue($user->canAccessPanel(\Filament\Facades\Filament::getPanel('admin')));
            $this->assertNotEmpty($inbox->forCycle($org->id,$current->id,$user->id),$login.' must have a task');
        }
        // Backend MySQL jobs do not build Vite assets; the browser job still does.
        $this->withoutVite();
        // Verify the chosen password and Workspace access for every seeded role/account.
        foreach (User::where('email','like','%'.DemoSeeder::DOMAIN)->get() as $user) {
            $this->assertTrue(Auth::guard('web')->attempt(['email'=>$user->email,'password'=>'demo-test-password']));
            $this->assertSame($user->id,Auth::guard('web')->id());
            $this->get('/admin/rka-platform-workspace')->assertOk();
            Auth::guard('web')->logout();
        }

        $before = [User::count(),BudgetLine::count(),DB::table('rka_audit_events')->count()];
        $finance->update(['name'=>'Edited by UAT']);
        $this->artisan('rka:install',['--name'=>'Other','--email'=>'qa-admin@example.test','--demo'=>true])
            ->assertSuccessful();
        $this->assertSame($before,[User::count(),BudgetLine::count(),DB::table('rka_audit_events')->count()]);
        $this->assertSame('Edited by UAT',$finance->fresh()->name);
        $this->artisan('rka:install',['--name'=>'Other','--email'=>'another@example.test','--demo'=>true])
            ->assertFailed();
        $this->assertSame(15,User::count());
    }

    public function test_demo_rejects_nonempty_database_and_production_before_writes(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('rka:install',['--name'=>'QA','--email'=>'qa-admin@example.test','--demo'=>true])->assertFailed();
        $this->assertSame(0,User::count());
        $this->assertSame(0,Organization::count());
        $this->app->detectEnvironment(fn () => 'testing');
        Organization::create(['name'=>'Existing organization','slug'=>'existing']);
        $this->artisan('rka:install',['--name'=>'QA','--email'=>'qa-admin@example.test','--demo'=>true])->assertFailed();
        $this->assertSame(0,User::count());
        $this->assertSame(1,Organization::count());
    }
}
