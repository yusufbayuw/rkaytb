<?php

namespace App\Models\RkaPlatform;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BudgetRevision extends Model
{
    protected $table = 'rka_budget_revisions';
    protected $guarded = [];
    protected $attributes = ['status' => 'pending'];
    protected $casts = ['rows' => 'array', 'decided_at' => 'datetime'];

    public function scopeForCycle(Builder $query, Cycle $cycle): Builder
    {
        return $query->where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id);
    }
}
