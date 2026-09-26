<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 42 — customer-safe factual activity. Every row maps to real persisted
 * evidence produced by a canonical manager; no unsupported impact claims.
 */
class ManagerActivityEntry extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'canonical_manager',
        'activity_type',
        'occurred_at',
        'source_reference',
        'display_summary',
        'human_attention_required',
        'safe_internal_work',
        'manager_run_id',
        'dedupe_key',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'human_attention_required' => 'boolean',
            'safe_internal_work' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ManagerRun::class, 'manager_run_id');
    }
}
