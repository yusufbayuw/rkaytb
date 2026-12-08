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

    public function create(Cycle $cycle, int $actor, array $input): BudgetLine
    {
        $this->access->requireRole($cycle->organization_id, $actor, ['owner', 'admin', 'finance', 'unit_manager']);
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
            'lineUnitId' => 'nullable|integer',
        ])->validate();
        $amount = BudgetDetail::amount($v['lineCalculationMode'], $v['lineAmount'] ?? '',
            $v['lineQuantity'] ?? '', $v['lineUnitPrice'] ?? '');
        $detail = BudgetDetail::build($v + ['lineQuantity' => '', 'lineUnitPrice' => ''], $amount);
        return DB::transaction(function () use ($cycle, $actor, $v, $amount, $detail) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)
                ->lockForUpdate()->firstOrFail();
            $membership = $this->access->membership($cycle->organization_id, $actor);
            $finance = count(array_intersect($membership->roles ?? [], ['owner', 'admin', 'finance'])) > 0;
            $unitId = $v['lineUnitId'] ?? null;
            if (!$finance) {
                if (!in_array('unit_manager', $membership->roles ?? [], true) || !$membership->unit_id ||
                    ($unitId !== null && (int) $unitId !== (int) $membership->unit_id)) {
                    throw new AuthorizationException('Hanya boleh menyusun anggaran unit sendiri.');
                }
                $unitId = $membership->unit_id;
                $profile = BudgetSummaryService::profileFor($cycle);
                $categories = is_array($profile) ? array_merge($profile['income_categories'] ?? [], $profile['expense_categories'] ?? []) : [];
                if (!in_array($v['lineCategory'], $categories, true)) {
                    throw ValidationException::withMessages(['lineCategory' => 'Pilih kategori anggaran yang telah ditetapkan keuangan.']);
                }
            }
            if ($cycle->status !== 'draft' || ApprovalRequest::where('organization_id', $cycle->organization_id)
                ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['cycle' => 'Siklus sedang closing atau sudah ditutup.']);
            }
            if ($unitId !== null) {
                Unit::where('organization_id', $cycle->organization_id)->where('active', true)->findOrFail($unitId);
            }
            $periods = BudgetPeriodPlan::normalize($cycle, $v['linePeriods'] ?? [], $amount);
            $line = BudgetLine::create([
                'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id, 'unit_id' => $unitId,
                'name' => trim($v['lineName']), 'category' => trim($v['lineCategory']),
                'account_code' => ($account = trim($v['lineAccountCode'] ?? '')) === '' ? null : $account, 'amount' => $amount,
                'period_amounts' => $periods, 'metadata' => $detail ? ['budget_detail' => $detail] : null,
                'created_by' => $actor,
            ]);
            $this->audit->record($cycle->organization_id, $actor, 'budget.created', 'budget_line', $line->id);
            return $line;
        });
    }
}
