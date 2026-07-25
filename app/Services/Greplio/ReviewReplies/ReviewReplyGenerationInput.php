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
     * @param  array<int, string>  $supportedDetails
     * @param  array<int, string>  $supportedPositiveDetails
     * @param  array<int, string>  $supportedNegativeDetails
     * @param  array<int, string>  $preserveTerms
     * @param  array<int, array{label: string, value: int|string}>  $reviewAspects
     * @param  array<int, string>  $forbiddenPhrases
     * @param  array<int, string>  $approvedPhrases
     * @param  array<string, mixed>  $reviewAnalysis
     * @param  array<string, mixed>  $trustedContext
     * @param  array<string, mixed>  $localKeywordPlan
     * @param  array<string, mixed>  $styleHints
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
        public array $supportedDetails,
        public array $supportedPositiveDetails,
        public array $supportedNegativeDetails,
        public array $preserveTerms,
        public array $reviewAspects,
        public bool $replyNeeded,
        public array $topics,
        public array $complaintCategories,
        public array $praiseCategories,
        public array $reviewHighlights,
        /** @var array{positive: array<int, string>, improvement: array<int, string>, neutral: array<int, string>} */
        public array $reviewTextHighlights,
        public bool $hasOwnerAnswer,
        public ?string $recommendedAction,
        public ?string $brandVoiceTone,
        public ?string $brandVoiceStyle,
        public ?string $settingTone,
        public array $forbiddenPhrases,
        public array $approvedPhrases,
        public array $reviewAnalysis,
        public array $trustedContext,
        public array $localKeywordPlan,
        public array $styleHints,
        public ?string $complianceNotes,
        public ?string $defaultApologyStyle,
        public ?string $aiReplyModel,
        public ?string $aiPromptVersion,
        public ?string $aiReasoningEffort,
        public ?int $aiMaxOutputTokens,
        public string $seoMode,
        public ?string $language,
        public bool $hasWrittenReview,
        public string $reviewMode,
        public bool $requiresApproval,
        public string $replyStrategy,
        public ?string $reviewerName = null,
        public string $textUsedForReply = '',
        public string $replyLanguageSource = 'location_default',
        public bool $languageMetadataConflict = false,
        public bool $providerOriginalLanguageWithoutOriginalText = false,
        public bool $isRatingOnly = false,
        public ?string $businessPrimaryLanguage = null,
        public ?string $publicContactMethod = null,
        public bool $requiresHumanEscalation = false,
        public ?string $escalationReason = null,
        public array $recentReplyHistory = [],
        public ?string $rewriteInstruction = null,
        public int $generationAttempt = 1,
    ) {}

    /**
     * Returns true when this is a rating-only review with absolutely no review text
     * from any source. These reviews cannot support grounded AI replies with specific
     * details — only rating, language, and Brand Voice are available.
     */
    public function isLowInformationRatingOnly(): bool
    {
        return $this->rating !== null
            && ($this->reviewText ?? '') === ''
            && ($this->originalReviewText ?? '') === ''
            && $this->textUsedForReply === ''
            && $this->isRatingOnly;
    }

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
                'preserve_terms' => $this->preserveTerms,
            ],
            'supported_details' => $this->supportedDetails,
            'supported_positive_details' => $this->supportedPositiveDetails,
            'supported_negative_details' => $this->supportedNegativeDetails,
            'review_aspects' => $this->reviewAspects,
            'reply_needed' => $this->replyNeeded,
            'topics' => $this->topics,
            'complaint_categories' => $this->complaintCategories,
            'praise_categories' => $this->praiseCategories,
            'review_highlights' => $this->reviewHighlights,
            'has_owner_answer' => $this->hasOwnerAnswer,
            'recommended_action' => $this->recommendedAction,
            'brand_voice_tone' => $this->brandVoiceTone,
            'brand_voice_style' => $this->brandVoiceStyle,
            'setting_tone' => $this->settingTone,
            'forbidden_phrases' => $this->forbiddenPhrases,
            'approved_phrases' => $this->approvedPhrases,
            'review_analysis' => $this->reviewAnalysis,
            'trusted_context' => $this->trustedContext,
            'local_keyword_plan' => $this->localKeywordPlan,
            'style_hints' => $this->styleHints,
            'compliance_notes' => $this->complianceNotes,
            'default_apology_style' => $this->defaultApologyStyle,
            'seo_mode' => $this->seoMode,
            'language' => $this->language,
            'has_written_review' => $this->hasWrittenReview,
            'review_mode' => $this->reviewMode,
            'requires_approval' => $this->requiresApproval,
            'reply_strategy' => $this->replyStrategy,
            'reviewer_name' => $this->reviewerName,
            'text_used_for_reply' => $this->textUsedForReply,
            'reply_language_source' => $this->replyLanguageSource,
            'language_metadata_conflict' => $this->languageMetadataConflict,
            'provider_original_language_without_original_text' => $this->providerOriginalLanguageWithoutOriginalText,
            'is_rating_only' => $this->isRatingOnly,
            'business_primary_language' => $this->businessPrimaryLanguage,
            'public_contact_method' => $this->publicContactMethod,
            'requires_human_escalation' => $this->requiresHumanEscalation,
            'escalation_reason' => $this->escalationReason,
            'recent_reply_history' => $this->recentReplyHistory,
            'rewrite_instruction' => $this->rewriteInstruction,
            'generation_attempt' => $this->generationAttempt,
        ];
    }

    public function withRewriteInstruction(?string $rewriteInstruction, int $generationAttempt): self
    {
        return new self(
            tenantId: $this->tenantId,
            locationId: $this->locationId,
            reviewId: $this->reviewId,
            locationName: $this->locationName,
            rating: $this->rating,
            reviewText: $this->reviewText,
            originalReviewText: $this->originalReviewText,
            originalLanguage: $this->originalLanguage,
            sentiment: $this->sentiment,
            riskLevel: $this->riskLevel,
            riskScore: $this->riskScore,
            businessName: $this->businessName,
            city: $this->city,
            state: $this->state,
            country: $this->country,
            businessCategories: $this->businessCategories,
            groundedReviewTerms: $this->groundedReviewTerms,
            safeBusinessTerms: $this->safeBusinessTerms,
            seoTerms: $this->seoTerms,
            supportedDetails: $this->supportedDetails,
            supportedPositiveDetails: $this->supportedPositiveDetails,
            supportedNegativeDetails: $this->supportedNegativeDetails,
            preserveTerms: $this->preserveTerms,
            reviewAspects: $this->reviewAspects,
            replyNeeded: $this->replyNeeded,
            topics: $this->topics,
            complaintCategories: $this->complaintCategories,
            praiseCategories: $this->praiseCategories,
            reviewHighlights: $this->reviewHighlights,
            reviewTextHighlights: $this->reviewTextHighlights,
            hasOwnerAnswer: $this->hasOwnerAnswer,
            recommendedAction: $this->recommendedAction,
            brandVoiceTone: $this->brandVoiceTone,
            brandVoiceStyle: $this->brandVoiceStyle,
            settingTone: $this->settingTone,
            forbiddenPhrases: $this->forbiddenPhrases,
            approvedPhrases: $this->approvedPhrases,
            reviewAnalysis: $this->reviewAnalysis,
            trustedContext: $this->trustedContext,
            localKeywordPlan: $this->localKeywordPlan,
            styleHints: $this->styleHints,
            complianceNotes: $this->complianceNotes,
            defaultApologyStyle: $this->defaultApologyStyle,
            aiReplyModel: $this->aiReplyModel,
            aiPromptVersion: $this->aiPromptVersion,
            aiReasoningEffort: $this->aiReasoningEffort,
            aiMaxOutputTokens: $this->aiMaxOutputTokens,
            seoMode: $this->seoMode,
            language: $this->language,
            hasWrittenReview: $this->hasWrittenReview,
            reviewMode: $this->reviewMode,
            requiresApproval: $this->requiresApproval,
            replyStrategy: $this->replyStrategy,
            reviewerName: $this->reviewerName,
            textUsedForReply: $this->textUsedForReply,
            replyLanguageSource: $this->replyLanguageSource,
            languageMetadataConflict: $this->languageMetadataConflict,
            providerOriginalLanguageWithoutOriginalText: $this->providerOriginalLanguageWithoutOriginalText,
            isRatingOnly: $this->isRatingOnly,
            businessPrimaryLanguage: $this->businessPrimaryLanguage,
            publicContactMethod: $this->publicContactMethod,
            requiresHumanEscalation: $this->requiresHumanEscalation,
            escalationReason: $this->escalationReason,
            recentReplyHistory: $this->recentReplyHistory,
            rewriteInstruction: $rewriteInstruction,
            generationAttempt: $generationAttempt,
        );
    }

    /** @return array<int, string> */
    public function safeAspectLabels(): array
    {
        $safeLabels = ['Food', 'Service', 'Atmosphere'];

        return array_values(array_intersect(array_column($this->reviewAspects, 'label'), $safeLabels));
    }

    /** @return array<int, string> */
    public function weakMetadataAspectLabels(): array
    {
        $safeLabels = ['Food', 'Service', 'Atmosphere'];

        return array_values(array_diff(array_column($this->reviewAspects, 'label'), $safeLabels));
    }
}
