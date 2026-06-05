<?php

namespace App\Models;

use App\Constants\ReviewReplyDraftStatus;
use Database\Factories\ReviewReplyDraftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReviewReplyDraft extends Model
{
    /** @use HasFactory<ReviewReplyDraftFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'review_id',
        'review_analysis_result_id',
        'review_risk_alert_id',
        'status',
        'draft_text',
        'generator_slug',
        'source',
        'tone',
        'language',
        'risk_level',
        'sentiment',
        'reply_strategy',
        'requires_approval',
        'metadata',
        'approved_by_user_id',
        'approved_at',
        'rejected_by_user_id',
        'rejected_at',
        'rejection_reason',
    ];

    protected $attributes = [
        'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        'generator_slug' => 'rule_based_v1',
        'source' => 'rule_based_v1',
        'requires_approval' => true,
    ];

    protected function casts(): array
    {
        return [
            'requires_approval' => 'boolean',
            'metadata' => 'array',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ReviewReplyDraft $reviewReplyDraft) {
            if ($reviewReplyDraft->review_id !== null) {
                $review = Review::query()->find($reviewReplyDraft->review_id);

                if ($review !== null) {
                    $reviewReplyDraft->tenant_id = $review->tenant_id;
                    $reviewReplyDraft->location_id = $review->location_id;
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

    public function riskAlert(): BelongsTo
    {
        return $this->belongsTo(ReviewRiskAlert::class, 'review_risk_alert_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function rejectedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_user_id');
    }
}
