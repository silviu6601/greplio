<?php

namespace App\Models;

use Database\Factories\BusinessContentItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessContentItem extends Model
{
    /** @use HasFactory<BusinessContentItemFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'business_growth_plan_id',
        'growth_opportunity_id',
        'source_opportunity_version',
        'source_evidence_fingerprint',
        'content_type',
        'status',
        'proposal_version',
        'content_hash',
        'approved_content_hash',
        'title',
        'summary',
        'purpose',
        'customer_intent',
        'related_service',
        'keyword_cluster',
        'evidence',
        'draft',
        'body',
        'call_to_action',
        'cta_type',
        'cta_url',
        'media_request',
        'destination',
        'scheduled_for',
        'published_at',
        'approved_by',
        'approved_at',
        'provider_request_id',
        'external_resource_id',
        'provider_status',
        'failure_code',
        'failure_message',
        'dedupe_key',
        'retention_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'proposal_version' => 'integer',
            'keyword_cluster' => 'array',
            'evidence' => 'array',
            'draft' => 'array',
            'media_request' => 'array',
            'scheduled_for' => 'datetime',
            'published_at' => 'datetime',
            'approved_at' => 'datetime',
            'retention_expires_at' => 'datetime',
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

    public function plan(): BelongsTo
    {
        return $this->belongsTo(BusinessGrowthPlan::class, 'business_growth_plan_id');
    }

    public function growthOpportunity(): BelongsTo
    {
        return $this->belongsTo(GrowthOpportunity::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
