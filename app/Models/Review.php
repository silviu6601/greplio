<?php

namespace App\Models;

use App\Constants\ReviewRiskAlertStatus;
use Database\Factories\ReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Review extends Model
{
    /** @use HasFactory<ReviewFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'external_location_identity_id',
        'provider_slug',
        'source',
        'source_location_id',
        'external_review_id',
        'review_url',
        'reviewer_name',
        'reviewer_profile_url',
        'reviewer_profile_image_url',
        'rating',
        'rating_max',
        'review_text',
        'original_review_text',
        'original_language',
        'displayed_review_text_language',
        'provider_review_language',
        'provider_text_was_translated',
        'reply_language',
        'reply_language_source',
        'language_metadata_conflict',
        'reviewed_at',
        'owner_reply_text',
        'owner_answer',
        'original_owner_answer',
        'owner_replied_at',
        'owner_answered_at',
        'is_answered',
        'has_owner_answer',
        'local_guide',
        'reviewer_reviews_count',
        'reviewer_photos_count',
        'images_count',
        'source_payload_hash',
        'source_synced_at',
        'first_seen_at',
        'last_seen_at',
        'source_removed_at',
        'sentiment',
        'is_risky',
        'risk_score',
        'synced_at',
        'raw_payload',
    ];

    protected $attributes = [
        'rating_max' => 5,
        'is_answered' => false,
        'has_owner_answer' => false,
        'images_count' => 0,
        'is_risky' => false,
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'owner_replied_at' => 'datetime',
            'owner_answered_at' => 'datetime',
            'is_answered' => 'boolean',
            'has_owner_answer' => 'boolean',
            'local_guide' => 'boolean',
            'reviewer_reviews_count' => 'integer',
            'reviewer_photos_count' => 'integer',
            'images_count' => 'integer',
            'source_synced_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'source_removed_at' => 'datetime',
            'is_risky' => 'boolean',
            'synced_at' => 'datetime',
            'raw_payload' => 'array',
            'provider_text_was_translated' => 'boolean',
            'language_metadata_conflict' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Review $review) {
            if ($review->location_id !== null) {
                $review->tenant_id = Location::query()
                    ->whereKey($review->location_id)
                    ->value('tenant_id');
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

    public function externalLocationIdentity(): BelongsTo
    {
        return $this->belongsTo(ExternalLocationIdentity::class);
    }

    public function riskAlerts(): HasMany
    {
        return $this->hasMany(ReviewRiskAlert::class);
    }

    public function replyDrafts(): HasMany
    {
        return $this->hasMany(ReviewReplyDraft::class);
    }

    public function analysisSources(): HasMany
    {
        return $this->hasMany(ReviewAnalysisSource::class);
    }

    public function analysisResults(): HasMany
    {
        return $this->hasMany(ReviewAnalysisResult::class);
    }

    public function reportabilityAnalyses(): HasMany
    {
        return $this->hasMany(ReviewReportabilityAnalysis::class);
    }

    public function latestAnalysisResult(): HasOne
    {
        return $this->hasOne(ReviewAnalysisResult::class)->latestOfMany('analyzed_at');
    }

    public function latestReportabilityAnalysis(): HasOne
    {
        return $this->hasOne(ReviewReportabilityAnalysis::class)->latestOfMany('updated_at');
    }

    public function latestOpenRiskAlert(): HasOne
    {
        return $this->hasOne(ReviewRiskAlert::class)
            ->ofMany(['id' => 'MAX'], fn ($query) => $query->where('status', ReviewRiskAlertStatus::OPEN));
    }

    /**
     * Step 26B — the customer-facing Customer Issue workflow row for this
     * review, when the canonical analysis found a real issue.
     *
     * @return HasOne<CustomerIssue, $this>
     */
    public function customerIssue(): HasOne
    {
        return $this->hasOne(CustomerIssue::class);
    }

    /**
     * @return HasMany<CustomerIssueAnalysis, $this>
     */
    public function customerIssueAnalyses(): HasMany
    {
        return $this->hasMany(CustomerIssueAnalysis::class);
    }
}
