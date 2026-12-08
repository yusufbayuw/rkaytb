<?php

namespace Tests\Feature;

use App\Models\{Rka, RkaCategory, RkaEntry, Unit};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class RkaPlatformLegacyAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    private function runAudit(array $options): array
    {
        $exit = Artisan::call('rka:audit-legacy', ['--json' => true, ...$options]);
        return [$exit, json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)];
    }

    public function test_historical_audit_detects_inconsistent_leaf_and_parent_without_writing(): void
    {
        $root = Rka::create([
            'uraian'=>'Generic parent','unit_nama'=>'A','is_parent'=>true,
        ]);
        $child = Rka::create([
            'uraian'=>'Generic item','unit_nama'=>'A','is_parent'=>false,
            'is_detail'=>true,'parent_id'=>$root->id,
            'volume'=>'2','harga_satuan'=>'10.00','januari'=>'2.00',
        ]);
        // Deliberately simulate historical corruption using raw SQL.
        DB::table('rkas')->where('id',$child->id)->update(['total'=>'777.00']);
        $before = DB::table('rkas')->orderBy('id')->get()->toArray();
        $writeQueries = [];
        DB::listen(function ($query) use (&$writeQueries) {
            if (preg_match('/^\s*(UPDATE|INSERT|DELETE|ALTER|DROP|CREATE|TRUNCATE)\b/i',
                $query->sql)) $writeQueries[] = $query->sql;
        });

        [$exit, $report] = $this->runAudit(['--json'=>true,'--strict'=>true]);
        $this->assertSame(1,$exit);
        $this->assertSame('READ_ONLY',$report['mode']);
        $this->assertGreaterThan(0,$report['issue_count']);
        $this->assertArrayHasKey('rkas:stale_leaf_total',$report['issues_by_type']);
        $this->assertSame([], $writeQueries);
        $this->assertEquals($before, DB::table('rkas')->orderBy('id')->get()->toArray());
    }

    public function test_anomaly_scan_reports_cross_unit_parent_and_never_fixes_it(): void
    {
        $root = Rka::create([
            'uraian'=>'Generic parent','unit_nama'=>'A','is_parent'=>true,
        ]);
        $child = Rka::create([
            'uraian'=>'Generic child','unit_nama'=>'A','is_parent'=>false,
            'parent_id'=>$root->id,'volume'=>'1','harga_satuan'=>'3.50',
        ]);
        DB::table('rkas')->where('id',$child->id)->update(['unit_nama'=>'B']);
        [$result, $report] = $this->runAudit(['--json'=>true]);
        $this->assertSame(0,$result);
        $this->assertArrayHasKey('rkas:cross_unit_parent',$report['issues_by_type']);
        $this->assertSame('B',DB::table('rkas')->where('id',$child->id)->value('unit_nama'));
    }

    public function test_row_limit_is_reported_as_incomplete_not_a_false_clean_bill(): void
    {
        Rka::create(['uraian'=>'First','unit_nama'=>'A','is_parent'=>true]);
        Rka::create(['uraian'=>'Second','unit_nama'=>'A','is_parent'=>true]);
        [$exit, $report] = $this->runAudit([
            '--json'=>true,'--strict'=>true,'--limit'=>'1',
        ]);
        $this->assertSame(1,$exit);
        $this->assertArrayHasKey('rkas:incomplete_scan',$report['issues_by_type']);
        $this->assertTrue($report['table_summary']['rkas']['truncated']);
    }

    public function test_audit_distinguishes_active_and_archived_data_and_preserves_exact_amounts(): void
    {
        $unit = Unit::create(['nama' => 'Private fixture unit name']);
        $investment = RkaCategory::where('code', 'investment')->firstOrFail();
        $salary = RkaCategory::where('code', 'salary')->firstOrFail();
        $scope = ['unit_nama' => (string) $unit->id, 'category_id' => $investment->id];
        $parent = RkaEntry::create([...$scope, 'uraian' => 'Parent fixture', 'is_parent' => true]);
        $child = RkaEntry::create([...$scope, 'uraian' => 'Child fixture', 'parent_id' => $parent->id,
            'volume' => '2', 'harga_satuan' => '50.00', 'januari' => '40.00']);
        $large = RkaEntry::create([...$scope, 'uraian' => 'Large amount',
            'volume' => '1', 'harga_satuan' => '999999999999999.99', 'januari' => '999999999999999.99']);
        $manual = RkaEntry::create([...$scope, 'category_id' => $salary->id, 'uraian' => 'Private salary description', 'total' => '60.00']);
        DB::table('rka_gajis')->insert(['uraian' => 'Archived salary', 'unit_nama' => (string) $unit->id, 'total' => '60.00']);
        [$exit, $clean] = $this->runAudit(['--strict' => true]);
        $this->assertSame(0, $exit);
        $this->assertSame(0, $clean['issue_count']);
        $this->assertSame(4, $clean['table_summary']['rka_entries']['scanned']);
        $this->assertSame(1, $clean['table_summary']['rka_gajis']['scanned']);
        $this->assertSame('active', $clean['table_summary']['rka_entries']['scope']);
        $this->assertSame(2, $clean['advisories_by_type']['rka_entries:monthly_plan_incomplete']);
        $this->assertSame(1, $clean['advisories_by_type']['rka_gajis:monthly_plan_incomplete']);

        DB::table('rka_entries')->where('id', $large->id)->update(['total' => '999999999999999.98']);
        DB::table('rka_entries')->where('id', $child->id)->update(['januari' => '110.00']);
        DB::table('rka_entries')->where('id', $manual->id)->update(['parent_id' => $parent->id, 'unit_nama' => (string) $unit->id]);
        DB::table('rka_gajis')->update(['total' => 'invalid']);
        $before = DB::table('rka_entries')->orderBy('id')->get()->toJson();
        $archives = DB::table('rka_gajis')->orderBy('id')->get()->toJson();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(UPDATE|INSERT|DELETE|ALTER|DROP|CREATE|TRUNCATE)\b/i', $query->sql)) $writes[] = $query->sql;
        });
        [$exit, $report] = $this->runAudit(['--strict' => true]);
        $this->assertSame(1, $exit);
        foreach (['stale_leaf_total', 'monthly_plan_exceeds_total', 'stale_parent_januari', 'cross_category_parent'] as $issue) {
            $this->assertArrayHasKey('rka_entries:'.$issue, $report['issues_by_type']);
        }
        $this->assertSame(1, $report['archive_issue_count']);
        $this->assertArrayHasKey('rka_gajis:invalid_leaf_total', $report['issues_by_type']);
        $this->assertSame($report['issue_count'], $report['active_issue_count'] + $report['archive_issue_count']);
        $this->assertStringNotContainsString('Private', json_encode($report));
        $this->assertSame([], $writes);
        $this->assertSame($before, DB::table('rka_entries')->orderBy('id')->get()->toJson());
        $this->assertSame($archives, DB::table('rka_gajis')->orderBy('id')->get()->toJson());
    }

}
