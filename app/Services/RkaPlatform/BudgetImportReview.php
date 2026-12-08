<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, BudgetLine, Cycle, Unit};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BudgetImportReview
{
    private const LIMIT = 500;

    public function __construct(private TenantAccess $access, private FinancialApprovalService $approval) {}

    /** Imported drafts only: ordinary manual drafts keep their individual review workflow. */
    public static function eligible(Cycle $cycle, int $reviewer): Builder
    {
        return BudgetLine::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)
            ->where('status', 'draft')->whereNotNull('unit_id')
            ->whereNotNull('created_by')->independentOf($reviewer)
            ->whereNotNull('metadata->budget_import_key');
    }

    public function preview(Cycle $cycle, int $reviewer, int $unitId): array
    {
        return $this->snapshot($cycle, $reviewer, $unitId, false);
    }

    private function snapshot(Cycle $cycle, int $reviewer, int $unitId, bool $lock): array
    {
        $this->access->requireRole($cycle->organization_id, $reviewer, ['owner', 'admin', 'finance']);
        $unit = Unit::where('organization_id', $cycle->organization_id)->findOrFail($unitId);
        $query = self::eligible($cycle, $reviewer)->where('unit_id', $unitId)->oldest('id')->limit(self::LIMIT + 1);
        $lines = ($lock ? $query->lockForUpdate() : $query)->get();
        $more = $lines->count() > self::LIMIT;
        $lines = $lines->take(self::LIMIT);
        $totals = [];
        foreach ($lines as $line) {
            $totals[$line->category] = bcadd($totals[$line->category] ?? '0.00', $line->amount, 2);
        }
        $pending = ApprovalRequest::where('organization_id', $cycle->organization_id)
            ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)->where('status', 'pending')->exists();
        return [
            'unit' => $unit->name, 'lines' => $lines, 'totals' => $totals, 'more' => $more,
            'available' => $cycle->status === 'draft' && !$pending,
            'fingerprint' => hash('sha256', json_encode([
                $cycle->organization_id, $cycle->id, $reviewer, $unitId, $unit->name, $more,
                BudgetSummaryService::profileFor($cycle),
                $lines->map(fn ($line) => $line->getAttributes())->all(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
        ];
    }

    /** Never approve newly arrived, changed, own or out-of-scope lines without a fresh preview. */
    public function approve(Cycle $cycle, int $reviewer, int $unitId, string $expected): int
    {
        return DB::transaction(function () use ($cycle, $reviewer, $unitId, $expected) {
            $cycle = Cycle::where('organization_id', $cycle->organization_id)->whereKey($cycle->id)
                ->lockForUpdate()->firstOrFail();
            $review = $this->snapshot($cycle, $reviewer, $unitId, true);
            if (!$review['available'] || $review['lines']->isEmpty() || $expected === '' ||
                !hash_equals($expected, $review['fingerprint'])) {
                throw ValidationException::withMessages(['importReview' => 'Rincian berubah atau siklus tidak tersedia. Periksa ulang sebelum menyetujui.']);
            }
            foreach ($review['lines'] as $line) {
                $this->approval->approveBudget($line, $reviewer);
            }
            return $review['lines']->count();
        });
    }
}
