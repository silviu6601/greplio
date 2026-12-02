<?php

namespace App\Models;

use Database\Factories\BusinessGrowthPlanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessGrowthPlan extends Model
{
    /** @use HasFactory<BusinessGrowthPlanFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'business_assessment_id',
        'version',
        'status',
        'summary',
        'business_understanding',
        'working_signals',
        'attention_items',
        'opportunities',
        'next_action',
        'evidence',
        'needs_customer_input',
        'activated_at',
        'superseded_at',
        'retention_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'business_understanding' => 'array',
            'working_signals' => 'array',
            'attention_items' => 'array',
            'opportunities' => 'array',
            'next_action' => 'array',
            'evidence' => 'array',
            'needs_customer_input' => 'boolean',
            'activated_at' => 'datetime',
            'superseded_at' => 'datetime',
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

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(BusinessAssessment::class, 'business_assessment_id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(BusinessAction::class);
    }
}
