<?php

namespace App\Models;

use Database\Factories\ReportabilityIntelligenceAnalysisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Step 27A — one shadow reportability assessment per (review, prompt version).
 *
 * Nothing in the customer-facing Reportable Reviews flow reads or writes this
 * model yet: it exists so the vNext engine can be validated against the whole
 * corpus before any production wiring.
 */
class ReportabilityIntelligenceAnalysis extends Model
{
    /** @use HasFactory<ReportabilityIntelligenceAnalysisFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'prompt_version',
        'policy_pack_version',
        'policy_pack_hash',
        'context_fingerprint',
        'provider',
        'model',
        'verdict',
        'policy_category',
        'plain_reason',
        'evidence_from_review',
        'missing_evidence',
        'recommended_action',
        'customer_guidance',
        'sensitive',
        'contract_valid',
        'failure_reason',
        'input_tokens',
        'output_tokens',
        'latency_ms',
        'analyzed_at',
        'review_occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'evidence_from_review' => 'array',
            'missing_evidence' => 'array',
            'sensitive' => 'boolean',
            'contract_valid' => 'boolean',
            'analyzed_at' => 'datetime',
            'review_occurred_at' => 'datetime',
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

    public function review(): BelongsTo
    {
        return $this->belongsTo(Review::class);
    }
}
