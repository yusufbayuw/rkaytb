<?php

namespace App\Models\RkaPlatform;

use Illuminate\Database\Eloquent\Model;

class ApprovalRequest extends Model
{
    protected $table = 'rka_approval_requests';
    protected $guarded = [];
    protected $casts = [
        'steps_snapshot' => 'array',
    ];
    public function currentStepLabel(): string
    {
        $label = $this->steps_snapshot['steps'][$this->current_step]['label'] ?? null;
        return is_string($label) && trim($label) !== '' ? $label : 'Tahap '.($this->current_step + 1);
    }

    public function decisions() { return $this->hasMany(ApprovalDecision::class, 'request_id'); }
}
