<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 42 — what was checked, why it was due or skipped, what changed and
 * whether the customer must act. Raw provider/internal errors never leave the
 * `error_code` column.
 */
class ManagerRunComponent extends Model
{
    protected $fillable = [
        'manager_run_id',
        'tenant_id',
        'location_id',
        'component_key',
        'status',
        'due_reason',
        'skip_reason',
        'started_at',
        'completed_at',
        'ai_calls',
        'provider_calls',
        'work_items_created',
        'human_attention_state',
        'error_code',
        'dedupe_key',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'ai_calls' => 'integer',
            'provider_calls' => 'integer',
            'work_items_created' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ManagerRun::class, 'manager_run_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
