<?php

namespace App\Models;

use Database\Factories\CustomerIssueAnalysisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 26A — shadow store for Customer Issue Intelligence.
 *
 * One row per (review, prompt version). It never feeds the current Risk Alerts
 * UI: it exists so recurrence can be calculated from durable, normalized
 * facts instead of asking the model to remember anything.
 */
class CustomerIssueAnalysis extends Model
{
    /** @use HasFactory<CustomerIssueAnalysisFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'prompt_version',
        'playbook_version',
        'provider',
        'model',
        'needs_business_action',
        'priority',
        'primary_issue',
        'primary_issue_code',
        'issue_codes',
        'what_happened',
        'recommended_next_step',
        'reply_timing',
        'customer_recovery_goal',
        'things_to_check',
        'policy_review_needed',
        'policy_reason',
        'sensitive',
        'recurrence',
        'input_tokens',
        'output_tokens',
        'latency_ms',
        'contract_valid',
        'failure_reason',
        'analyzed_at',
        'review_occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'needs_business_action' => 'boolean',
            'policy_review_needed' => 'boolean',
            'sensitive' => 'boolean',
            'contract_valid' => 'boolean',
            'issue_codes' => 'array',
            'things_to_check' => 'array',
            'recurrence' => 'array',
            'analyzed_at' => 'datetime',
            'review_occurred_at' => 'datetime',
        ];
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }
}
