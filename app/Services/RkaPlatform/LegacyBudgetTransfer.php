<?php

namespace App\Services\RkaPlatform;

use App\Models\{Akun, RkaCategory, RkaEntry, Unit as LegacyUnit, User};
use App\Models\RkaPlatform\{BudgetLine, Cycle};
use App\Support\RkaDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Explicit, one-time copy of an active legacy unit/category into an empty target category. */
class LegacyBudgetTransfer
{
    private const MAX_ROWS = 2000;

    public function __construct(private TenantAccess $access, private BudgetDraftService $drafts, private AuditTrail $audit) {}

    private function authorize(Cycle $cycle, int $actor): void
    {
        if (!User::findOrFail($actor)->hasRole('superadmin')) {
            throw new AuthorizationException('Pemetaan sumber RKA lama hanya untuk superadmin.');
        }
        $this->access->requireRole($cycle->organization_id, $actor, ['owner','admin','finance']);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['legacyMapping' => $message]);
    }

    public function preview(Cycle $cycle, int $actor, int $sourceUnit, int $sourceCategory, int $targetUnit, string $targetCategory): array
    {
        $this->authorize($cycle, $actor);
        $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)->firstOrFail();
        return $this->prepare($cycle, $actor, $sourceUnit, $sourceCategory, $targetUnit, $targetCategory, false)['summary'];
    }

    public function transfer(Cycle $cycle, int $actor, int $sourceUnit, int $sourceCategory, int $targetUnit, string $targetCategory, string $expected, bool $confirmed): int
    {
        $this->authorize($cycle, $actor);
        if (!$confirmed || $expected === '') $this->fail('Periksa pratinjau dan konfirmasi tahun serta pemetaan terlebih dahulu.');
        return DB::transaction(function () use ($cycle, $actor, $sourceUnit, $sourceCategory, $targetUnit, $targetCategory, $expected) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            $result = $this->prepare($cycle, $actor, $sourceUnit, $sourceCategory, $targetUnit, $targetCategory, true);
            if (!hash_equals($expected, $result['summary']['fingerprint'])) $this->fail('Sumber atau tujuan berubah. Periksa pratinjau kembali.');
            foreach ($result['rows'] as $row) {
                $line = BudgetLine::create($row + [
                    'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id, 'created_by' => $actor,
                ]);
                $this->audit->record($cycle->organization_id, $actor, 'budget.created', 'budget_line', $line->id, [
                    'legacy_entry_id' => $row['metadata']['legacy_entry_id'],
                    'transfer_fingerprint' => $expected,
                ]);
            }
            DB::table(LegacyBudgetCutover::TABLE)->insert([
                'source_unit_id' => $sourceUnit, 'source_category_id' => $sourceCategory,
                'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id,
                'target_unit_id' => $targetUnit, 'target_category' => $targetCategory,
                'source_fingerprint' => $expected,
            ]);
            $this->audit->record($cycle->organization_id, $actor, 'budget.legacy_imported', 'cycle', $cycle->id, [
                'source_scope' => $sourceUnit.':'.$sourceCategory, 'target_unit_id' => $targetUnit,
                'target_category' => $targetCategory, 'row_count' => count($result['rows']),
                'amount' => $result['summary']['total'], 'fingerprint' => $expected,
            ]);
            return count($result['rows']);
        });
    }

    private function prepare(Cycle $cycle, int $actor, int $sourceUnit, int $sourceCategory, int $targetUnit, string $targetCategory, bool $lock): array
    {
        $this->authorize($cycle, $actor);
        $scope = $this->drafts->scope($cycle, $actor, $targetUnit, true);
        $year = (int) $cycle->year;
        if ($cycle->starts_on->toDateString() !== $year.'-01-01' || $cycle->ends_on->toDateString() !== $year.'-12-31') {
            $this->fail('RKA lama memakai Januari–Desember. Pilih siklus tahun kalender lengkap.');
        }
        $catQuery = RkaCategory::whereKey($sourceCategory);
        // Legacy model writes acquire this same category lock.
        $category = ($lock ? $catQuery->lockForUpdate() : $catQuery)->firstOrFail();
        $unitQuery = LegacyUnit::whereKey($sourceUnit);
        $source = ($lock ? $unitQuery->lockForUpdate() : $unitQuery)->firstOrFail();
        $linked=\App\Models\RkaPlatform\Unit::where('attributes->legacy_unit_id',$sourceUnit)->get();
        $target=\App\Models\RkaPlatform\Unit::where('organization_id',$cycle->organization_id)->findOrFail($targetUnit);
        if ($linked->contains(fn($u)=>(int)$u->id!==$targetUnit || (int)$u->organization_id!==(int)$cycle->organization_id)
            || isset($target->attributes['legacy_unit_id']) && (int)$target->attributes['legacy_unit_id']!==$sourceUnit) {
            $this->fail('Unit tujuan tidak sesuai dengan hubungan master unit lama yang sudah dikonfirmasi.');
        }

        $profile = BudgetSummaryService::profileFor($cycle);
        app(BudgetSummaryService::class)->validateProfile($profile);
        $direction = match ($category->direction) {
            'income' => 'income_categories',
            'expense' => 'expense_categories',
            default => null,
        };
        if ($direction === null || !in_array($targetCategory, $profile[$direction], true)) {
            $this->fail('Kategori tujuan harus memiliki arah pendapatan/biaya yang sama dengan sumber.');
        }
        if (BudgetSummaryService::separatesInvestment($profile) && $category->direction === 'expense' &&
            isset(\App\Services\RkaConsolidation::CATEGORIES[$category->code]) &&
            ($category->code === 'investment') !== BudgetSummaryService::isInvestment($profile,$targetCategory)) {
            $this->fail('Pemetaan investasi dan biaya biasa harus sesuai klasifikasi kategori tujuan.');
        }
        $sourceKey = $sourceUnit.':'.$sourceCategory;
        // The legacy schema has no year; never infer that a previously copied source belongs to another year.
        if (LegacyBudgetCutover::locked($sourceCategory, $sourceUnit, $lock)) {
            $this->fail('Pasangan unit/kategori sumber ini sudah dipindahkan. Gunakan anggaran Workspace yang telah dibuat.');
        }
        if (BudgetLine::where('organization_id',$cycle->organization_id)->where('cycle_id',$cycle->id)
            ->where('unit_id',$targetUnit)->where('category',$targetCategory)->exists()) {
            $this->fail('Kategori tujuan sudah memiliki anggaran. Pemetaan tidak akan menggabungkan atau menimpa data.');
        }
        $sourceUnits = RkaEntry::where('category_id', $sourceCategory)
            ->whereRaw('TRIM(unit_nama) LIKE ?', ['%'.$sourceUnit])->where('unit_nama', '!=', (string) $sourceUnit);
        foreach (($lock ? $sourceUnits->lockForUpdate() : $sourceUnits)->pluck('unit_nama') as $storedUnit) {
            if (ctype_digit(trim((string) $storedUnit)) && (int) $storedUnit === $sourceUnit && (string) $storedUnit !== (string) $sourceUnit) {
                $this->fail('Ada ID unit sumber yang tidak baku. Koreksi sumber sebelum memindahkan.');
            }
        }
        $query = RkaEntry::where('category_id',$sourceCategory)->where('unit_nama',(string)$sourceUnit)
            ->orderBy('id')->limit(self::MAX_ROWS + 1);
        $entries = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
        if ($entries->isEmpty() || $entries->count() > self::MAX_ROWS) {
            $this->fail('Sumber kosong atau melebihi '.self::MAX_ROWS.' baris. Periksa sebelum memindahkan data.');
        }
        // Detect a corrupt child outside the selected scope, not just parents missing within the selection.
        if (RkaEntry::whereIn('parent_id',$entries->keys())->where(fn ($q) =>
            $q->where('category_id','!=',$sourceCategory)->orWhere('unit_nama','!=',(string)$sourceUnit))->exists()) {
            $this->fail('Ada anak dari unit/kategori lain dalam hierarki sumber.');
        }
        $children = [];
        foreach ($entries as $entry) {
            if ($entry->parent_id !== null) {
                $parent = $entries->get($entry->parent_id);
                if (!$parent || !$parent->is_parent) $this->fail('RKA #'.$entry->id.': induk tidak valid.');
                $children[$parent->id][] = $entry;
            }
        }
        $accountIds = $entries->pluck('nomor_akun')->filter(fn ($value) => $value !== null && trim((string)$value) !== '')->unique();
        $accountQuery = Akun::whereIn('id', $accountIds->all());
        $accounts = ($lock ? $accountQuery->lockForUpdate() : $accountQuery)->get()->keyBy('id');
        $rows = [];
        $total = '0.00';
        $unscheduled = 0;
        $accountMap = [];
        foreach ($entries as $entry) {
            try {
                $amount = $this->decimal($entry->total, 'total');
                $path = [];
                $seen = [$entry->id => true];
                for ($parentId = $entry->parent_id; $parentId !== null; $parentId = $parent->parent_id) {
                    if (isset($seen[$parentId]) || count($seen) > 100) $this->fail('Hierarki sumber berputar atau terlalu dalam.');
                    $seen[$parentId] = true;
                    $parent = $entries->get($parentId);
                    $path[] = ['id' => $parent->id, 'name' => $parent->uraian];
                }
                if ($entry->is_parent) {
                    foreach (['total', ...RkaEntry::MONTHS] as $field) {
                        $sum = '0.00';
                        foreach ($children[$entry->id] ?? [] as $child) {
                            $sum = bcadd($sum, $this->decimal($child->$field, $field, 2, $field !== 'total'), 2);
                        }
                        if (bccomp($sum, $this->decimal($entry->$field, $field, 2, $field !== 'total'), 2) !== 0) {
                            $this->fail('Subtotal induk '.$field.' tidak sama dengan rincian anak.');
                        }
                    }
                    continue;
                }
                $path = array_reverse($path);
                $group = $path[0]['name'] ?? '';
                $subgroup = implode(' / ', array_column(array_slice($path,1),'name'));
                $accountId = trim((string)$entry->nomor_akun);
                $account = '';
                if ($accountId !== '') {
                    $accountRecord = $accounts->get($accountId);
                    if (!$accountRecord || trim((string)$accountRecord->nama) === '') {
                        $this->fail('Referensi master akun lama tidak dikenali.');
                    }
                    $account = trim((string)$accountRecord->nama);
                    $accountMap[$accountId] = $account;
                }
                $months = [];
                $sum = '0.00';
                $hasMonthlyInput = false;
                foreach (RkaEntry::MONTHS as $i => $field) {
                    $hasMonthlyInput = $hasMonthlyInput || trim((string)$entry->$field) !== '';
                    $value = $this->decimal($entry->$field,$field,2,true);
                    $months[sprintf('%04d-%02d',$year,$i+1)] = $value;
                    $sum = bcadd($sum,$value,2);
                }
                if (bccomp($sum,'0',2) === 0 && bccomp($amount,'0',2) > 0) {
                    $months = [];
                    $unscheduled++;
                } elseif (bccomp($sum,$amount,2) !== 0) {
                    $this->fail('Alokasi bulanan belum sama dengan total. Koreksi sumber sebelum memindahkan.');
                }
                if (!$hasMonthlyInput) $months = [];
                $mode = $category->calculation_mode;
                if (!in_array($mode,['manual','quantity_price'],true)) $this->fail('Mode perhitungan sumber tidak valid.');
                if ($mode === 'manual' && ($entry->volume !== null || $entry->harga_satuan !== null)) {
                    $this->fail('Kategori manual memiliki volume/harga yang perlu diperiksa.');
                }
                $row = $this->drafts->normalize($cycle,$scope,[
                    'lineName' => $entry->uraian, 'lineCategory' => $targetCategory,
                    'lineAccountCode' => $account, 'lineGroup' => $group, 'lineSubgroup' => $subgroup,
                    'lineMeasure' => $entry->satuan, 'lineCalculationMode' => $mode,
                    'lineAmount' => $amount,
                    'lineQuantity' => $mode === 'quantity_price' ? $this->decimal($entry->volume,'volume',4) : '',
                    'lineUnitPrice' => $mode === 'quantity_price' ? $this->decimal($entry->harga_satuan,'harga_satuan',4) : '',
                    'linePeriods' => $months,
                ]);
                if ($row['amount'] !== $amount) $this->fail('Volume × harga berbeda dari total tersimpan.');
                $row['metadata'] = ($row['metadata'] ?? []) + [
                    'legacy_entry_id' => $entry->id, 'legacy_scope' => $sourceKey,
                    'legacy_account_id' => $accountId, 'legacy_parent_path' => $path,
                    'legacy_source_hash' => hash('sha256',json_encode($entry->getAttributes(),JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
                    'budget_import_key' => hash('sha256','legacy-entry:'.$entry->id),
                ];
                $rows[] = $row;
                $total = bcadd($total,$amount,2);
            } catch (ValidationException $e) {
                $this->fail('RKA #'.$entry->id.': '.collect($e->errors())->flatten()->first());
            }
        }
        if (!$rows) $this->fail('Sumber tidak mempunyai rincian anggaran.');
        if (count($accountMap) !== count(array_unique($accountMap))) {
            $this->fail('Nama akun lama tidak unik. Periksa master akun sebelum pemetaan.');
        }
        $summary = [
            'source_unit' => $source->nama, 'source_category' => $category->name,
            'target_unit' => $scope['unit'], 'target_category' => $targetCategory,
            'cycle' => $cycle->name, 'year' => $year, 'count' => count($rows),
            'parents' => $entries->count() - count($rows), 'total' => $total,
            'unscheduled' => $unscheduled, 'accounts' => $accountMap,
            'sample' => array_map(fn ($row) => ['name'=>$row['name'],'account'=>$row['account_code'],'amount'=>$row['amount']], array_slice($rows,0,10)),
        ];
        $summary['fingerprint'] = hash('sha256',json_encode([
            $cycle->organization_id,$cycle->id,$actor,$sourceUnit,$sourceCategory,$targetUnit,
            $summary,$category->getAttributes(),$entries->map(fn ($entry) => $entry->getAttributes())->values()->all(),$rows,
        ],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return compact('summary','rows');
    }

    private function decimal(mixed $value, string $field, int $scale = 2, bool $blankZero = false): string
    {
        $value = trim((string)$value);
        if ($blankZero && $value === '') return bcadd('0','0',$scale);
        // Do not round away legacy discrepancies or interpret ambiguous separators.
        return RkaDecimal::input($value,$field,$scale);
    }
}
