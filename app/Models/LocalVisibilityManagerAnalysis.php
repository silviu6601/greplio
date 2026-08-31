<?php

namespace App\Models;

use Database\Factories\LocalVisibilityManagerAnalysisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Persisted Local Visibility Manager AI analysis (Step 4B.2).
 *
 * Append-only history of bounded AI explanations derived from the
 * deterministic LocalVisibilityManagerDecisionService. The page reads only
 * the latest ACCEPTED analysis whose decision_fingerprint still matches the
 * current deterministic decision; everything else falls back to the
 * deterministic Step 4B.1 language. Never stores secrets or raw provider
 * responses.
 */
class LocalVisibilityManagerAnalysis extends Model
{
    /** @use HasFactory<LocalVisibilityManagerAnalysisFactory> */
    use HasFactory;

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'location_id',
        'decision_fingerprint',
        'prompt_version',
        'status',
        'summary',
        'why_it_matters',
        'recommendation',
        'greplio_next_step',
        'caveat',
        'provider',
        'model',
        'input_tokens',
        'output_tokens',
        'reasoning_tokens',
        'latency_ms',
        'request_id',
        'generated_at',
        'failure_code',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reasoning_tokens' => 'integer',
            'latency_ms' => 'integer',
            'generated_at' => 'datetime',
            'metadata' => 'array',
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
}
