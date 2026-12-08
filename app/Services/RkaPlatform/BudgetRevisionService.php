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

    private function lockedLines(Cycle $cycle, int $unit, array $ids)
    {
        if (!Unit::where('organization_id', $cycle->organization_id)->whereKey($unit)->where('active', true)->exists()) {
            $this->fail('Unit tidak aktif atau tidak tersedia.');
        }
        $lines = BudgetLine::where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->where('unit_id', $unit)->where('status', 'approved')
            ->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($lines->count() !== count($ids)) $this->fail('Baris anggaran berubah atau tidak lagi tersedia.');
        foreach ($lines as $line) {
            if (!empty($line->period_amounts)) {
                $this->fail('Baris dengan rincian periode belum dapat direvisi melalui alur ini.');
            }
            if (DB::table('rka_close_exceptions')->where('organization_id', $cycle->organization_id)
                ->where('cycle_id', $cycle->id)->where('budget_line_id', $line->id)
                ->whereIn('status', ['requested', 'approved'])->exists()) {
                $this->fail('Baris dengan pengecualian materialitas aktif belum dapat direvisi.');
            }
        }
        return $lines;
    }

    private function fingerprint(BudgetLine $line): string
    {
        $attributes = $line->getAttributes();
        ksort($attributes);
        return hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function submit(Cycle $cycle, int $actor, int $unit, array $inputs, array $expected, string $reason): BudgetRevision
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) $this->fail('Isi alasan revisi (5-1000 karakter).');

        return DB::transaction(function () use ($cycle, $actor, $unit, $inputs, $expected, $reason) {
            $cycle = $this->lockedCycle($cycle, $actor);
            $this->assertOpen($cycle);
            $actual = $this->preview->preview($cycle, $actor, $unit, $inputs);
            if (!$expected || $actual !== $expected) $this->fail('Simulasi berubah. Jalankan simulasi kembali.');
            $rows = array_values(array_filter($actual['rows'], fn ($row) => bccomp($row['difference'], '0', 2) !== 0));
            if (!$rows) $this->fail('Tidak ada perubahan nominal.');
            $lines = $this->lockedLines($cycle, $unit, array_column($rows, 'id'));
            if (BudgetRevision::forCycle($cycle)->where('unit_id', $unit)->where('status', 'pending')->exists()) {
                $this->fail('Masih ada revisi unit ini yang menunggu keputusan.');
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
                'requested_by' => $actor, 'reason' => $reason, 'rows' => $rows,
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
                $lines = $this->lockedLines($cycle, (int) $revision->unit_id, array_column($revision->rows, 'id'));
                foreach ($revision->rows as $row) {
                    $line = $lines[$row['id']];
                    if (!hash_equals($row['baseline_hash'], $this->fingerprint($line))) {
                        $this->fail('Anggaran telah berubah. Tolak atau batalkan, kemudian ajukan revisi baru.');
                    }
                    $line->update(['amount' => $row['proposed'], 'approved_by' => $actor, 'approved_at' => now()]);
                    if (bccomp($line->fresh()->amount, $row['proposed'], 2) !== 0) {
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
