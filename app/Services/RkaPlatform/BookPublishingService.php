<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{Book, BookSection, BudgetLine, SharedPool, Synthesis, NarrativeConflict, JournalLine, Cycle};
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookPublishingService
{
    public function __construct(private TenantAccess $access, private AuditTrail $audit) {}

    public function saveSection(BookSection $section, int $actor, string $content): void
    {
        DB::transaction(function () use ($section, $actor, $content) {
            $book = Book::whereKey($section->book_id)->lockForUpdate()->firstOrFail();
            $this->access->requireRole($book->organization_id, $actor, ['owner','admin','editor']);
            $section = $book->sections()->lockForUpdate()->findOrFail($section->id);
            if (($section->block_type ?? 'narrative') !== 'narrative') {
                throw ValidationException::withMessages(['section' => 'Bagian keuangan otomatis bersumber dari data terverifikasi, bukan diisi manual.']);
            }
            if ($book->status !== 'draft' || ($section->status === 'approved' && $book->kind !== 'planning')) {
                throw ValidationException::withMessages(['section' => 'Bagian telah dikunci.']);
            }
            $references = $section->source_references ?? [];
            unset($references['planning_source_hash']);
            $section->update(['content' => $content, 'status' => 'review', 'last_edited_by' => $actor,
                'source_references' => $references ?: null]);
            $this->audit->record($book->organization_id, $actor, 'book.section.updated', 'book_section', $section->id);
        });
    }

    public function approveSection(BookSection $section, int $actor, ?string $expected = null): void
    {
        DB::transaction(function () use ($section, $actor, $expected) {
            $book = Book::whereKey($section->book_id)->lockForUpdate()->firstOrFail();
            $this->access->requireRole($book->organization_id, $actor, ['owner','admin','reviewer']);
            $section = $book->sections()->lockForUpdate()->findOrFail($section->id);
            if ($book->status !== 'draft' || ($section->status !== 'review' &&
                !($book->kind === 'planning' && $section->status === 'approved')) ||
                (int)$section->last_edited_by === $actor) {
                throw new AuthorizationException('Review independen diperlukan.');
            }
            $references = $section->source_references ?? [];
            if ($book->kind === 'planning') {
                $cycle = Cycle::where('organization_id', $book->organization_id)->whereKey($book->cycle_id)->lockForUpdate()->firstOrFail();
                $plan = app(PlanningBookReport::class)->capture($cycle, true);
                if (!$expected || !hash_equals(self::reviewFingerprint($section, $plan['planning_source_hash']), $expected)) {
                    throw ValidationException::withMessages(['book' => 'Sumber anggaran berubah. Periksa pratinjau buku kembali.']);
                }
                $references['planning_source_hash'] = $plan['planning_source_hash'];
            } elseif (($section->block_type ?? 'narrative') !== 'narrative') {
                $cycle = Cycle::where('organization_id', $book->organization_id)->findOrFail($book->cycle_id);
                $this->officialClosing($cycle);
            }
            $section->update(['status' => 'approved', 'source_references' => $references ?: null]);
            $this->audit->record($book->organization_id, $actor, 'book.section.approved', 'book_section', $section->id,
                $book->kind === 'planning' ? ['planning_source_hash' => $references['planning_source_hash']] : []);
        }, 3);
    }

    private function officialClosing(Cycle $cycle): array
    {
        if ($cycle->status !== 'closed') {
            throw ValidationException::withMessages(['book' => 'Buku resmi memerlukan closing siklus yang telah disahkan.']);
        }
        $closing = DB::table('rka_cycle_closings')->where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->orderByDesc('version')->first();
        if (!$closing) {
            throw ValidationException::withMessages(['book' => 'Snapshot closing belum tersedia.']);
        }
        $recon = DB::table('rka_reconciliation_runs')->where('organization_id', $cycle->organization_id)
            ->where('cycle_id', $cycle->id)->where('id', $closing->reconciliation_id)->first();
        if (!$recon || $recon->status !== 'verified' || $recon->source_hash !== $closing->source_hash) {
            throw ValidationException::withMessages(['book' => 'Rekonsiliasi sumber tidak sah.']);
        }
        $report = json_decode($closing->report, true, 512, JSON_THROW_ON_ERROR);
        if (($report['blocker_count'] ?? 1) !== 0 ||
            hash('sha256', json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) !== $closing->report_hash ||
            app(FinancialReconciliationService::class)->calculate($cycle)['source_hash'] !== $closing->source_hash) {
            throw ValidationException::withMessages(['book' => 'Data closing atau hash laporan berubah; buku resmi diblokir.']);
        }
        return ['closing' => $closing, 'report' => $report];
    }

    /** Readiness for the planning task and button; publish still revalidates under locks. */
    public static function planningReady(Book $book, $sections, string $source, int $actor): bool
    {
        return config('rka_platform.enable_official_publication', false) &&
            $book->kind === 'planning' && $book->status === 'draft' && $source !== '' &&
            $sections->contains(fn ($s) => $s->block_type === 'consolidated') &&
            $sections->contains(fn ($s) => in_array($s->block_type,['unit_budget','unit_kpi'],true)) &&
            $sections->every(fn ($s) => $s->status === 'approved' &&
                ($s->source_references['planning_source_hash'] ?? '') === $source &&
                (int)$s->last_edited_by !== $actor &&
                (!$s->required || ($s->block_type ?? 'narrative') !== 'narrative' || trim((string)$s->content) !== ''));
    }

    public function publish(Book $book, int $actor, ?string $expected = null): Book
    {
        $this->access->requireRole($book->organization_id, $actor, ['owner', 'publisher']);
        if (!config('rka_platform.enable_official_publication', false)) {
            throw ValidationException::withMessages(['book' => 'Penerbitan resmi belum diaktifkan oleh pengelola sistem.']);
        }
        return DB::transaction(function () use ($book, $actor, $expected) {
            $book = Book::query()->lockForUpdate()->findOrFail($book->id);
            if ($book->status !== 'draft') throw ValidationException::withMessages(['book' => 'Buku tidak dalam status draft.']);
            $cycle = Cycle::query()->where('organization_id', $book->organization_id)->whereKey($book->cycle_id)->lockForUpdate()->firstOrFail();
            $planning = $book->kind === 'planning';
            $financial = $planning ? null : $this->officialClosing($cycle);
            $sections = $book->sections()->lockForUpdate()->get();
            if (!$sections->count() || $sections->contains(fn ($s) => $s->required &&
                    ($s->status !== 'approved' || (($s->block_type ?? 'narrative') === 'narrative' && !trim((string)$s->content)))) ||
                $sections->contains(fn ($s) => $s->status !== 'approved')) {
                throw ValidationException::withMessages(['book' => 'Seluruh bagian harus disetujui dan bagian wajib tidak boleh kosong.']);
            }
            if ($sections->contains(fn ($s) => (int)$s->last_edited_by === $actor)) {
                throw new AuthorizationException('Penerbit tidak boleh menyetujui isi yang terakhir ditulisnya sendiri.');
            }
            if (NarrativeConflict::query()->where('organization_id', $book->organization_id)->where('status', 'open')
                ->whereHas('instance', fn ($q) => $q->where('cycle_id', $book->cycle_id))->exists()) {
                throw ValidationException::withMessages(['book' => 'Konflik narasi pada siklus belum diselesaikan.']);
            }
            if (BudgetLine::query()->where('organization_id', $book->organization_id)
                ->where('cycle_id', $book->cycle_id)->where('status', '!=', 'approved')->exists() ||
                SharedPool::query()->where('organization_id', $book->organization_id)
                ->where('cycle_id', $book->cycle_id)->where('status', '!=', 'approved')->exists()) {
                throw ValidationException::withMessages(['book' => 'Seluruh anggaran dan alokasi wajib disahkan sebelum buku diterbitkan.']);
            }
            if ($planning) {
                $plan = app(PlanningBookReport::class)->capture($cycle, true);
                if (!$sections->contains(fn ($s) => $s->block_type === 'consolidated') ||
                    !$sections->contains(fn ($s) => in_array($s->block_type, ['unit_budget','unit_kpi'], true))) {
                    throw ValidationException::withMessages(['book' => 'Buku perencanaan memerlukan rekap organisasi dan anggaran per unit.']);
                }
                foreach ($sections as $section) {
                    if (!hash_equals($plan['planning_source_hash'], $section->source_references['planning_source_hash'] ?? '')) {
                        throw ValidationException::withMessages(['book' => 'Data anggaran berubah sejak review. Tinjau kembali bagian buku.']);
                    }
                }
                if (!$expected || !hash_equals(self::publicationFingerprint($book, $sections, $plan['planning_source_hash']), $expected)) {
                    throw ValidationException::withMessages(['book' => 'Pratinjau penerbitan berubah. Periksa kembali.']);
                }
                $prior = Book::where('organization_id', $book->organization_id)->where('cycle_id', $cycle->id)
                    ->where('kind', 'planning')->where('status', 'published')->orderByDesc('id')->get()
                    ->sortByDesc(fn ($item) => (int) ($item->snapshot['planning_version'] ?? 0))->first();
                $snapshot = $plan + [
                    'reporting_schema_version' => 14, 'document_kind' => 'planning',
                    'planning_version' => (int) ($prior?->snapshot['planning_version'] ?? 0) + 1,
                    'supersedes_book_id' => $prior?->id, 'template_id' => $book->template_id, 'title' => $book->title,
                    'sections' => $this->sectionSnapshot($sections),
                ];
                return $this->freeze($book, $actor, $snapshot);
            }
            if (JournalLine::query()->where('organization_id', $book->organization_id)
                ->whereBetween('posted_on', [$cycle->starts_on, $cycle->ends_on])
                ->where('entry_kind', 'unmapped')->where('posting_status', 'posted')->exists()) {
                throw ValidationException::withMessages(['book' => 'Jurnal posted belum terpetakan.']);
            }
            $snapshot = [
                'reporting_schema_version' => 4,
                'organization_name' => $book->organization->name,
                'brand_name' => $book->organization->brand_name ?: $book->organization->name,
                'cycle_name' => $cycle->name,
                'organization_id' => $book->organization_id,
                'cycle_id' => $book->cycle_id,
                'template_id' => $book->template_id,
                'title' => $book->title,
                'currency' => $book->organization->currency,
                'brand_color' => $book->organization->primary_color,
                'units' => \App\Models\RkaPlatform\Unit::where('organization_id', $book->organization_id)
                    ->orderBy('id')->get(['id','code','name'])->toArray(),
                'sections' => $this->sectionSnapshot($sections),
                'closing' => ['id' => $financial['closing']->id,
                    'version' => $financial['closing']->version,
                    'reconciliation_id' => $financial['closing']->reconciliation_id,
                    'source_hash' => $financial['closing']->source_hash,
                    'report_hash' => $financial['closing']->report_hash,
                    'closed_at' => $financial['closing']->closed_at],
                'financial_report' => $financial['report'],
                'budgets' => BudgetLine::query()->where('organization_id', $book->organization_id)
                    ->where('cycle_id', $book->cycle_id)->where('status', 'approved')
                    ->orderBy('id')->get(['unit_id','account_code','category','name','amount','period_amounts','metadata'])
                    ->map(function ($line) {
                        $row = $line->only(['unit_id','account_code','category','name','amount','period_amounts']);
                        $row['detail'] = BudgetDetail::effective($line->metadata, $line->amount);
                        return $row;
                    })->all(),
                'shared_pools' => SharedPool::query()->where('organization_id', $book->organization_id)
                    ->where('cycle_id', $book->cycle_id)->where('status', 'approved')
                    ->orderBy('id')->get(['code','name','amount','allocations','method','version'])->toArray(),
                'syntheses' => Synthesis::query()->where('organization_id', $book->organization_id)->where('status', 'verified')
                    ->whereHas('instance', fn ($q) => $q->where('cycle_id', $book->cycle_id))
                    ->orderBy('id')->get(['instance_id','content','version','verified_at'])->toArray(),
            ];
            return $this->freeze($book, $actor, $snapshot);
        }, 3);
    }

    public static function reviewFingerprint(BookSection $section, string $source): string
    {
        return hash('sha256', json_encode([$source, $section->getAttributes()], JSON_THROW_ON_ERROR));
    }

    public static function publicationFingerprint(Book $book, $sections, string $source): string
    {
        return hash('sha256', json_encode([$source, $book->getAttributes(),
            $sections->map->getAttributes()->all()], JSON_THROW_ON_ERROR));
    }

    private function sectionSnapshot($sections): array
    {
        return $sections->map(fn ($s) => ['code' => $s->code, 'title' => $s->title,
            'content' => $s->content, 'required' => $s->required,
            'block_type' => $s->block_type === 'unit_kpi' ? 'unit_budget' : ($s->block_type ?? 'narrative')])->all();
    }

    /** MySQL JSON may reorder object keys; new planning snapshots use a stable digest. */
    public static function snapshotHash(array $snapshot): string
    {
        unset($snapshot['sha256']);
        if (($snapshot['document_kind'] ?? '') === 'planning' && ($snapshot['reporting_schema_version'] ?? 0) >= 8) {
            $sort = function (mixed $value) use (&$sort): mixed {
                if (!is_array($value)) return $value;
                if (!array_is_list($value)) ksort($value,SORT_STRING);
                foreach ($value as &$item) $item = $sort($item);
                unset($item);
                return $value;
            };
            $snapshot = $sort($snapshot);
        }
        return hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR));
    }

    private function freeze(Book $book, int $actor, array $snapshot): Book
    {
        $issued = now();
        if (($snapshot['document_kind'] ?? '') === 'planning' && ($snapshot['reporting_schema_version'] ?? 0)>=14) {
            $snapshot['publication_record'] = ['issued_at'=>$issued->toIso8601String(),'book_id'=>$book->id];
        }
        $snapshot['sha256'] = self::snapshotHash($snapshot);
        $book->update(['snapshot' => $snapshot, 'status' => 'published', 'published_at' => $issued, 'approved_by' => $actor]);
        $this->audit->record($book->organization_id, $actor, 'book.published', 'book', $book->id,
            ['sha256' => $snapshot['sha256'], 'kind' => $book->kind]);
        return $book;
    }
}
