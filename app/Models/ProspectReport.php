<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProspectReport extends Model
{
    protected $fillable = [
        'uuid',
        'prospect_search_id',
        'listing_key',
        'anonymous_session_hash',
        'place_id',
        'cid',
        'business_name',
        'address',
        'category',
        'identity_verification',
        'audit_mode',
        'connection_id',
        'status',
        'business_snapshot',
        'profile_snapshot',
        'source_comparison',
        'business_data',
        'registry_version',
        'coverage_summary',
        'service_inventory',
        'profile_field_matrix',
        'section_analysis',
        'evidence_graph',
        'website_evidence',
        'competitor_comparison',
        'competitor_intelligence',
        'search_visibility',
        'local_visibility',
        'google_search_keywords',
        'search_demand',
        'search_intelligence',
        'prepared_work',
        'management_plan',
        'strengths',
        'opportunities',
        'growth_opportunities',
        'summary',
        'limitations',
        'source_metadata',
        'public_token_hash',
        'public_token_encrypted',
        'observed_at',
        'expires_at',
        'revoked_at',
        'ai_brain_prompt_id',
        'prompt_version',
        'ai_knowledge_version_id',
        'knowledge_version',
        'ai_execution_id',
        'analysis_status',
        'business_understanding',
        'progress',
        'readiness_score',
        'readiness_score_methodology',
        'input_tokens',
        'output_tokens',
        'reserved_cost_usd',
        'estimated_ai_cost_usd',
        'actual_provider_cost_usd',
        'cost_basis',
        'error_code',
        'error_message',
        'retention_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'business_snapshot' => 'array',
            'profile_snapshot' => 'array',
            'source_comparison' => 'array',
            'business_data' => 'array',
            'coverage_summary' => 'array',
            'service_inventory' => 'array',
            'profile_field_matrix' => 'array',
            'section_analysis' => 'array',
            'evidence_graph' => 'array',
            'website_evidence' => 'array',
            'competitor_comparison' => 'array',
            'competitor_intelligence' => 'array',
            'search_visibility' => 'array',
            'local_visibility' => 'array',
            'google_search_keywords' => 'array',
            'search_demand' => 'array',
            'search_intelligence' => 'array',
            'prepared_work' => 'array',
            'management_plan' => 'array',
            'strengths' => 'array',
            'opportunities' => 'array',
            'growth_opportunities' => 'array',
            'limitations' => 'array',
            'source_metadata' => 'array',
            'public_token_encrypted' => 'encrypted',
            'analysis_status' => 'string',
            'business_understanding' => 'array',
            'progress' => 'array',
            'readiness_score' => 'integer',
            'readiness_score_methodology' => 'integer',
            'observed_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'prompt_version' => 'integer',
            'knowledge_version' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'reserved_cost_usd' => 'decimal:6',
            'estimated_ai_cost_usd' => 'decimal:6',
            'actual_provider_cost_usd' => 'decimal:6',
            'retention_expires_at' => 'datetime',
        ];
    }

    public function search(): BelongsTo
    {
        return $this->belongsTo(ProspectSearch::class, 'prospect_search_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(FreeAuditConnection::class, 'connection_id');
    }

    public function outreachDrafts(): HasMany
    {
        return $this->hasMany(ProspectOutreachDraft::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(ProspectContact::class);
    }

    public function providerCalls(): HasMany
    {
        return $this->hasMany(ProspectProviderCall::class);
    }

    public function isPubliclyAvailable(): bool
    {
        return in_array($this->status, ['completed', 'completed_partial'], true)
            && $this->revoked_at === null
            && $this->expires_at->isFuture();
    }

    /** The account that saved a report keeps it until the collected data is due to be deleted. */
    public function isAvailableToOwner(): bool
    {
        return in_array($this->status, ['completed', 'completed_partial'], true)
            && $this->revoked_at === null
            && ($this->retention_expires_at ?? $this->expires_at)->isFuture();
    }
}
