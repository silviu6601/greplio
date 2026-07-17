<?php

namespace App\Services\Greplio\ReviewReplies\V2;

use App\Models\Review;
use App\Models\ReviewAnalysisResult;

readonly class ReviewReplyStrategyV2
{
    public const INTENT_POSITIVE_THANKS = 'positive_thanks';

    public const INTENT_MIXED_ACCOUNTABILITY = 'mixed_accountability';

    public const INTENT_NEGATIVE_RESOLUTION = 'negative_resolution';

    public const INTENT_RATING_ONLY_POSITIVE = 'rating_only_positive';

    public const INTENT_RATING_ONLY_CONCERN = 'rating_only_concern';

    public const INTENT_SERIOUS_HOLDING = 'serious_holding_reply';

    public function __construct(
        public string $intent,
        public bool $isRatingOnly,
        public bool $isNegative,
        public bool $isMixed,
        public bool $isPositive,
        /** @var array<int, string> */
        public array $safePositiveHighlights,
        /** @var array<int, string> */
        public array $broadIssueCategories,
        /** @var array<int, string> */
        public array $riskFlags,
        public bool $hasThirdPartyOrViral,
    ) {}

    /**
     * @param  array<int, string>  $reviewTextHighlightsPositive
     * @param  array<int, string>  $reviewTextHighlightsImprovement
     * @param  array<int, array{label: string, value: int|string}>  $reviewAspects
     */
    public static function fromReview(
        Review $review,
        ?ReviewAnalysisResult $analysisResult,
        array $reviewTextHighlightsPositive = [],
        array $reviewTextHighlightsImprovement = [],
        array $reviewAspects = [],
        bool $hasThirdPartyOrViral = false,
    ): self {
        $rating = (int) ($review->rating ?? 0);
        $hasText = filled(trim((string) ($review->review_text ?: $review->original_review_text)));

        if (! $hasText) {
            $intent = $rating >= 4 ? self::INTENT_RATING_ONLY_POSITIVE : self::INTENT_RATING_ONLY_CONCERN;

            return new self(
                intent: $intent,
                isRatingOnly: true,
                isNegative: $rating <= 3,
                isMixed: false,
                isPositive: $rating >= 4,
                safePositiveHighlights: self::safeAspectHighlights($reviewAspects),
                broadIssueCategories: $rating <= 2 ? self::broadIssueCategoriesFromAspects($reviewAspects) : [],
                riskFlags: self::riskFlags($analysisResult),
                hasThirdPartyOrViral: $hasThirdPartyOrViral,
            );
        }

        if ($hasThirdPartyOrViral) {
            return new self(
                intent: $rating <= 2 ? self::INTENT_SERIOUS_HOLDING : self::INTENT_NEGATIVE_RESOLUTION,
                isRatingOnly: false,
                isNegative: true,
                isMixed: false,
                isPositive: false,
                safePositiveHighlights: [],
                broadIssueCategories: self::broadIssueCategoriesFromAnalysis($analysisResult),
                riskFlags: self::riskFlags($analysisResult),
                hasThirdPartyOrViral: true,
            );
        }

        if ($rating <= 3) {
            return new self(
                intent: self::INTENT_NEGATIVE_RESOLUTION,
                isRatingOnly: false,
                isNegative: true,
                isMixed: false,
                isPositive: false,
                safePositiveHighlights: self::safeAspectHighlights($reviewAspects),
                broadIssueCategories: self::broadIssueCategoriesFromAnalysis($analysisResult, $reviewTextHighlightsImprovement),
                riskFlags: self::riskFlags($analysisResult),
                hasThirdPartyOrViral: false,
            );
        }

        $sentiment = $analysisResult?->sentiment ?? $review->sentiment;
        $hasComplaints = ! empty($analysisResult?->complaint_categories)
            || $reviewTextHighlightsImprovement !== [];
        $hasPraise = ! empty($analysisResult?->praise_categories)
            || $reviewTextHighlightsPositive !== [];
        $isMixed = $sentiment === 'mixed' || ($hasComplaints && $hasPraise);

        if ($isMixed) {
            return new self(
                intent: self::INTENT_MIXED_ACCOUNTABILITY,
                isRatingOnly: false,
                isNegative: false,
                isMixed: true,
                isPositive: false,
                safePositiveHighlights: self::safeAspectHighlights($reviewAspects, $reviewTextHighlightsPositive),
                broadIssueCategories: self::broadIssueCategoriesFromAnalysis($analysisResult, $reviewTextHighlightsImprovement),
                riskFlags: self::riskFlags($analysisResult),
                hasThirdPartyOrViral: false,
            );
        }

        return new self(
            intent: self::INTENT_POSITIVE_THANKS,
            isRatingOnly: false,
            isNegative: false,
            isMixed: false,
            isPositive: true,
            safePositiveHighlights: self::safeAspectHighlights($reviewAspects, $reviewTextHighlightsPositive),
            broadIssueCategories: [],
            riskFlags: [],
            hasThirdPartyOrViral: false,
        );
    }

    /**
     * @param  array<int, array{label: string, value: int|string}>  $aspects
     * @param  array<int, string>  $textHighlights
     * @return array<int, string>
     */
    private static function safeAspectHighlights(array $aspects, array $textHighlights = []): array
    {
        $positive = [];

        foreach ($aspects as $aspect) {
            $value = is_numeric($aspect['value'] ?? null) ? (int) $aspect['value'] : 0;
            $label = is_string($aspect['label'] ?? null) ? trim((string) $aspect['label']) : '';

            if ($label !== '' && $value >= 4) {
                $positive[] = $label;
            }
        }

        foreach ($textHighlights as $highlight) {
            if (! in_array(mb_strtolower($highlight), array_map('mb_strtolower', $positive), true)) {
                $positive[] = $highlight;
            }
        }

        return array_values(array_unique($positive));
    }

    /**
     * @param  array<int, array{label: string, value: int|string}>  $aspects
     * @return array<int, string>
     */
    private static function broadIssueCategoriesFromAspects(array $aspects): array
    {
        $categories = [];

        foreach ($aspects as $aspect) {
            $value = is_numeric($aspect['value'] ?? null) ? (int) $aspect['value'] : 0;
            $label = is_string($aspect['label'] ?? null) ? trim((string) $aspect['label']) : '';

            if ($label !== '' && $value <= 3) {
                $categories[] = $label;
            }
        }

        return array_values(array_unique($categories));
    }

    /**
     * @param  array<int, string>  $textHighlights
     * @return array<int, string>
     */
    private static function broadIssueCategoriesFromAnalysis(?ReviewAnalysisResult $analysisResult, array $textHighlights = []): array
    {
        $categories = [];

        if ($analysisResult !== null) {
            foreach ($analysisResult->complaint_categories ?? [] as $category) {
                $categories[] = str_replace('_', ' ', (string) $category);
            }
        }

        return array_values(array_unique($categories));
    }

    /**
     * @return array<int, string>
     */
    private static function riskFlags(?ReviewAnalysisResult $analysisResult): array
    {
        if ($analysisResult === null) {
            return [];
        }

        $flags = [];

        if (in_array($analysisResult->risk_level, ['high', 'critical'], true)) {
            $flags[] = $analysisResult->risk_level.'_risk';
        }

        return $flags;
    }
}
