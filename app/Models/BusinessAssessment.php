<?php

namespace App\Models;

use Database\Factories\BusinessAssessmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BusinessAssessment extends Model
{
    /** @use HasFactory<BusinessAssessmentFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'trigger',
        'dedupe_key',
        'status',
        'provider',
        'model',
        'ai_brain_prompt_id',
        'prompt_version',
        'ai_knowledge_version_id',
        'knowledge_version',
        'ai_cost_reservation_id',
        'source_snapshot',
        'findings',
        'opportunities',
        'summary',
        'estimated_cost_usd',
        'actual_cost_usd',
        'cost_basis',
        'input_tokens',
        'output_tokens',
        'error_category',
        'error_message',
        'started_at',
        'finished_at',
        'retention_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'source_snapshot' => 'array',
            'findings' => 'array',
            'opportunities' => 'array',
            'prompt_version' => 'integer',
            'knowledge_version' => 'integer',
            'estimated_cost_usd' => 'decimal:6',
            'actual_cost_usd' => 'decimal:6',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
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

    public function plan(): HasOne
    {
        return $this->hasOne(BusinessGrowthPlan::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(BusinessAction::class, 'business_growth_plan_id');
    }
}
