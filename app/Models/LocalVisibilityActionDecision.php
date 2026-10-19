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
        /* Step 31D — canonical production customer contract. */
        'customer_status',
        'customer_title',
        'customer_reason',
        'secondary_greplio_status',
        'candidate_action_type',
        'authorized_action_type',
        'action_relevance_status',
        'action_relevance_reason',
        'action_evidence_refs',
        'playbook_basis',
        'target_type',
        'target_id',
        'cta_url',
        'verification_plan',
        'baseline_snapshot',
        'lifecycle_state',
        'superseded_at',
        'action_completed_at',
        'verification_started_at',
        'verification_result',
        'verified_at',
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
            'action_evidence_refs' => 'array',
            'verification_plan' => 'array',
            'baseline_snapshot' => 'array',
            'verification_result' => 'array',
            'superseded_at' => 'datetime',
            'action_completed_at' => 'datetime',
            'verification_started_at' => 'datetime',
            'verified_at' => 'datetime',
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
