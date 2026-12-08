<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, Cycle, SharedPool, SharedPoolRevision, Unit};
use App\Support\RkaDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reuse the versioned pool consent/approval flow; keep the last approved baseline intact. */
class SharedPoolRevisionService
{
    public function __construct(
        private TenantAccess $access,
        private AuditTrail $audit,
        private SharedCostAllocator $allocator,
        private SharedPoolUnitConsentService $consent,
    ) {}

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['poolRevision' => $message]);
    }

    public function pending(SharedPool $pool): ?SharedPoolRevision
    {
        return SharedPoolRevision::where('organization_id', $pool->organization_id)
            ->where('cycle_id', $pool->cycle_id)->where('pool_id', $pool->id)
            ->where('status', 'pending')->first();
    }

    public function assertOpen(Cycle $cycle): void
    {
        if ($cycle->status !== 'draft') $this->fail('Revisi Sharing Budget hanya untuk siklus terbuka.');
        if (ApprovalRequest::where('organization_id', $cycle->organization_id)
            ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)
            ->where('status', 'pending')->lockForUpdate()->first(['id'])) {
            $this->fail('Selesaikan pengajuan closing terlebih dahulu.');
        }
    }

    private function lock(Cycle $cycle, int $poolId, int $actor): array
    {
        $this->access->requireRole($cycle->organization_id, $actor, ['owner', 'admin', 'finance']);
        $pool = SharedPool::where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->whereKey($poolId)->lockForUpdate()->firstOrFail();
        $lockedCycle = Cycle::where('organization_id', $cycle->organization_id)
            ->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
        $this->assertOpen($lockedCycle);
        return [$lockedCycle, $pool];
    }

    private function noDispute(SharedPool $pool): void
    {
        if (DB::table('rka_sharing_disputes')->where('organization_id', $pool->organization_id)
            ->where('cycle_id', $pool->cycle_id)->where('pool_id', $pool->id)->where('status', 'open')->exists()) {
            $this->fail('Selesaikan sengketa Sharing Budget sebelum merevisi atau membatalkan.');
        }
    }

    public function submit(Cycle $cycle, int $poolId, int $actor, string $amount, string $method,
        array $drivers, string $reason, string $expectedHash): SharedPoolRevision
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) $this->fail('Isi alasan revisi (5-1000 karakter).');
        $amount = RkaDecimal::input($amount, 'poolRevision');
        if (bccomp($amount, '0', 2) <= 0 || !in_array($method, ['equal', 'weighted'], true)) {
            $this->fail('Nominal harus positif dan metode alokasi harus valid.');
        }

        return DB::transaction(function () use ($cycle, $poolId, $actor, $amount, $method, $drivers, $reason, $expectedHash) {
            [$cycle, $pool] = $this->lock($cycle, $poolId, $actor);
            if ($pool->status !== 'approved' || $this->pending($pool) ||
                !hash_equals($this->consent->allocationHash($pool), $expectedHash)) {
                $this->fail('Alokasi telah berubah atau masih menunggu keputusan. Buka ulang revisi.');
            }
            $this->noDispute($pool);
            // Older pools with no reproducible drivers are left intact.
            $this->consent->requireAll($pool, $cycle);
            $affected = $this->consent->affectedUnitIds($pool);
            $weights = [];
            foreach ($drivers as $id => $weight) {
                if ($weight === null || $weight === '' || (is_numeric($weight) && (float) $weight === 0.0)) continue;
                if (!ctype_digit((string) $id) || !in_array((int) $id, $affected, true)) {
                    $this->fail('Daftar unit penerima revisi harus sama dengan alokasi disetujui.');
                }
                $normalized = RkaDecimal::input($weight, 'poolRevision', 3);
                if (bccomp($normalized, '0', 3) <= 0) $this->fail('Bobot setiap penerima harus positif.');
                $weights[(int) $id] = $method === 'equal' ? '1' : $normalized;
            }
            ksort($weights, SORT_NUMERIC);
            if (array_keys($weights) !== $affected ||
                Unit::where('organization_id', $pool->organization_id)->where('active', true)->whereKey($affected)->count() !== count($affected)) {
                $this->fail('Revisi saat ini hanya mendukung daftar penerima aktif yang sama.');
            }
            $candidate = clone $pool;
            $candidate->fill(['amount' => $amount, 'method' => $method, 'drivers' => $weights]);
            $allocations = $this->allocator->preview($candidate);
            $candidate->allocations = $allocations;
            if ($this->consent->affectedUnitIds($candidate) !== $affected ||
                array_reduce($allocations, fn ($sum, $value) => bcadd($sum, $value, 2), '0.00') !== $amount) {
                $this->fail('Hasil revisi harus tetap membebankan semua penerima dan totalnya harus sama dengan nominal pool.');
            }
            if ((string) $pool->amount === $amount && $pool->method === $method && $pool->allocations === $allocations) {
                $this->fail('Tidak ada perubahan nominal atau hasil alokasi.');
            }
            $baseline = $pool->getAttributes();
            // Never reuse a cancelled version; existing versioned signatures remain historical.
            $last = (int) SharedPoolRevision::where('pool_id', $pool->id)->max('version');
            $version = max((int) $pool->version, $last) + 1;
            $pool->update([
                'amount' => $amount, 'method' => $method, 'drivers' => $weights, 'allocations' => $allocations,
                'version' => $version, 'status' => 'draft', 'created_by' => $actor,
                'approved_by' => null, 'approved_at' => null,
            ]);
            $pool->refresh();
            if ((string) $pool->amount !== $amount) $this->fail('Presisi nominal tidak dapat disimpan.');
            $revision = SharedPoolRevision::create([
                'organization_id' => $pool->organization_id, 'cycle_id' => $pool->cycle_id, 'pool_id' => $pool->id,
                'version' => $version, 'requested_by' => $actor, 'reason' => $reason,
                'baseline' => $baseline, 'proposed' => $pool->getAttributes(),
                'proposed_hash' => $this->consent->allocationHash($pool),
            ]);
            if (($cycle->settings['sharing_unit_approval_policy'] ?? '') === 'impact_based') {
                // Conservative formal reapproval. No additional choice of risk or tier by the maker.
                app(SharingImpactGovernance::class)->propose($pool, $actor, 'baseline', 'approve',
                    'Revisi alokasi Sharing Budget: '.$reason);
            }
            $this->audit->record($pool->organization_id, $actor, 'shared_pool_revision.submitted',
                'shared_pool_revision', $revision->id, ['pool_id' => $pool->id, 'version' => $version]);
            app(FinancialReconciliationService::class)->prepareIfChanged($cycle, $actor);
            return $revision;
        });
    }

    public function assertCurrent(SharedPoolRevision $revision, SharedPool $pool, Cycle $cycle): void
    {
        $this->assertOpen($cycle);
        if ((int) $pool->version !== (int) $revision->version ||
            !hash_equals($revision->proposed_hash, $this->consent->allocationHash($pool))) {
            $this->fail('Draf revisi tidak lagi sesuai. Batalkan atau tolak, lalu ajukan ulang.');
        }
        $ids = $this->consent->affectedUnitIds($pool);
        if (Unit::where('organization_id', $pool->organization_id)->where('active', true)->whereKey($ids)->count() !== count($ids)) {
            $this->fail('Unit penerima tidak lagi aktif.');
        }
    }

    public function approved(SharedPoolRevision $revision, SharedPool $pool, Cycle $cycle, int $actor): void
    {
        // Called only inside the existing central approval transaction.
        $revision->update(['status' => 'approved', 'decided_by' => $actor, 'decided_at' => now()]);
        $this->audit->record($pool->organization_id, $actor, 'shared_pool_revision.approved',
            'shared_pool_revision', $revision->id, ['pool_id' => $pool->id, 'version' => $pool->version]);
        app(FinancialReconciliationService::class)->prepareIfChanged($cycle, $actor);
    }

    public function withdraw(Cycle $cycle, int $poolId, int $revisionId, int $actor): void
    {
        DB::transaction(function () use ($cycle, $poolId, $revisionId, $actor) {
            [$cycle, $pool] = $this->lock($cycle, $poolId, $actor);
            $revision = $this->pending($pool);
            if (!$revision || (int) $revision->id !== $revisionId || $pool->status !== 'draft' ||
                (int) $pool->version !== (int) $revision->version) $this->fail('Revisi ini tidak lagi aktif.');
            $this->noDispute($pool);
            $status = (int) $revision->requested_by === $actor ? 'cancelled' : 'rejected';
            $pool->setRawAttributes($revision->baseline);
            if (!$pool->save()) $this->fail('Alokasi awal tidak dapat dipulihkan.');
            $revision->update(['status' => $status, 'decided_by' => $actor, 'decided_at' => now()]);
            $this->audit->record($pool->organization_id, $actor, 'shared_pool_revision.'.$status,
                'shared_pool_revision', $revision->id, ['pool_id' => $pool->id, 'version' => $revision->version]);
            app(FinancialReconciliationService::class)->prepareIfChanged($cycle, $actor);
        });
    }
}
