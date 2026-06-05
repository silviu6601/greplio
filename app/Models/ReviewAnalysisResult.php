<?php

namespace App\Models;

use Database\Factories\ReviewAnalysisResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReviewAnalysisResult extends Model
{
    /** @use HasFactory<ReviewAnalysisResultFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'review_analysis_source_id',
        'analysis_version',
        'sentiment',
        'risk_score',
        'risk_level',
        'reply_needed',
        'detected_language',
        'topics',
        'complaint_categories',
        'praise_categories',
        'review_highlights',
        'owner_reply_quality',
        'recommended_action',
        'summary',
        'analyzed_at',
    ];

    protected $attributes = [
        'analysis_version' => 'v1',
    ];

    protected function casts(): array
    {
        return [
            'risk_score' => 'integer',
            'reply_needed' => 'boolean',
            'topics' => 'array',
            'complaint_categories' => 'array',
            'praise_categories' => 'array',
            'review_highlights' => 'array',
            'analyzed_at' => 'datetime',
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

    public function analysisSource(): BelongsTo
    {
        return $this->belongsTo(ReviewAnalysisSource::class, 'review_analysis_source_id');
    }

    public function riskAlerts(): HasMany
    {
        return $this->hasMany(ReviewRiskAlert::class);
    }
}
