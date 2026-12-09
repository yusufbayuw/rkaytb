<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{ApprovalRequest, BudgetLine, BudgetRevision, Cycle, Organization, Unit};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A small maker/checker flow on approved budget lines; no new roles or approval engine. */
class BudgetRevisionService
{
    public function __construct(
        private TenantAccess $access,
        private BudgetChangePreview $preview,
        private FinancialReconciliationService $reconciliation,
        private AuditTrail $audit,
    ) {}

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['budgetRevision' => $message]);
    }

    private function lockedCycle(Cycle $cycle, int $actor): Cycle
    {
        $locked = Cycle::where('organization_id', $cycle->organization_id)
            ->whereKey($cycle->id)->lockForUpdate()->firstOrFail();
        $this->access->requireRole($locked->organization_id, $actor, ['owner', 'admin', 'finance']);
        return $locked;
    }

    private function assertOpen(Cycle $cycle): void
    {
        if ($cycle->status !== 'draft') $this->fail('Revisi hanya dapat diterapkan pada siklus terbuka.');
        if (Organization::whereKey($cycle->organization_id)->value('currency') !== 'IDR') {
            $this->fail('Revisi pagu saat ini hanya mendukung IDR.');
        }
        if (ApprovalRequest::where('organization_id', $cycle->organization_id)
            ->where('subject_type', 'cycle')->where('subject_id', $cycle->id)
            ->where('status', 'pending')->exists()) {
            $this->fail('Selesaikan pengajuan closing terlebih dahulu.');
        }
    }

    private function lockedLines(Cycle $cycle, int $unit, array $rows, ?int $destination = null)
    {
        $units = $destination === null ? [$unit] : [$unit, $destination];
        $ids = array_column($rows, 'id');
        if (Unit::where('organization_id', $cycle->organization_id)->whereKey($units)->where('active', true)->count() !== count($units)) {
            $this->fail('Unit tidak aktif atau tidak tersedia.');
        }
        $lines = BudgetLine::where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->whereIn('unit_id', $units)->where('status', 'approved')
            ->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($lines->count() !== count($ids)) $this->fail('Baris anggaran berubah atau tidak lagi tersedia.');
        foreach ($rows as $row) {
            $line = $lines[$row['id']];
            if ((int) $line->unit_id !== (int) ($row['unit_id'] ?? $unit)) {
                $this->fail('Unit baris anggaran telah berubah.');
            }
            $this->assertSchedule($cycle, $line, $row);
            if (($row['activity_only'] ?? false) === true) $this->assertActivity($cycle,$line,$row,$destination);
            if (DB::table('rka_close_exceptions')->where('organization_id', $cycle->organization_id)
                ->where('cycle_id', $cycle->id)->where('budget_line_id', $line->id)
                ->whereIn('status', ['requested', 'approved'])->exists()) {
                $this->fail('Baris dengan pengecualian materialitas aktif belum dapat direvisi.');
            }
        }
        return $lines;
    }

    private function assertSchedule(Cycle $cycle, BudgetLine $line, array $row): void
    {
        if (!BudgetPeriodPlan::hasSchedule($line->period_amounts)) {
            if (isset($row['baseline_periods']) || isset($row['proposed_periods'])) $this->fail('Rencana bulanan berubah. Ajukan ulang.');
            return;
        }
        $current = BudgetPeriodPlan::read($cycle, $line->period_amounts, $line->amount);
        $proposed = BudgetPeriodPlan::read($cycle, $row['proposed_periods'] ?? null, $row['proposed']);
        if ($current === null || $proposed === null || $current !== ($row['baseline_periods'] ?? null) ||
            $proposed !== $row['proposed_periods']) {
            $this->fail('Rencana bulanan berubah atau tidak lengkap. Ajukan ulang.');
        }
    }

    private function assertActivity(Cycle $cycle,BudgetLine $line,array $row,?int $destination): void
    {
        $raw = $line->metadata[BudgetActivityPlan::KEY] ?? null;
        $current = BudgetActivityPlan::read($cycle,$raw);
        $invalid = $raw !== null && $current === null;
        $proposed = $row['proposed_activity'] ?? null;
        if ($destination !== null || !is_string($row['activity_base_hash'] ?? null) ||
            !hash_equals($row['activity_base_hash'],BudgetDraftService::fingerprint($line)) || !array_key_exists('baseline_activity',$row) ||
            !array_key_exists('proposed_activity',$row) || $row['baseline_activity'] !== $current ||
            ($row['baseline_activity_invalid'] ?? false) !== $invalid ||
            ($proposed !== null && BudgetActivityPlan::read($cycle,$proposed) !== $proposed) ||
            (!$invalid && $current === $proposed) ||
            $row['baseline'] !== $line->amount || $row['proposed'] !== $line->amount ||
            $row['difference'] !== '0.00' ||
            ($row['baseline_periods'] ?? null) !== ($row['proposed_periods'] ?? null)) {
            $this->fail('Jadwal kegiatan atau dasar anggaran berubah/tidak valid. Ajukan ulang.');
        }
    }

    private function fingerprint(BudgetLine $line): string
    {
        $attributes = $line->getAttributes();
        ksort($attributes);
        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function submit(Cycle $cycle, int $actor, int $unit, array $inputs, array $expected, string $reason, ?int $destination = null, bool $activityOnly = false): BudgetRevision
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) $this->fail('Isi alasan revisi (5-1000 karakter).');

        return DB::transaction(function () use ($cycle, $actor, $unit, $inputs, $expected, $reason, $destination, $activityOnly) {
            $cycle = $this->lockedCycle($cycle, $actor);
            $this->assertOpen($cycle);
            $actual = $this->preview->preview($cycle, $actor, $unit, $inputs, $destination, $activityOnly);
            if (!$expected || $actual !== $expected) $this->fail('Simulasi berubah. Jalankan simulasi kembali.');
            $rows = array_values(array_filter($actual['rows'], BudgetChangePreview::changed(...)));
            if (!$rows) $this->fail('Tidak ada perubahan nominal, rencana bulanan atau jadwal kegiatan.');
            $lines = $this->lockedLines($cycle, $unit, $rows, $destination);
            $units = $destination === null ? [$unit] : [$unit, $destination];
            if (BudgetRevision::forCycle($cycle)->where('status', 'pending')
                ->where(fn ($query) => $query->whereIn('unit_id', $units)
                    ->orWhereIn('destination_unit_id', $units))->exists()) {
                $this->fail('Masih ada revisi pada unit terkait yang menunggu keputusan.');
            }
            foreach ($rows as &$row) {
                $line = $lines[$row['id']];
                if (bccomp($line->amount, $row['baseline'], 2) !== 0 ||
                    $line->name !== $row['name'] || $line->category !== $row['category']) {
                    $this->fail('Anggaran berubah. Jalankan simulasi kembali.');
                }
                $row['baseline_hash'] = $this->fingerprint($line);
                $row['before'] = $line->getAttributes();
            }
            unset($row);
            $revision = BudgetRevision::create([
                'organization_id' => $cycle->organization_id, 'cycle_id' => $cycle->id, 'unit_id' => $unit,
                'destination_unit_id' => $destination, 'requested_by' => $actor, 'reason' => $reason, 'rows' => $rows,
            ]);
            $this->audit->record($cycle->organization_id, $actor, 'budget_revision.submitted', 'budget_revision', $revision->id);
            return $revision;
        });
    }

    public function decide(Cycle $cycle, int $revisionId, int $actor, string $decision): void
    {
        if (!in_array($decision, ['approved', 'rejected', 'cancelled'], true)) $this->fail('Keputusan tidak valid.');

        DB::transaction(function () use ($cycle, $revisionId, $actor, $decision) {
            $cycle = $this->lockedCycle($cycle, $actor);
            $revision = BudgetRevision::forCycle($cycle)->whereKey($revisionId)->lockForUpdate()->firstOrFail();
            if ($revision->status !== 'pending') $this->fail('Revisi sudah selesai.');
            $own = (int) $revision->requested_by === $actor;
            if (($decision === 'cancelled' && !$own) || ($decision !== 'cancelled' && $own)) {
                throw new AuthorizationException('Pengusul hanya dapat membatalkan; keputusan oleh pemeriksa independen.');
            }
            if ($decision === 'approved') {
                $this->assertOpen($cycle);
                $destination = $revision->destination_unit_id === null ? null : (int) $revision->destination_unit_id;
                $lines = $this->lockedLines($cycle, (int) $revision->unit_id, $revision->rows, $destination);
                if ($destination !== null) {
                    $rows = $revision->rows;
                    $amount = bcsub($rows[0]['baseline'], $rows[0]['proposed'], 2);
                    $preview = $this->preview->preview($cycle, $actor, (int) $revision->unit_id, [
                        ['id' => (string) $rows[0]['id'], 'amount' => $amount, 'month' => $rows[0]['period_month'] ?? ''],
                        ['id' => (string) $rows[1]['id'], 'amount' => '', 'month' => $rows[1]['period_month'] ?? ''],
                    ], $destination);
                    foreach ($preview['rows'] as $i => $row) {
                        if ($row != array_diff_key($rows[$i], array_flip(['baseline_hash', 'before']))) {
                            $this->fail('Pagu transfer berubah. Ajukan ulang.');
                        }
                    }
                }
                foreach ($revision->rows as $row) {
                    $line = $lines[$row['id']];
                    if (!hash_equals($row['baseline_hash'], $this->fingerprint($line))) {
                        $this->fail('Anggaran telah berubah. Tolak atau batalkan, kemudian ajukan revisi baru.');
                    }
                    if (($row['activity_only'] ?? false) === true) {
                        // Preserve the original financial approval and all monetary data.
                        $metadata = $line->metadata ?? [];
                        if ($row['proposed_activity'] === null) unset($metadata[BudgetActivityPlan::KEY]);
                        else $metadata[BudgetActivityPlan::KEY] = $row['proposed_activity'];
                        $before = $line->only(['amount','period_amounts','approved_by','approved_at','created_by','status']);
                        $line->update(['metadata'=>$metadata ?: null]);
                        $stored = $line->fresh();
                        if ($before !== $stored->only(array_keys($before)) ||
                            ($stored->metadata[BudgetActivityPlan::KEY] ?? null) !== $row['proposed_activity']) {
                            $this->fail('Jadwal kegiatan tidak dapat disimpan tanpa mengubah anggaran.');
                        }
                        continue;
                    }
                    $changes = ['amount' => $row['proposed'], 'approved_by' => $actor, 'approved_at' => now()];
                    if (isset($row['proposed_periods'])) $changes['period_amounts'] = $row['proposed_periods'];
                    $line->update($changes);
                    $stored = $line->fresh();
                    if (bccomp($stored->amount, $row['proposed'], 2) !== 0 ||
                        (isset($row['proposed_periods']) &&
                            BudgetPeriodPlan::read($cycle, $stored->period_amounts, $stored->amount) !== $row['proposed_periods'])) {
                        $this->fail('Presisi nominal tidak dapat disimpan; revisi dibatalkan.');
                    }
                }
            }
            $revision->update(['status' => $decision, 'decided_by' => $actor, 'decided_at' => now()]);
            $this->audit->record($cycle->organization_id, $actor, 'budget_revision.'.$decision, 'budget_revision', $revision->id);
            if ($decision === 'approved') {
                // Commit the approved change and the new, unverified reconciliation together.
                $this->reconciliation->prepareIfChanged($cycle, $actor);
            }
        });
    }
}
