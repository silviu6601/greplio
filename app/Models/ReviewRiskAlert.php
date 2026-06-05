<?php

namespace App\Models;

use Database\Factories\ReviewRiskAlertFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewRiskAlert extends Model
{
    /** @use HasFactory<ReviewRiskAlertFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'review_analysis_result_id',
        'category',
        'alert_key',
        'matched_keyword',
        'status',
        'severity',
        'risk_score',
        'risk_level',
        'sentiment',
        'topics',
        'complaint_categories',
        'recommended_action',
        'summary',
        'detected_at',
        'resolved_at',
        'metadata',
    ];

    protected $attributes = [
        'status' => 'open',
        'risk_score' => 0,
    ];

    protected function casts(): array
    {
        return [
            'topics' => 'array',
            'complaint_categories' => 'array',
            'detected_at' => 'datetime',
            'resolved_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewRiskAlert $reviewRiskAlert) {
            if ($reviewRiskAlert->review_id !== null) {
                $review = Review::query()->find($reviewRiskAlert->review_id);

                if ($review !== null) {
                    $reviewRiskAlert->tenant_id = $review->tenant_id;
                    $reviewRiskAlert->location_id = $review->location_id;
                }
            }
        });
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

    public function analysisResult(): BelongsTo
    {
        return $this->belongsTo(ReviewAnalysisResult::class, 'review_analysis_result_id');
    }
}
