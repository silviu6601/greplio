<?php

namespace App\Models;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use Database\Factories\ReviewReplyDraftFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
        'requires_human_escalation',
        'escalation_reason',
        'escalation_detected_at',
        'escalation_source',
        'metadata',
        'approved_by_user_id',
        'approved_at',
        'rejected_by_user_id',
        'rejected_at',
        'rejection_reason',
        'publish_status',
        'approved_for_publish_at',
        'approved_for_publish_by',
        'publish_blocked_reason',
        'published_at',
        'published_by',
        'external_publish_reference',
        'publish_metadata',
    ];

    protected $attributes = [
        'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        'generator_slug' => 'rule_based_v1',
        'source' => 'rule_based_v1',
        'requires_approval' => true,
        'requires_human_escalation' => false,
        'publish_status' => ReviewReplyPublishStatus::NOT_READY,
    ];

    protected function casts(): array
    {
        return [
            'requires_approval' => 'boolean',
            'requires_human_escalation' => 'boolean',
            'escalation_detected_at' => 'datetime',
            'metadata' => 'array',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'approved_for_publish_at' => 'datetime',
            'published_at' => 'datetime',
            'publish_metadata' => 'array',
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

    public function approvedForPublishByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_for_publish_by');
    }

    public function publishedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ReviewReplyDraftEvent::class);
    }

    /**
     * @return Attribute<string, never>
     */
    protected function generationSource(): Attribute
    {
        return Attribute::get(fn (): string => $this->resolvedGenerationSource());
    }

    /**
     * @return Attribute<string, never>
     */
    protected function generationSourceLabel(): Attribute
    {
        return Attribute::get(fn (): string => match ($this->resolvedGenerationSource()) {
            'ai' => 'A',
            'fallback' => 'F',
            'manual' => 'M',
            default => 'U',
        });
    }

    public function resolvedGenerationSource(): string
    {
        $source = (string) data_get($this->metadata, 'generation_source', '');

        if (in_array($source, ['ai', 'fallback', 'manual', 'unknown'], true)) {
            return $source;
        }

        if ($this->relationLoaded('events') && $this->events->contains(fn (ReviewReplyDraftEvent $event): bool => $event->event_type === ReviewReplyDraftEventType::DRAFT_EDITED)) {
            return 'manual';
        }

        if ($this->exists && $this->events()->where('event_type', ReviewReplyDraftEventType::DRAFT_EDITED)->exists()) {
            return 'manual';
        }

        return 'unknown';
    }

    public function replyStatusLabel(): string
    {
        if ($this->isGooglePublished()) {
            return 'Published';
        }

        return match ($this->resolvedGenerationSource()) {
            'ai' => 'A',
            'fallback' => 'F',
            'manual' => 'M',
            default => 'U',
        };
    }

    public function isGooglePublished(): bool
    {
        return $this->review !== null
            && ($this->review->has_owner_answer
                || $this->review->is_answered
                || filled($this->review->owner_answer ?? $this->review->owner_reply_text));
    }

    /**
     * Get the customer-facing suggested reply text.
     * For published rows, returns the actual Google owner reply.
     * For actionable rows, returns the local draft.
     */
    public function customerFacingSuggestedReply(): ?string
    {
        if ($this->isGooglePublished()) {
            return $this->review?->owner_answer
                ?: $this->review?->owner_reply_text
                ?: $this->review?->original_owner_answer;
        }

        return $this->draft_text;
    }

    /**
     * The customer-facing status label.
     * Published rows show "Published" instead of A/F/M/U.
     */
    public function customerFacingStatusLabel(): string
    {
        if ($this->isGooglePublished()) {
            return 'Published';
        }

        return match ($this->resolvedGenerationSource()) {
            'ai' => 'A',
            'fallback' => 'F',
            'manual' => 'M',
            default => 'U',
        };
    }

    /**
     * Whether the reply source label should be shown in customer UI.
     * Hidden for published rows (diagnostic only).
     */
    public function replySourceHiddenForCustomer(): bool
    {
        return $this->isGooglePublished();
    }

    /**
     * Whether this draft should be excluded from "ready" count.
     * Published rows are excluded.
     */
    public function excludedFromReadyCount(): bool
    {
        return $this->isGooglePublished();
    }
}
