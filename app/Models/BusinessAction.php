<?php

namespace App\Models;

use Database\Factories\BusinessActionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessAction extends Model
{
    /** @use HasFactory<BusinessActionFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'business_growth_plan_id',
        'growth_opportunity_id',
        'source_opportunity_version',
        'source_evidence_fingerprint',
        'registry_key',
        'field_key',
        'proposal_version',
        'title',
        'purpose',
        'current_value',
        'proposed_value',
        'status',
        'execution_status',
        'current_value_hash',
        'priority',
        'risk_level',
        'approval_requirement',
        'allowed_operation',
        'execution_contract',
        'authorization_request_id',
        'approved_by',
        'authorized_at',
        'authorization_fingerprint',
        'executed_at',
        'verified_at',
        'failure_code',
        'failure_message',
        'required_facts',
        'evidence',
        'expected_result',
        'completion_criteria',
        'failure_handling',
        'dedupe_key',
        'retention_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'proposal_version' => 'integer',
            'required_facts' => 'array',
            'evidence' => 'array',
            'current_value' => 'array',
            'proposed_value' => 'array',
            'execution_contract' => 'array',
            'authorized_at' => 'datetime',
            'executed_at' => 'datetime',
            'verified_at' => 'datetime',
            'retention_expires_at' => 'datetime',
            'completion_criteria' => 'array',
            'failure_handling' => 'array',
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

    public function requests(): HasMany
    {
        return $this->hasMany(BusinessRequest::class);
    }

    public function authorizationRequest(): BelongsTo
    {
        return $this->belongsTo(BusinessRequest::class, 'authorization_request_id');
    }
}
