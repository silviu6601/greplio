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
        'registry_key',
        'title',
        'purpose',
        'status',
        'priority',
        'risk_level',
        'approval_requirement',
        'allowed_operation',
        'required_facts',
        'evidence',
        'expected_result',
        'completion_criteria',
        'failure_handling',
        'dedupe_key',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'required_facts' => 'array',
            'evidence' => 'array',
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

    public function requests(): HasMany
    {
        return $this->hasMany(BusinessRequest::class);
    }
}
