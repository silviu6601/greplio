<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 28A — shadow Google Profile Manager Intelligence for one location.
 *
 * Shadow evidence only: this row never changes the production Profile Health
 * page, the stored profile facts, or anything in Google.
 */
class GoogleProfileManagerAnalysis extends Model
{
    protected $fillable = [
        'tenant_id',
        'location_id',
        'prompt_version',
        'playbook_version',
        'playbook_hash',
        'context_fingerprint',
        'provider',
        'model',
        'profile_state',
        'top_action',
        'other_actions',
        'deferred_actions',
        'context_signals',
        'what_is_good',
        'warnings',
        'facts',
        'capability_audit',
        'raw_response',
        'contract_valid',
        'capability_corrected',
        'failure_reason',
        'input_tokens',
        'output_tokens',
        'latency_ms',
        'analyzed_at',
    ];

    protected function casts(): array
    {
        return [
            'top_action' => 'array',
            'other_actions' => 'array',
            'deferred_actions' => 'array',
            'context_signals' => 'array',
            'what_is_good' => 'array',
            'warnings' => 'array',
            'facts' => 'array',
            'capability_audit' => 'array',
            'raw_response' => 'array',
            'contract_valid' => 'boolean',
            'capability_corrected' => 'boolean',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'latency_ms' => 'integer',
            'analyzed_at' => 'datetime',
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

    /**
     * @return array<string, mixed>|null
     */
    public function topAction(): ?array
    {
        $action = $this->top_action;

        return is_array($action) ? $action : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function orderedActions(): array
    {
        $actions = array_values(array_filter([$this->top_action], fn ($action): bool => is_array($action)));

        foreach ((array) ($this->other_actions ?? []) as $action) {
            if (is_array($action)) {
                $actions[] = $action;
            }
        }

        return $actions;
    }
}
