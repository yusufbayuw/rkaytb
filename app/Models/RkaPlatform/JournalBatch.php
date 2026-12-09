<?php

namespace App\Models\RkaPlatform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class JournalBatch extends Model
{
    protected $table = 'rka_journal_batches';
    protected $guarded = [];
    protected $casts = [
        'metadata' => 'array',
    ];

    /** Source review is organization-wide; only route work relevant to the selected open cycle. */
    public function scopeAwaitingSourceReview(Builder $query, Cycle $cycle, int $reviewer): Builder
    {
        $query->where('rka_journal_batches.organization_id', $cycle->organization_id)
            ->where('rka_journal_batches.status', 'staged')
            ->where('rka_journal_batches.imported_by', '!=', $reviewer);
        if ($cycle->status !== 'draft') return $query->whereRaw('1 = 0');

        return $query->whereExists(function ($lines) use ($cycle) {
            $lines->selectRaw('1')->from('rka_journal_lines as source_line')
                ->whereColumn('source_line.batch_id', 'rka_journal_batches.id')
                ->whereColumn('source_line.organization_id', 'rka_journal_batches.organization_id')
                ->where('source_line.posted_on', '>=', $cycle->starts_on->toDateString())
                ->where('source_line.posted_on', '<', $cycle->ends_on->copy()->addDay()->toDateString());
        })->whereNotExists(function ($lines) {
            // Verification covers the entire batch, so a closed date anywhere in it blocks review.
            $lines->selectRaw('1')->from('rka_journal_lines as source_line')
                ->join('rka_cycles as closed_cycle', function ($join) {
                    $join->on('closed_cycle.organization_id', '=', 'source_line.organization_id')
                        ->whereRaw('DATE(source_line.posted_on) BETWEEN DATE(closed_cycle.starts_on) AND DATE(closed_cycle.ends_on)');
                })
                ->where('closed_cycle.status', 'closed')
                ->whereColumn('source_line.batch_id', 'rka_journal_batches.id')
                ->whereColumn('source_line.organization_id', 'rka_journal_batches.organization_id');
        });
    }

}
