<?php

namespace App\Models\RkaPlatform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class BudgetLine extends Model
{
    protected $table = 'rka_budget_lines';
    protected $guarded = [];
    // Match database defaults before a newly created record is reloaded.
    protected $attributes = ['status' => 'draft'];
    protected $casts = [
        'amount' => 'decimal:2',
        'period_amounts' => 'array',
        'metadata' => 'array',
    ];

    public function isMaker(int $actor): bool
    {
        return (int) $this->created_by === $actor
            || in_array($actor, array_map('intval', $this->metadata['draft_makers'] ?? []), true);
    }

    public function scopeIndependentOf(Builder $query, int $actor): Builder
    {
        return $query->where('created_by', '!=', $actor)
            ->where(fn ($q) => $q->whereNull('metadata->draft_makers')->orWhereJsonDoesntContain('metadata->draft_makers', $actor));
    }

}
