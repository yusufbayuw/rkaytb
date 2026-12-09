<?php

namespace App\Models\RkaPlatform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class JournalLine extends Model
{
    protected $table = 'rka_journal_lines';
    protected $guarded = [];
    protected $casts = [
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
        'posted_on' => 'date',
        'metadata' => 'array',
    ];

    public function scopeWithinCycle(Builder $query, Cycle $cycle): Builder
    {
        // Half-open date range includes every entry on the last day in both DATE and DATETIME storage.
        return $query->where('organization_id', $cycle->organization_id)
            ->where('posted_on', '>=', $cycle->starts_on->toDateString())
            ->where('posted_on', '<', $cycle->ends_on->copy()->addDay()->toDateString());
    }

}
