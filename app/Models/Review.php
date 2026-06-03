<?php

namespace App\Models;

use Database\Factories\ReviewFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Review extends Model
{
    /** @use HasFactory<ReviewFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'location_id',
        'external_location_identity_id',
        'provider_slug',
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
        'reviewed_at',
        'owner_reply_text',
        'owner_replied_at',
        'is_answered',
        'sentiment',
        'is_risky',
        'risk_score',
        'synced_at',
        'raw_payload',
    ];

    protected $attributes = [
        'rating_max' => 5,
        'is_answered' => false,
        'is_risky' => false,
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'owner_replied_at' => 'datetime',
            'is_answered' => 'boolean',
            'is_risky' => 'boolean',
            'synced_at' => 'datetime',
            'raw_payload' => 'array',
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
}
