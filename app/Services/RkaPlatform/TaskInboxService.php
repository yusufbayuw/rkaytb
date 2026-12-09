<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{Answer, ApprovalRequest, Book, BudgetLine, BudgetRevision, Cycle, EvidenceRecord, Invitation, JournalBatch, Membership, QuestionInstance, SharedPool, Synthesis, Unit};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Read-only, tenant-scoped tasks. A task never grants a permission or an approval. */
class TaskInboxService
{
    public function forCycle(int $org, int $cycle, int $user, ?string $planningHash = null, bool $includeBookTasks = true): array
    {
        $member = Membership::where('organization_id', $org)->where('user_id', $user)
            ->where('active', true)->first();
        if (!$member) return [];
        $currentCycle = Cycle::where('organization_id', $org)->find($cycle);
        if (!$currentCycle) return [];
        $roles = $member->roles ?? [];
        $manager = (bool)array_intersect($roles, ['owner', 'admin']);
        $finance = (bool)array_intersect($roles, ['owner', 'admin', 'finance']);
        $reviewer = (bool)array_intersect($roles, ['owner', 'admin', 'reviewer']);
        $tasks = [];
        $add = static function (string $key, string $title, string $detail, string $action, int $id, ?string $due = null, array $context = []) use (&$tasks) {
            $tasks[] = compact('key','title','detail','action','id','due') + $context;
        };

        $invites = Invitation::where('organization_id', $org)->where('invited_user_id', $user)
            ->whereIn('status', ['invited', 'accepted'])->where('expires_at', '>', now())
            ->whereHas('instance', fn ($q) => $q->where('organization_id', $org)
                ->where('cycle_id', $cycle)->where('status', 'open'))
            ->with('instance')->limit(40)->get();
        foreach ($invites as $invite) {
            if ($invite->status === 'invited') {
                $add('invite:'.$invite->id, 'Tanggapi undangan kontribusi',
                    $invite->instance->prompt_snapshot, 'accept_invite', $invite->id,
                    $invite->expires_at->toDateTimeString());
            } elseif (!Answer::where('instance_id', $invite->instance_id)->where('author_id', $user)->exists()) {
                $add('answer:'.$invite->instance_id, 'Isi jawaban yang ditugaskan',
                    $invite->instance->prompt_snapshot, 'open_question', $invite->instance_id,
                    $invite->instance->due_at?->toDateTimeString() ?? $invite->expires_at->toDateTimeString());
            }
        }

        // Read only latest IDs, not answer contents, when routing narrative work.
        $sourceIds = [];
        $latestIds = static function (QuestionInstance $instance) use (&$sourceIds, $org): array {
            return $sourceIds[$instance->id] ??= Answer::where('organization_id',$org)
                ->where('instance_id',$instance->id)->orderBy('author_id')->orderByDesc('revision')
                ->get(['id','author_id'])->unique('author_id')->pluck('id')->all();
        };
        foreach (QuestionInstance::where('organization_id', $org)->where('cycle_id', $cycle)
            ->where('status', 'open')->where('owner_user_id', $user)->limit(40)->get() as $instance) {
            if (!Answer::where('instance_id', $instance->id)->where('author_id', $user)->exists()) {
                $add('owner-answer:'.$instance->id, 'Isi jawaban sebagai penanggung jawab',
                    $instance->prompt_snapshot, 'open_question', $instance->id,
                    $instance->due_at?->toDateTimeString());
            }
            $ids = $latestIds($instance);
            if ($ids) {
                $versions = Synthesis::where('organization_id',$org)->where('instance_id',$instance->id)
                    ->whereIn('status',['pending_review','verified'])->get(['id','source_answer_ids']);
                if (!$versions->contains(fn ($s) => SynthesisDraftService::sourcesCurrent($s->source_answer_ids,$ids))) {
                    $add('synthesis:'.$instance->id, $versions->isEmpty() ? 'Tinjau draf sintesis' : 'Perbarui draf sintesis',
                        $instance->prompt_snapshot,'open_question',$instance->id,$instance->due_at?->toDateTimeString());
                }
            }
        }

        if ($reviewer) {
            foreach (QuestionInstance::where('organization_id', $org)->where('cycle_id', $cycle)
                ->where('status', 'open')
                ->when(!$manager, fn ($q) => $q->where('reviewer_user_id', $user))
                ->limit(50)->get() as $instance) {
                $pending = Synthesis::where('organization_id',$org)->where('instance_id',$instance->id)
                    ->where('status','pending_review')->where('author_id','!=',$user)->get(['id','source_answer_ids']);
                if ($pending->isNotEmpty() && $pending->contains(fn ($s) =>
                    SynthesisDraftService::sourcesCurrent($s->source_answer_ids,$latestIds($instance)))) {
                    $add('review:'.$instance->id, 'Periksa sintesis narasi', $instance->prompt_snapshot,
                        'open_question', $instance->id, $instance->due_at?->toDateTimeString());
                }
                if (EvidenceRecord::where('organization_id', $org)->where('instance_id', $instance->id)
                    ->where('status', 'pending')->where('uploaded_by', '!=', $user)->exists()) {
                    $add('evidence:'.$instance->id, 'Periksa bukti pendukung', $instance->prompt_snapshot,
                        'open_question', $instance->id, $instance->due_at?->toDateTimeString());
                }
            }
        }

        if ($finance) {
            $budgets = $currentCycle->status === 'draft'
                ? BudgetLine::where('organization_id', $org)->where('cycle_id', $cycle)
                    ->where('status','draft')->independentOf($user)->whereNull('metadata->budget_import_key')->limit(25)->get()
                : collect();
            $unitNames = $budgets->isEmpty() ? collect() : Unit::where('organization_id', $org)
                ->whereIn('id', $budgets->pluck('unit_id')->filter()->unique())->pluck('name', 'id');
            foreach ($budgets as $line) {
                $add('budget:'.$line->id, 'Periksa anggaran', $line->name, 'review_budget', $line->id, null, [
                    'unit' => $line->unit_id ? ($unitNames[$line->unit_id] ?? 'Tidak tercatat') : 'Tanpa unit',
                    'category' => $line->category,
                ]);
            }
            if ($currentCycle->status === 'draft') {
                $groups = BudgetImportReview::eligible($currentCycle, $user)
                    ->selectRaw('unit_id, COUNT(*) as total')->groupBy('unit_id')->orderBy('unit_id')->limit(25)->get();
                $importUnits = Unit::where('organization_id', $org)->whereIn('id', $groups->pluck('unit_id'))->pluck('name','id');
                foreach ($groups as $group) {
                    if (!isset($importUnits[$group->unit_id])) continue;
                    $add('budget-import:'.$group->unit_id, 'Periksa anggaran impor',
                        $importUnits[$group->unit_id].' · '.$group->total.' rincian', 'review_budget_import', (int) $group->unit_id);
                }
                foreach (BudgetRevision::forCycle($currentCycle)->where('status', 'pending')
                    ->where('requested_by', '!=', $user)->oldest('id')->limit(25)->get() as $revision) {
                    $add('budget-revision:'.$revision->id, 'Tinjau revisi anggaran',
                        $revision->reason, 'review_budget_revision', $revision->id);
                }
            }
            foreach (SharedPool::where('organization_id', $org)->where('cycle_id', $cycle)
                ->where('status','draft')->where('created_by','!=',$user)->limit(25)->get() as $pool) {
                $add('pool:'.$pool->id, 'Periksa Sharing Budget', $pool->name, 'review_sharing_pool', $pool->id);
            }
            foreach (JournalBatch::awaitingSourceReview($currentCycle, $user)->oldest('id')->limit(12)->get() as $batch) {
                $add('journal-batch:'.$batch->id, 'Periksa sumber jurnal',
                    $batch->source.' · #'.$batch->id.' · '.$batch->row_count.' baris',
                    'review_journal_batch', (int)$batch->id);
            }
            $mappings = $currentCycle->status === 'draft'
                ? DB::table('rka_journal_account_mappings')->where('organization_id', $org)
                    ->where('cycle_id', $cycle)->where('active', false)->where('created_by','!=',$user)
                    ->orderByDesc('id')->limit(25)->get()
                : collect();
            foreach ($mappings as $mapping) {
                $add('mapping:'.$mapping->id, 'Periksa mapping jurnal',
                    $mapping->source.' / '.$mapping->account_code, 'review_mapping', (int)$mapping->id);
            }
            $last = DB::table('rka_reconciliation_runs')->where('organization_id', $org)
                ->where('cycle_id', $cycle)->orderByDesc('version')->first();
            if ($currentCycle->status === 'draft' && $last && $last->status === 'draft' && (int)$last->prepared_by !== $user &&
                (json_decode($last->report, true)['blocker_count'] ?? 1) === 0) {
                $add('recon:'.$last->id, 'Sahkan rekonsiliasi',
                    'Versi '.$last->version.' siap diperiksa.', 'review_reconciliation', (int)$last->id);
            }
        }

        $editor = (bool)array_intersect($roles,['owner','admin','editor']);
        $publisher = (bool)array_intersect($roles,['owner','publisher']);
        if ($includeBookTasks && ($editor || $reviewer || $publisher)) {
            // Only draft books; no loading published snapshots or unrelated tenant data.
            $books = Book::where('organization_id',$org)->where('cycle_id',$cycle)
                ->where('status','draft')->with('sections')->orderBy('id')->get();
            // Null = not resolved by caller; empty string = source currently blocked.
            // At most one strict capture per cycle/inbox, not one per section or book.
            if ($planningHash === null && $books->contains(fn ($book) => $book->kind === 'planning') &&
                ($reviewer || ($publisher && config('rka_platform.enable_official_publication',false)))) {
                try {
                    $planningHash = app(PlanningBookReport::class)->capture($currentCycle)['planning_source_hash'];
                } catch (ValidationException) {
                    $planningHash = '';
                }
            }
            $bookTasks = 0;
            foreach ($books as $book) {
                foreach ($book->sections as $section) {
                    if ($bookTasks >= 25) break 2;
                    $narrative = ($section->block_type ?? 'narrative') === 'narrative';
                    $blank = $narrative && trim((string)$section->content) === '';
                    $plan = $book->kind === 'planning';
                    $detail = $book->title.' · '.$section->title;
                    // Existing draft narrative can be edited, even while finance is not ready.
                    if ($editor && $narrative && ($section->status === 'draft' ||
                        ($section->required && $blank && ($plan || $section->status !== 'approved')))) {
                        $add('book-edit:'.$section->id,'Lengkapi narasi Buku RKA',$detail,'book_section',$section->id);
                        $bookTasks++;
                        continue;
                    }
                    if (!$reviewer || (int)$section->last_edited_by === $user ||
                        ($section->required && $blank)) continue;
                    if ($plan && !$planningHash) continue;
                    if (!$plan && !$narrative && $currentCycle->status !== 'closed') continue;
                    $stale = $plan && $section->status === 'approved' &&
                        ($section->source_references['planning_source_hash'] ?? '') !== $planningHash;
                    if ($section->status === 'review' || $stale) {
                        $add('book:'.$section->id,$stale ? 'Tinjau ulang bagian Buku RKA' : 'Periksa bagian Buku RKA',
                            $detail,'book_section',$section->id);
                        $bookTasks++;
                    }
                }
                if ($publisher && $bookTasks < 25 && BookPublishingService::planningReady($book,$book->sections,$planningHash ?? '',$user)) {
                    $add('book-publish:'.$book->id,'Terbitkan RKA perencanaan',$book->title,'book_publish',$book->id);
                    $bookTasks++;
                }
            }
        }
        foreach (ApprovalRequest::where('organization_id',$org)->where('subject_type','cycle')
            ->where('subject_id',$cycle)->where('status','pending')->where('requested_by','!=',$user)
            ->orderByDesc('id')->limit(15)->get() as $request) {
            $required = $request->steps_snapshot['steps'][$request->current_step]['roles'] ?? [];
            if (array_intersect($roles, $required) && !$request->decisions()->where('actor_id', $user)->exists()) {
                $add('approval:'.$request->id, $request->action === 'cycle.reopen' ? 'Keputusan pembukaan kembali' : 'Keputusan closing',
                    $request->currentStepLabel().
                    ' · '.$request->reason,
                    'approval', $request->id);
            }
        }
        usort($tasks, static fn ($a,$b) =>
            strcmp($a['due'] ?? '9999-12-31', $b['due'] ?? '9999-12-31')
                ?: strcmp($a['key'], $b['key']));
        return array_slice($tasks, 0, 50);
    }
}
