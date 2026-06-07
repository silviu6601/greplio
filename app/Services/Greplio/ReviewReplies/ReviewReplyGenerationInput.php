<?php

namespace App\Services\Greplio\ReviewReplies;

readonly class ReviewReplyGenerationInput
{
    /**
     * @param  array<int, string>  $topics
     * @param  array<int, string>  $complaintCategories
     * @param  array<int, string>  $praiseCategories
     * @param  array<int, mixed>  $reviewHighlights
     * @param  array<int, string>  $businessCategories
     * @param  array<int, string>  $groundedReviewTerms
     * @param  array<int, string>  $safeBusinessTerms
     * @param  array<int, string>  $seoTerms
     */
    public function __construct(
        public int $tenantId,
        public int $locationId,
        public int $reviewId,
        public ?string $locationName,
        public ?int $rating,
        public ?string $reviewText,
        public ?string $originalReviewText,
        public ?string $originalLanguage,
        public ?string $sentiment,
        public ?string $riskLevel,
        public ?int $riskScore,
        public ?string $businessName,
        public ?string $city,
        public ?string $state,
        public ?string $country,
        public array $businessCategories,
        public array $groundedReviewTerms,
        public array $safeBusinessTerms,
        public array $seoTerms,
        public bool $replyNeeded,
        public array $topics,
        public array $complaintCategories,
        public array $praiseCategories,
        public array $reviewHighlights,
        public bool $hasOwnerAnswer,
        public ?string $recommendedAction,
        public ?string $brandVoiceTone,
        public ?string $brandVoiceStyle,
        public ?string $language,
        public bool $requiresApproval,
        public string $replyStrategy,
    ) {}

    /**
     * Safe provider input. This intentionally excludes raw provider payloads,
     * reviewer profile URLs, profile image URLs, full image URLs, and secrets.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'location_id' => $this->locationId,
            'review_id' => $this->reviewId,
            'location_name' => $this->locationName,
            'rating' => $this->rating,
            'review_text' => $this->reviewText,
            'original_review_text' => $this->originalReviewText,
            'original_language' => $this->originalLanguage,
            'sentiment' => $this->sentiment,
            'risk_level' => $this->riskLevel,
            'risk_score' => $this->riskScore,
            'seo_context' => [
                'business_name' => $this->businessName,
                'city' => $this->city,
                'state' => $this->state,
                'country' => $this->country,
                'business_categories' => $this->businessCategories,
                'grounded_review_terms' => $this->groundedReviewTerms,
                'safe_business_terms' => $this->safeBusinessTerms,
                'seo_terms' => $this->seoTerms,
            ],
            'reply_needed' => $this->replyNeeded,
            'topics' => $this->topics,
            'complaint_categories' => $this->complaintCategories,
            'praise_categories' => $this->praiseCategories,
            'review_highlights' => $this->reviewHighlights,
            'has_owner_answer' => $this->hasOwnerAnswer,
            'recommended_action' => $this->recommendedAction,
            'brand_voice_tone' => $this->brandVoiceTone,
            'brand_voice_style' => $this->brandVoiceStyle,
            'language' => $this->language,
            'requires_approval' => $this->requiresApproval,
            'reply_strategy' => $this->replyStrategy,
        ];
    }
}
