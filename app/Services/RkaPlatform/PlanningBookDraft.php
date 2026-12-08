<?php

namespace App\Services\RkaPlatform;

use App\Models\RkaPlatform\{Book, Cycle};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** An ephemeral, read-only export, never a saved publication snapshot. */
class PlanningBookDraft
{
    public function __construct(private TenantAccess $access, private PlanningBookReport $report) {}

    public function capture(Book $book, int $actor): array
    {
        $this->access->requireRole($book->organization_id, $actor, ['owner','admin','editor','publisher']);
        return DB::transaction(function () use ($book, $actor) {
            $book = Book::whereKey($book->id)->where('organization_id', $book->organization_id)->lockForUpdate()->firstOrFail();
            $this->access->requireRole($book->organization_id, $actor, ['owner','admin','editor','publisher']);
            if ($book->kind !== 'planning' || $book->status !== 'draft') {
                throw ValidationException::withMessages(['book'=>'Unduhan draf hanya tersedia untuk Buku RKA perencanaan yang belum terbit.']);
            }
            $cycle = Cycle::where('organization_id',$book->organization_id)->whereKey($book->cycle_id)->lockForUpdate()->firstOrFail();
            $plan = $this->report->capture($cycle, true, true);
            $sections = $book->sections()->lockForUpdate()->get();
            $snapshot = $plan + [
                'is_draft'=>true, 'planning_version'=>'Draf', 'template_id'=>$book->template_id,
                'title'=>$book->title, 'draft_notice'=>$plan['financial_report']['draft_notice'],
                'sections'=>$sections->map(fn ($s) => [
                    'code'=>$s->code,'title'=>$s->title,'block_type'=>$s->block_type ?? 'narrative',
                    'content'=>$s->content,'required'=>$s->required,'review_status'=>$s->status,
                ])->all(),
            ];
            $snapshot['sha256'] = hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR));
            return $snapshot;
        }, 3);
    }
}
