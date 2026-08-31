<?php

namespace App\Models;

use Database\Factories\NextBestActionExplanationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Persisted Next Best Action executive explanation (Step 5B).
 *
 * Append-only history of bounded AI explanations derived from the
 * deterministic GreplioNextBestActionService winner. The dashboard renders
 * only the latest ACCEPTED explanation whose decision_fingerprint still
 * matches the current winner; everything else falls back to deterministic
 * Step 5A copy. No secrets or raw provider responses are stored.
 */
class NextBestActionExplanation extends Model
{
    /** @use HasFactory<NextBestActionExplanationFactory> */
    use HasFactory;

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'winner_stable_key',
        'decision_fingerprint',
        'prompt_version',
        'status',
        'priority_summary',
        'why_now',
        'greplio_already_did',
        'after_you_act',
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
}
