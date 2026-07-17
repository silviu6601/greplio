<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use App\Services\Greplio\ReviewReplies\V2\ReviewReplyFallbackFactoryV2;
use App\Services\Greplio\ReviewReplies\V2\ReviewReplyStrategyV2;

class RuleBasedReviewReplyGenerator implements ReviewReplyGeneratorInterface
{
    public function __construct(
        private ReviewReplyFallbackFactoryV2 $fallbackFactory,
    ) {}

    public function providerSlug(): string
    {
        return 'rule_based_v1';
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        $language = $this->languageCode($input);
        $strategy = $this->buildStrategy($input);

        $draft = $this->fallbackFactory->build(
            strategy: $strategy,
            language: $language,
            contactEmail: $input->publicContactMethod,
        );

        return new ReviewReplyGenerationResult(
            draftText: $draft,
            provider: $this->providerSlug(),
            model: null,
            promptVersion: 'rule_based_v1',
            safetyFlags: ['deterministic_template'],
            metadata: [
                'template_strategy' => $strategy->intent,
                'fallback_template' => $input->hasWrittenReview ? $input->reviewMode : 'rating_only',
                'v2_strategy' => true,
            ],
        );
    }

    private function buildStrategy(ReviewReplyGenerationInput $input): ReviewReplyStrategyV2
    {
        $rating = (int) ($input->rating ?? 0);
        $hasText = filled($input->textUsedForReply ?: $input->reviewText);
        $positiveHighlights = $input->reviewTextHighlights['positive'] ?? [];
        $improvementHighlights = $input->reviewTextHighlights['improvement'] ?? [];

        if (! $hasText) {
            $intent = $rating >= 4
                ? ReviewReplyStrategyV2::INTENT_RATING_ONLY_POSITIVE
                : ReviewReplyStrategyV2::INTENT_RATING_ONLY_CONCERN;

            return new ReviewReplyStrategyV2(
                intent: $intent,
                isRatingOnly: true,
                isNegative: $rating <= 3,
                isMixed: false,
                isPositive: $rating >= 4,
                safePositiveHighlights: [],
                broadIssueCategories: [],
                riskFlags: [],
                hasThirdPartyOrViral: false,
            );
        }

        if ($rating <= 3) {
            return new ReviewReplyStrategyV2(
                intent: ReviewReplyStrategyV2::INTENT_NEGATIVE_RESOLUTION,
                isRatingOnly: false,
                isNegative: true,
                isMixed: false,
                isPositive: false,
                safePositiveHighlights: [],
                broadIssueCategories: [],
                riskFlags: [],
                hasThirdPartyOrViral: false,
            );
        }

        $isMixed = ! empty($input->complaintCategories) && (! empty($input->praiseCategories) || $positiveHighlights !== []);

        if ($isMixed) {
            return new ReviewReplyStrategyV2(
                intent: ReviewReplyStrategyV2::INTENT_MIXED_ACCOUNTABILITY,
                isRatingOnly: false,
                isNegative: false,
                isMixed: true,
                isPositive: false,
                safePositiveHighlights: $positiveHighlights,
                broadIssueCategories: [],
                riskFlags: [],
                hasThirdPartyOrViral: false,
            );
        }

        return new ReviewReplyStrategyV2(
            intent: ReviewReplyStrategyV2::INTENT_POSITIVE_THANKS,
            isRatingOnly: false,
            isNegative: false,
            isMixed: false,
            isPositive: true,
            safePositiveHighlights: $positiveHighlights,
            broadIssueCategories: [],
            riskFlags: [],
            hasThirdPartyOrViral: false,
        );
    }

    private function languageCode(ReviewReplyGenerationInput $input): string
    {
        $language = strtolower((string) ($input->language ?? 'en'));

        return match (true) {
            str_starts_with($language, 'ro') => 'ro',
            str_starts_with($language, 'es') => 'es',
            str_starts_with($language, 'fr') => 'fr',
            str_starts_with($language, 'de') => 'de',
            str_starts_with($language, 'it') => 'it',
            str_starts_with($language, 'pt') => 'pt',
            default => 'en',
        };
    }
}
