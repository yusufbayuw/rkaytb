<?php

namespace App\Models\RkaPlatform;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SharedPoolRevision extends Model
{
    protected $table = 'rka_shared_pool_revisions';
    protected $guarded = [];
    protected $attributes = ['status' => 'pending'];
    protected $casts = ['baseline' => 'array', 'proposed' => 'array', 'decided_at' => 'datetime'];

    public function scopeForCycle(Builder $query, Cycle $cycle): Builder
    {
        return $query->where('organization_id', $cycle->organization_id)->where('cycle_id', $cycle->id);
    }

    public function baselinePool(): SharedPool
    {
        $pool = new SharedPool;
        $pool->setRawAttributes($this->baseline, true);
        $pool->exists = true;
        return $pool;
    }
}
