<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GrowthOpportunity extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'location_id',
        'scope_key',
        'prospect_report_id',
        'business_key',
        'opportunity_key',
        'snapshot_id',
        'rules_version',
        'generated_at',
        'evidence_fingerprint',
        'type',
        'opportunity_category',
        'offering',
        'keyword_cluster',
        'title',
        'summary',
        'why_it_matters',
        'evidence',
        'score',
        'score_breakdown',
        'evidence_coverage',
        'confidence',
        'priority',
        'recommended_improvement',
        'owner_involvement',
        'future_action',
        'success_measurement',
        'lifecycle_state',
        'detected_at',
        'evidence_freshness_at',
        'superseded_at',
    ];

    protected function casts(): array
    {
        return [
            'keyword_cluster' => 'array',
            'evidence' => 'array',
            'score' => 'float',
            'score_breakdown' => 'array',
            'evidence_coverage' => 'float',
            'confidence' => 'integer',
            'future_action' => 'array',
            'success_measurement' => 'array',
            'detected_at' => 'datetime',
            'generated_at' => 'datetime',
            'evidence_freshness_at' => 'datetime',
            'superseded_at' => 'datetime',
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

    public function prospectReport(): BelongsTo
    {
        return $this->belongsTo(ProspectReport::class);
    }

    public function businessActions(): HasMany
    {
        return $this->hasMany(BusinessAction::class);
    }

    public function isActive(): bool
    {
        return $this->superseded_at === null;
    }
}
