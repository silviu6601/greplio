<?php

namespace App\Models;

use App\Constants\ManagerRunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Step 42 — one operational manager run per tenant execution. This is
 * operational evidence, never a customer-facing AI summary.
 */
class ManagerRun extends Model
{
    protected $fillable = [
        'tenant_id',
        'trigger',
        'status',
        'started_at',
        'completed_at',
        'locations_considered',
        'components_due',
        'components_executed',
        'components_skipped',
        'safe_work_prepared',
        'needs_you_count',
        'ready_for_you_count',
        'handled_count',
        'warnings_count',
        'ai_calls',
        'provider_calls',
        'duration_ms',
        'version',
        'metadata',
    ];

    protected $attributes = [
        'trigger' => 'scheduled',
        'status' => ManagerRunStatus::RUNNING,
        'version' => 'step42:v1',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'locations_considered' => 'integer',
            'components_due' => 'integer',
            'components_executed' => 'integer',
            'components_skipped' => 'integer',
            'safe_work_prepared' => 'integer',
            'needs_you_count' => 'integer',
            'ready_for_you_count' => 'integer',
            'handled_count' => 'integer',
            'warnings_count' => 'integer',
            'ai_calls' => 'integer',
            'provider_calls' => 'integer',
            'duration_ms' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return HasMany<ManagerRunComponent, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(ManagerRunComponent::class);
    }
}
