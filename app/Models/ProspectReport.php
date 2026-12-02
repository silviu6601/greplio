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
        'place_id',
        'cid',
        'business_name',
        'address',
        'category',
        'status',
        'business_snapshot',
        'competitor_comparison',
        'search_visibility',
        'strengths',
        'opportunities',
        'summary',
        'limitations',
        'source_metadata',
        'public_token_hash',
        'observed_at',
        'expires_at',
        'revoked_at',
        'ai_brain_prompt_id',
        'prompt_version',
        'ai_knowledge_version_id',
        'knowledge_version',
        'ai_execution_id',
        'analysis_status',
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
            'competitor_comparison' => 'array',
            'search_visibility' => 'array',
            'strengths' => 'array',
            'opportunities' => 'array',
            'limitations' => 'array',
            'source_metadata' => 'array',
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

    public function outreachDrafts(): HasMany
    {
        return $this->hasMany(ProspectOutreachDraft::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(ProspectContact::class);
    }

    public function isPubliclyAvailable(): bool
    {
        return $this->status === 'completed'
            && $this->revoked_at === null
            && $this->expires_at->isFuture();
    }
}
