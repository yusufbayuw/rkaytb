<?php

namespace App\Console\Commands;

use App\Support\RkaDecimal;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only historical financial diagnostics.
 *
 * Reads via Query Builder only; no Model::save/delete, UPDATE, migrations,
 * corrections, file writes or data exports. Results contain IDs, not names.
 */
class AuditLegacyRka extends Command
{
    protected $signature = 'rka:audit-legacy
        {--json : Emit machine-readable findings (no identifying names)}
        {--strict : Exit with failure when anomalies are found}
        {--limit=200000 : Maximum number of rows to scan per legacy table}';

    protected $description = 'Audit archived and active RKA totals and hierarchy without changing any data.';

    private const TABLES = [
        'rkas', 'rka_maintenances', 'rka_consumables',
        'rka_operasionals', 'rka_pendapatans', 'rka_gajis', 'rka_entries',
    ];

    private const MONTHS = [
        'januari','februari','maret','april','mei','juni',
        'juli','agustus','september','oktober','november','desember',
    ];

    private array $counts = [];
    private array $samples = [];
    private array $advisories = [];

    public function handle(): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 500000) {
            $this->error('--limit must be between 1 and 500000.');
            return self::FAILURE;
        }
        $result = $this->scan((int)$limit);
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } else {
            $this->info('READ-ONLY RKA archive and active entry audit (no records were changed).');
            foreach ($result['table_summary'] as $table => $stats) {
                $this->line($table.': '.$stats['scanned'].' scanned'.($stats['truncated'] ? ' (INCOMPLETE)' : ''));
            }
            foreach ($result['issues_by_type'] as $key => $count) $this->warn($key.': '.$count);
            $this->info('Total findings: '.$result['issue_count'].' (active: '.$result['active_issue_count'].', archives: '.$result['archive_issue_count'].')');
            foreach ($result['advisories_by_type'] as $key => $count) $this->line('Review: '.$key.': '.$count);
        }
        return ($this->option('strict') && $result['issue_count'] > 0)
            ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Pure read-only audit engine. Extracted from console presentation so the
     * correctness and absence of writes can be tested independently of
     * Symfony/Laravel console output buffering.
     */
    public function scan(int $limit = 200000): array
    {
        if ($limit < 1 || $limit > 500000) {
            throw new \InvalidArgumentException('Audit scan limit must be 1..500000.');
        }
        $this->counts = [];
        $this->samples = [];
        $this->advisories = [];
        $tables = [];
        $activeCategories = Schema::hasTable('rka_categories')
            ? DB::table('rka_categories')->get(['id', 'calculation_mode', 'direction'])->keyBy('id') : collect();
        $unitIds = Schema::hasTable('units')
            ? array_fill_keys(DB::table('units')->pluck('id')->map(fn ($id) => (string) $id)->all(), true) : [];
        foreach (self::TABLES as $table) {
            if (!Schema::hasTable($table)) {
                $this->issue($table, 0, 'missing_table');
                continue;
            }

            $active = $table === 'rka_entries';
            $manualArchive = $table === 'rka_gajis';
            $fields = ['id', 'unit_nama', 'total', ...self::MONTHS];
            if (!$manualArchive) $fields = [...$fields, 'parent_id', 'is_parent', 'volume', 'harga_satuan'];
            if ($active) $fields = [...$fields, 'category_id', 'migration_issues'];
            $rows = DB::table($table)->orderBy('id')->limit($limit + 1)->get($fields);
            if ($manualArchive) {
                foreach ($rows as $row) {
                    $row->parent_id = null;
                    $row->is_parent = false;
                    $row->volume = $row->harga_satuan = null;
                }
            }
            $truncated = $rows->count() > $limit;
            if ($truncated) {
                $this->issue($table, 0, 'incomplete_scan');
                $rows = $rows->take($limit);
            }

            $nodes = [];
            $children = [];
            foreach ($rows as $row) {
                $nodes[(int)$row->id] = $row;
                if ($row->parent_id !== null) {
                    $children[(int)$row->parent_id][] = $row;
                }
            }
            foreach ($nodes as $row) {
                $id = (int)$row->id;
                $mode = $manualArchive ? 'manual' : 'quantity_price';
                if ($active) {
                    $category = $activeCategories->get($row->category_id);
                    $mode = $category->calculation_mode ?? null;
                    if (!$category || !in_array($mode, ['manual', 'quantity_price'], true) ||
                        !in_array($category->direction, ['income', 'expense'], true)) {
                        $this->issue($table, $id, 'invalid_category');
                    }
                    if (!isset($unitIds[(string) $row->unit_nama])) $this->issue($table, $id, 'missing_unit');
                    if (!empty(json_decode($row->migration_issues ?? '[]', true))) {
                        // Historical migration flags are evidence for review, not proof that an issue persists.
                        $this->advisory($table, 'historical_migration_flag');
                    }
                }
                if ($row->parent_id !== null) {
                    $visited = [$id => true];
                    $cursor = (int)$row->parent_id;
                    $depth = 0;
                    while ($cursor !== null && $depth++ < 100) {
                        if (isset($visited[$cursor])) {
                            $this->issue($table, $id, 'cyclic_hierarchy');
                            break;
                        }
                        $visited[$cursor] = true;
                        $parent = $nodes[$cursor] ?? null;
                        if (!$parent) {
                            $this->issue($table, $id, $truncated ? 'unresolved_parent_in_partial_scan' : 'missing_parent');
                            break;
                        }
                        if (!(bool)$parent->is_parent) {
                            $this->issue($table, $id, 'parent_is_leaf');
                            break;
                        }
                        if ((string)$parent->unit_nama !== (string)$row->unit_nama) {
                            $this->issue($table, $id, 'cross_unit_parent');
                            break;
                        }
                        if ($active && (int) $parent->category_id !== (int) $row->category_id) {
                            $this->issue($table, $id, 'cross_category_parent');
                            break;
                        }
                        $cursor = $parent->parent_id === null ? null : (int)$parent->parent_id;
                    }
                    if ($depth > 100) $this->issue($table, $id, 'hierarchy_too_deep');
                }

                if (!(bool) $row->is_parent) {
                    $actual = $this->amount($row->total, false);
                    if ($actual === null) $this->issue($table, $id, 'invalid_leaf_total');
                    if ($mode === 'quantity_price') {
                        if (!$this->numericInput($row->volume) || !$this->numericInput($row->harga_satuan)) {
                            // Archived incomplete rows may have been preserved deliberately; flag without repairing.
                            $this->issue($table, $id, 'invalid_leaf_input');
                        } else {
                            try {
                                $expected = RkaDecimal::round(bcmul(trim((string) $row->volume), trim((string) $row->harga_satuan), 8));
                                if ($actual !== null && bccomp($expected, $actual, 2) !== 0) {
                                    $this->issue($table, $id, 'stale_leaf_total');
                                }
                            } catch (ValidationException) {
                                $this->issue($table, $id, 'leaf_total_out_of_range');
                            }
                        }
                    }
                    if ($active && $mode === 'manual' && ($row->volume !== null || $row->harga_satuan !== null)) {
                        $this->issue($table, $id, 'unexpected_manual_inputs');
                    }
                    $planned = '0.00';
                    $validMonths = true;
                    foreach (self::MONTHS as $month) {
                        $amount = $this->amount($row->$month, true);
                        if ($amount === null) {
                            $this->issue($table, $id, 'invalid_monthly_amount');
                            $validMonths = false;
                            break;
                        }
                        $planned = bcadd($planned, $amount, 2);
                    }
                    if ($validMonths && $actual !== null) {
                        // A partial schedule is a planning gap, not financial corruption.
                        $comparison = bccomp($planned, $actual, 2);
                        if ($comparison > 0) $this->issue($table, $id, 'monthly_plan_exceeds_total');
                        elseif ($comparison < 0) $this->advisory($table, 'monthly_plan_incomplete');
                    }
                }
            }

            foreach ($nodes as $row) {
                if (!(bool)$row->is_parent) continue;
                $id = (int)$row->id;
                $dependents = $children[$id] ?? [];
                if (!$dependents && !$active) continue;
                // A partial scan cannot establish the complete child set.
                if ($truncated) continue;
                foreach (array_merge(['total'], self::MONTHS) as $field) {
                    $total = '0.00';
                    $valid = true;
                    foreach ($dependents as $child) {
                        $value = $this->amount($child->$field, $field !== 'total');
                        if ($value === null) {
                            $valid = false;
                            break;
                        }
                        $total = bcadd($total, $value, 2);
                        if (bccomp($total, '999999999999999.99', 2) > 0) {
                            $valid = false;
                            break;
                        }
                    }
                    if (!$valid) {
                        $this->issue($table, $id, 'unverifiable_'.$field);
                        continue;
                    }
                    $stored = $this->amount($row->$field, $field !== 'total');
                    if ($stored === null) $this->issue($table, $id, 'invalid_parent_'.$field);
                    elseif (bccomp($stored, $total, 2) !== 0) $this->issue($table, $id, 'stale_parent_'.$field);
                }
            }

            $tables[$table] = [
                'scanned' => count($nodes), 'truncated' => $truncated,
                'rows_with_children' => count($children),
                'scope' => $active ? 'active' : 'archive',
            ];
        }

        $activeIssues = array_sum(array_filter($this->counts, fn ($key) => str_starts_with($key, 'rka_entries:'), ARRAY_FILTER_USE_KEY));
        return [
            'mode' => 'READ_ONLY',
            'table_summary' => $tables,
            'issue_count' => array_sum($this->counts),
            'active_issue_count' => $activeIssues,
            'archive_issue_count' => array_sum($this->counts) - $activeIssues,
            'advisories_by_type' => $this->advisories,
            'issues_by_type' => $this->counts,
            'sample_ids_only' => $this->samples,
        ];
    }

    private function issue(string $table, int $id, string $code): void
    {
        $key = $table.':'.$code;
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
        if (count($this->samples) < 30) {
            $this->samples[] = ['table'=>$table,'id'=>$id,'type'=>$code];
        }
    }

    private function advisory(string $table, string $code): void
    {
        $key = $table.':'.$code;
        $this->advisories[$key] = ($this->advisories[$key] ?? 0) + 1;
    }

    private function amount(mixed $value, bool $allowBlank): ?string
    {
        if ($value === null || trim((string) $value) === '') return $allowBlank ? '0.00' : null;
        try {
            // Match the decimal reader used by active RKA entries, not binary floats.
            return RkaDecimal::stored($value);
        } catch (ValidationException) {
            return null;
        }
    }

    private function numericInput(mixed $value): bool
    {
        return preg_match('/^\d{1,15}(?:\.\d{1,4})?$/', trim((string)$value)) === 1;
    }
}
