<?php

namespace Tests\Feature;

use App\Filament\Pages\RkaPlatformWorkspace;
use App\Models\RkaPlatform\{BudgetLine, Cycle, Membership, Organization, Unit};
use App\Models\User;
use App\Services\RkaPlatform\FinancialReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class RkaPlatformBudgetChangePreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_is_scoped_and_does_not_write_budget_or_accounting_state(): void
    {
        $org = Organization::create(['name' => 'Simulasi fiktif', 'slug' => 'simulasi-fiktif', 'currency' => 'IDR']);
        $otherOrg = Organization::create(['name' => 'Organisasi lain', 'slug' => 'simulasi-lain', 'currency' => 'IDR']);
        $dollar = Organization::create(['name' => 'Organisasi dolar', 'slug' => 'simulasi-dolar', 'currency' => 'USD']);
        $cycle = fn ($o, $y) => Cycle::create(['organization_id' => $o->id, 'name' => 'Tahun '.$y, 'year' => $y,
            'starts_on' => $y.'-01-01', 'ends_on' => $y.'-12-31']);
        $older = $cycle($org, 2040);
        $active = $cycle($org, 2041);
        $foreign = $cycle($otherOrg, 2041);
        $otherCurrency = $cycle($dollar, 2041);
        $unit = fn ($o, $code) => Unit::create(['organization_id' => $o->id, 'code' => $code, 'name' => 'Unit '.$code]);
        $unitA = $unit($org, 'ADM');
        $unitB = $unit($org, 'OTHER');
        $foreignUnit = $unit($otherOrg, 'ADM');
        $usdUnit = $unit($dollar, 'ADM');
        $line = fn ($c, $u, $category, $amount, $status = 'approved') => BudgetLine::create([
            'organization_id' => $c->organization_id, 'cycle_id' => $c->id, 'unit_id' => $u->id,
            'name' => 'Nama sama', 'category' => $category, 'account_code' => 'FICT', 'amount' => $amount, 'status' => $status,
        ]);
        $ops = $line($active, $unitA, 'operasional', '12000000.00');
        $allow = $line($active, $unitA, 'tunjangan', '0.01');
        $separate = $line($active, $unitB, 'operasional', '5000000.00');
        $draft = $line($active, $unitA, 'operasional', '101.00', 'draft');
        $stale = $line($older, $unitA, 'operasional', '102.00');
        $stranger = $line($foreign, $foreignUnit, 'operasional', '103.00');
        $usd = $line($otherCurrency, $usdUnit, 'operasional', '1.00');
        $finance = User::factory()->create();
        $guest = User::factory()->create();
        Membership::create(['organization_id' => $org->id, 'user_id' => $finance->id, 'roles' => ['finance']]);
        Membership::create(['organization_id' => $dollar->id, 'user_id' => $finance->id, 'roles' => ['finance']]);
        Membership::create(['organization_id' => $org->id, 'user_id' => $guest->id, 'roles' => ['contributor']]);

        $recon = app(FinancialReconciliationService::class);
        $snapshot = fn () => collect(['rka_budget_lines', 'rka_reconciliation_runs', 'rka_cycle_closings', 'rka_audit_events',
            'rka_approval_requests', 'rka_books'])->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
        $recon->prepare($active, $finance->id);
        $stateBefore = $snapshot();
        $hashBefore = $recon->calculate($active)['source_hash'];
        $preview = Livewire::actingAs($finance)->test(RkaPlatformWorkspace::class)
            ->set('budgetSimulationUnit', (string) $unitA->id)
            ->set('budgetSimulationLines', [
                ['id' => (string) $ops->id, 'amount' => '10000000'],
                ['id' => (string) $allow->id, 'amount' => '2000000.01'],
            ])->assertSee('Nilai disetujui saat ini: Rp 12.000.000,00')
            ->assertSee('Nilai disetujui saat ini: Rp 0,01')
            ->assertSet('budgetSimulationResult', [])
            ->call('simulateBudgetChanges')->assertHasNoErrors()
            ->assertSet('budgetSimulationResult.rows.0.difference', '-2000000.00')
            ->assertSet('budgetSimulationResult.rows.1.difference', '2000000.00')
            ->assertSet('budgetSimulationResult.baseline', '12000000.01')
            ->assertSet('budgetSimulationResult.proposed', '12000000.01')
            ->assertSet('budgetSimulationResult.difference', '0.00')
            ->assertSee('Hasil simulasi (tidak disimpan)');
        $preview->set('budgetSimulationLines.0.amount', '999999999999999.99')
            ->assertSet('budgetSimulationResult', [])->call('simulateBudgetChanges')->assertHasNoErrors()
            ->assertSet('budgetSimulationResult.rows.0.proposed', '999999999999999.99');
        foreach ([$separate, $draft, $stale, $stranger] as $unavailable) {
            $preview->set('budgetSimulationLines', [['id' => (string) $unavailable->id, 'amount' => '2.00']])
                ->assertDontSee('Nilai disetujui saat ini:')
                ->call('simulateBudgetChanges')->assertHasErrors(['budgetSimulation'])
                ->assertSet('budgetSimulationResult', []);
        }
        foreach (['-1', '0.001', '1e5', '1,000.00'] as $malformed) {
            $preview->set('budgetSimulationLines', [['id' => (string) $ops->id, 'amount' => $malformed]])
                ->call('simulateBudgetChanges')->assertHasErrors(['budgetSimulation']);
        }
        $preview->set('budgetSimulationLines', [
            ['id' => (string) $ops->id, 'amount' => '1.00'], ['id' => (string) $ops->id, 'amount' => '2.00'],
        ])->call('simulateBudgetChanges')->assertHasErrors(['budgetSimulation']);
        $preview->set('budgetSimulationUnit', (string) $foreignUnit->id)
            ->set('budgetSimulationLines', [['id' => (string) $stranger->id, 'amount' => '2.00']])
            ->assertDontSee('Nilai disetujui saat ini:')
            ->call('simulateBudgetChanges')->assertHasErrors(['budgetSimulationUnit']);
        $preview->call('selectOrganization', $dollar->id)->assertSet('budgetSimulationResult', [])
            ->assertDontSee('Simulasi perubahan anggaran')
            ->set('budgetSimulationUnit', (string) $usdUnit->id)
            ->set('budgetSimulationLines', [['id' => (string) $usd->id, 'amount' => '2.00']])
            ->call('simulateBudgetChanges')->assertHasErrors(['budgetSimulationUnit']);

        Livewire::actingAs($guest)->test(RkaPlatformWorkspace::class)->assertDontSee('Simulasi perubahan anggaran')
            ->set('budgetSimulationUnit', (string) $unitA->id)
            ->set('budgetSimulationLines', [['id' => (string) $ops->id, 'amount' => '2.00']])
            ->assertDontSee('Nilai disetujui saat ini:')
            ->call('simulateBudgetChanges')->assertForbidden();
        $this->assertSame($stateBefore, $snapshot());
        $this->assertSame($hashBefore, $recon->calculate($active)['source_hash']);
    }
}
