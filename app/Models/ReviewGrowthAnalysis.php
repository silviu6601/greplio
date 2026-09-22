<?php

namespace App\Models;

use App\Services\Greplio\ReviewGrowth\ReviewGrowthManagerService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 32C — shadow-only Review Growth Manager analysis for one location.
 * Never read by production campaign, sending, approval or scheduling code.
 */
class ReviewGrowthAnalysis extends Model
{
    public const STATUS_OK = 'ok';

    public const STATUS_REUSED = 'reused';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'prompt_version',
        'playbook_version',
        'context_fingerprint',
        'status',
        'data_state',
        'decision',
        'opportunity_decision',
        'execution_state',
        'gate_outcome',
        'reason_summary',
        'customer_message',
        'recommended_channel',
        'suggested_campaign_goal',
        'confidence_basis',
        'evidence_refs',
        'verification_plan',
        'evidence',
        'prepared_work',
        'message_intelligence',
        'safety',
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
            'evidence_refs' => 'array',
            'verification_plan' => 'array',
            'evidence' => 'array',
            'prepared_work' => 'array',
            'message_intelligence' => 'array',
            'safety' => 'array',
            'payload' => 'array',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'latency_ms' => 'float',
            'generated_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function isCurrentFor(string $fingerprint): bool
    {
        return $this->context_fingerprint === $fingerprint
            && $this->prompt_version === ReviewGrowthManagerService::PROMPT_VERSION;
    }
}
