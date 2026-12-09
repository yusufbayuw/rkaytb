<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, BudgetLine, SharedPool, Cycle};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinancialApprovalService
{
    public function __construct(private TenantAccess $access, private AuditTrail $audit) {}

    public static function reviewFingerprint(BudgetLine $line, Cycle $cycle): string
    {
        return hash('sha256',json_encode([
            BudgetDraftService::fingerprint($line), BudgetSummaryService::profileFor($cycle),
        ],JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function approveBudget(BudgetLine $line, int $reviewerId, ?string $expected = null): BudgetLine
    {
        $this->access->requireRole($line->organization_id, $reviewerId, ['owner','admin','finance']);
        return DB::transaction(function () use ($line, $reviewerId, $expected) {
            $cycle = Cycle::where('organization_id', $line->organization_id)->whereKey($line->cycle_id)
                ->lockForUpdate()->firstOrFail();
            if ($cycle->status !== 'draft' || ApprovalRequest::where('organization_id', $cycle->organization_id)
                ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['budget' => 'Periode sedang closing atau sudah ditutup.']);
            }
            $locked = BudgetLine::where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id)
                ->lockForUpdate()->findOrFail($line->id);
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['budget' => 'Anggaran tidak berada dalam status draft.']);
            }
            if ($locked->isMaker($reviewerId)) {
                throw new AuthorizationException('Penyusun anggaran tidak boleh menyetujui pekerjaannya sendiri.');
            }
            if ($expected !== null && !hash_equals($expected, self::reviewFingerprint($locked,$cycle))) {
                throw ValidationException::withMessages(['budget' => 'Draf atau klasifikasi berubah sejak ditampilkan. Periksa ulang sebelum menyetujui.']);
            }
            if (array_key_exists(BudgetActivityPlan::KEY,$locked->metadata ?? []) &&
                BudgetActivityPlan::read($cycle,$locked->metadata[BudgetActivityPlan::KEY]) === null) {
                throw ValidationException::withMessages(['budget'=>'Jadwal kegiatan tidak valid. Koreksi draf sebelum menyetujui.']);
            }
            $locked->update(['status' => 'approved', 'approved_by' => $reviewerId, 'approved_at' => now()]);
            $this->audit->record($locked->organization_id, $reviewerId, 'budget.approved', 'budget_line', $locked->id);
            return $locked;
        });
    }

    public function approvePool(SharedPool $pool, int $reviewerId, ?int $expectedVersion = null): SharedPool
    {
        $this->access->requireRole($pool->organization_id, $reviewerId, ['owner','admin','finance']);
        return DB::transaction(function () use ($pool, $reviewerId, $expectedVersion) {
            $locked = SharedPool::query()->lockForUpdate()->findOrFail($pool->id);
            if (Cycle::where('organization_id', $locked->organization_id)->whereKey($locked->cycle_id)
                ->where('status', 'draft')->doesntExist()) {
                throw ValidationException::withMessages(['pool' => 'Periode tidak dapat disahkan setelah closing.']);
            }
            if ($locked->status !== 'draft' || empty($locked->allocations)) {
                throw ValidationException::withMessages(['pool' => 'Alokasi belum lengkap atau tidak lagi draft.']);
            }
            if ($locked->created_by === $reviewerId) {
                throw new AuthorizationException('Penyusun alokasi tidak boleh menyetujui hasilnya sendiri.');
            }
            $cycle = Cycle::where('organization_id', $locked->organization_id)
                ->whereKey($locked->cycle_id)->lockForUpdate()->firstOrFail();
            if ($cycle->status !== 'draft') {
                throw ValidationException::withMessages(['pool' => 'Periode sudah ditutup.']);
            }
            $revisions = app(SharedPoolRevisionService::class);
            $revision = $revisions->pending($locked);
            if (($revision || $expectedVersion !== null) && $expectedVersion !== (int) $locked->version) {
                throw ValidationException::withMessages(['pool' => 'Versi alokasi berubah. Buka kembali sebelum menyetujui.']);
            }
            if ($revision) $revisions->assertCurrent($revision, $locked, $cycle);
            // Re-check amount, all recipients, versioned signatures and disputes under lock.
            app(SharedPoolUnitConsentService::class)->requireAll($locked, $cycle);
            $consentingReviewer = DB::table('rka_shared_pool_unit_consents')
                ->where('pool_id', $locked->id)->where('pool_version', $locked->version)
                ->where('approved_by', $reviewerId)->exists();
            if ($consentingReviewer) {
                throw new AuthorizationException('Reviewer pusat tidak boleh menyetujui alokasi yang ditandatanganinya sebagai unit.');
            }
            $locked->update(['status' => 'approved', 'approved_by' => $reviewerId, 'approved_at' => now()]);
            $this->audit->record($locked->organization_id, $reviewerId, 'shared_pool.approved', 'shared_pool', $locked->id);
            if ($revision) $revisions->approved($revision, $locked, $cycle, $reviewerId);
            return $locked;
        });
    }
}
