<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, BudgetLine, Cycle, Unit};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BudgetDraftService
{
    public function __construct(private TenantAccess $access, private AuditTrail $audit) {}

    /** Resolve scope from the current membership, not from the uploaded file. */
    public function scope(Cycle $cycle, int $actor, ?int $requestedUnit, bool $import = false): array
    {
        $this->access->requireRole($cycle->organization_id, $actor, ['owner', 'admin', 'finance', 'unit_manager']);
        $membership = $this->access->membership($cycle->organization_id, $actor);
        $finance = count(array_intersect($membership->roles ?? [], ['owner', 'admin', 'finance'])) > 0;
        $unitId = $requestedUnit;
        if (!$finance) {
            if (!$membership->unit_id || ($unitId !== null && $unitId !== (int) $membership->unit_id)) {
                throw new AuthorizationException('Hanya boleh menyusun anggaran unit sendiri.');
            }
            $unitId = (int) $membership->unit_id;
        }
        if ($cycle->status !== 'draft' || ApprovalRequest::where('organization_id', $cycle->organization_id)
            ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['cycle' => 'Siklus sedang closing atau sudah ditutup.']);
        }
        if ($import && $unitId === null) {
            throw ValidationException::withMessages(['budgetImportUnitId' => 'Pilih unit tujuan impor.']);
        }
        $unit = $unitId === null ? null : Unit::where('organization_id', $cycle->organization_id)->where('active', true)->findOrFail($unitId);
        $profile = BudgetSummaryService::profileFor($cycle);
        $categories = is_array($profile) ? array_merge($profile['income_categories'] ?? [], $profile['expense_categories'] ?? []) : [];
        if ($import && !$categories) {
            throw ValidationException::withMessages(['budgetFile' => 'Keuangan perlu menetapkan kategori pendapatan dan biaya terlebih dahulu.']);
        }
        return ['unit_id' => $unitId, 'unit' => $unit?->name, 'categories' => $categories, 'restricted' => $import || !$finance];
    }

    /** Pure validation and calculation, also used by read-only import preview. */
    public function normalize(Cycle $cycle, array $scope, array $input): array
    {
        $v = Validator::make($input, [
            'lineName' => 'required|string|max:180',
            'lineCategory' => 'required|string|max:80',
            'lineAccountCode' => 'nullable|string|max:100',
            'lineGroup' => 'nullable|string|max:120',
            'lineSubgroup' => 'nullable|string|max:120',
            'lineMeasure' => 'nullable|string|max:40',
            'lineCalculationMode' => 'required|in:manual,quantity_price',
            'lineAmount' => 'nullable|string|max:32',
            'lineQuantity' => 'nullable|string|max:32',
            'lineUnitPrice' => 'nullable|string|max:32',
            'linePeriods' => 'array|max:24',
            'lineActivityMode' => 'sometimes|in:none,budget,explicit',
            'lineActivityMonths' => 'array|max:24',
        ])->validate();
        $category = trim($v['lineCategory']);
        if ($scope['restricted'] && !in_array($category, $scope['categories'], true)) {
            throw ValidationException::withMessages(['lineCategory' => 'Pilih kategori anggaran yang telah ditetapkan keuangan.']);
        }
        $amount = BudgetDetail::amount($v['lineCalculationMode'], $v['lineAmount'] ?? '',
            $v['lineQuantity'] ?? '', $v['lineUnitPrice'] ?? '');
        $detail = BudgetDetail::build($v + ['lineQuantity' => '', 'lineUnitPrice' => ''], $amount);
        $periods = BudgetPeriodPlan::normalize($cycle, $v['linePeriods'] ?? [], $amount);
        $activity = BudgetActivityPlan::normalize($cycle,$v['lineActivityMode'] ?? 'none',$v['lineActivityMonths'] ?? [],$periods);
        $metadata = $detail ? ['budget_detail'=>$detail] : [];
        if ($activity !== null) $metadata[BudgetActivityPlan::KEY] = $activity;
        return [
            'unit_id' => $scope['unit_id'],
            'name' => trim($v['lineName']), 'category' => $category,
            'account_code' => ($account = trim($v['lineAccountCode'] ?? '')) === '' ? null : $account,
            'amount' => $amount, 'period_amounts' => $periods,
            'metadata' => $metadata ?: null,
        ];
    }

    public function create(Cycle $cycle, int $actor, array $input): BudgetLine
    {
        return DB::transaction(function () use ($cycle, $actor, $input) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)
                ->lockForUpdate()->firstOrFail();
            $this->access->requireRole($cycle->organization_id, $actor, ['owner', 'admin', 'finance', 'unit_manager']);
            $unit = Validator::make($input, ['lineUnitId' => 'nullable|integer'])->validate()['lineUnitId'] ?? null;
            $scope = $this->scope($cycle, $actor, $unit === null ? null : (int) $unit);
            $line = BudgetLine::create($this->normalize($cycle, $scope, $input) + [
                'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id, 'created_by' => $actor,
            ]);
            $this->audit->record($cycle->organization_id, $actor, 'budget.created', 'budget_line', $line->id);
            return $line;
        });
    }

    public function editable(Cycle $cycle, int $actor, int $id, bool $lock = false): BudgetLine
    {
        $this->access->requireRole($cycle->organization_id, $actor, ['owner', 'admin', 'finance', 'unit_manager']);
        $query = BudgetLine::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id);
        $line = ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
        $this->scope($cycle, $actor, $line->unit_id === null ? null : (int) $line->unit_id);
        // An unassigned line is not part of a unit manager's own unit.
        if ($line->unit_id === null && !$this->access->hasRole($cycle->organization_id, $actor, ['owner','admin','finance'])) {
            throw new AuthorizationException('Hanya boleh menyusun anggaran unit sendiri.');
        }
        if ($line->status !== 'draft') {
            throw ValidationException::withMessages(['budgetDraft' => 'Hanya draf yang dapat dikoreksi. Gunakan revisi untuk anggaran disetujui.']);
        }
        return $line;
    }

    public static function fingerprint(BudgetLine $line): string
    {
        return hash('sha256', json_encode($line->getAttributes(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function update(Cycle $cycle, int $actor, int $id, string $expected, array $input): BudgetLine
    {
        return DB::transaction(function () use ($cycle, $actor, $id, $expected, $input) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
            $line = $this->editable($cycle, $actor, $id, true);
            if ($expected === '' || !hash_equals($expected, self::fingerprint($line))) {
                throw ValidationException::withMessages(['budgetDraft' => 'Draf berubah. Buka kembali sebelum menyimpan.']);
            }
            // Keep the mapped unit/category fixed. Source IDs and original import key are provenance.
            $scope = $this->scope($cycle, $actor, $line->unit_id === null ? null : (int) $line->unit_id);
            $input['lineCategory'] = $line->category;
            $row = $this->normalize($cycle, $scope, $input);
            $metadata = $line->metadata ?? [];
            if (isset($row['metadata']['budget_detail'])) $metadata['budget_detail'] = $row['metadata']['budget_detail'];
            else unset($metadata['budget_detail']);
            // Explicit timeline edit only; older service callers must not erase this metadata.
            if (array_key_exists('lineActivityMode',$input)) {
                if (isset($row['metadata'][BudgetActivityPlan::KEY])) $metadata[BudgetActivityPlan::KEY] = $row['metadata'][BudgetActivityPlan::KEY];
                else unset($metadata[BudgetActivityPlan::KEY]);
            }
            $row['metadata'] = $metadata ?: null;
            $previous = $line->only(['name','amount','account_code','period_amounts','metadata','created_by']);
            $line->fill($row);
            if (!$line->isDirty()) return $line;
            // Preserve every previous maker: even the original author cannot approve a later edit.
            $metadata['draft_makers'] = array_values(array_unique(array_filter(array_map('intval', [
                ...($metadata['draft_makers'] ?? []), $line->created_by, $actor,
            ]))));
            $line->metadata = $metadata;
            $line->created_by = $actor;
            $line->save();
            $this->audit->record($cycle->organization_id, $actor, 'budget.draft_updated', 'budget_line', $line->id, [
                'previous' => $previous, 'current' => $line->only(array_keys($previous)),
            ]);
            return $line;
        });
    }

}
