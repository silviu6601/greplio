<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 31C — the persisted (shadow) Local Visibility Action Manager decision.
 *
 * Stores only normalized decision fields and usage metadata: never a raw
 * provider payload and never a secret. The context fingerprint makes stale
 * decisions detectable, so a geography/search/measurement change forces a new
 * decision instead of reusing an outdated one.
 */
class LocalVisibilityActionDecision extends Model
{
    public const STATUS_OK = 'ok';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'prompt_version',
        'playbook_version',
        'context_fingerprint',
        'status',
        'decision',
        'capability',
        'payload',
        'provider',
        'model',
        'input_tokens',
        'output_tokens',
        'reasoning_tokens',
        'latency_ms',
        'request_id',
        'failure_reason',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'latency_ms' => 'integer',
            'generated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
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
}
