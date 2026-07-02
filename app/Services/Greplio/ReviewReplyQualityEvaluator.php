<?php

namespace App\Services\Greplio;

use App\Models\Review;
use App\Services\Greplio\ReviewReplies\ReviewReplyGenerationInput;
use Illuminate\Support\Str;

class ReviewReplyQualityEvaluator
{
    /**
     * @var array<int, string>
     */
    private array $staleTemplatePatterns = [
        "thank you for the kind review. we're glad you enjoyed your experience",
        'we are glad you enjoyed your experience',
        'we are sorry the experience affected your visit',
        'service affected your visit',
        'your experience',
        'the general',
        'seo optimized',
    ];

    /**
     * @var array<int, string>
     */
    private array $sensitiveUngroundedTerms = [
        'service',
        'wait time',
        'price',
        'prices',
        'pricing',
        'atmosphere',
        'food',
        'drinks',
    ];

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function evaluate(Review $review, string $reply, ReviewReplyGenerationInput $input, array $metadata = []): ReviewReplyQualityEvaluation
    {
        $reasons = [];
        $score = 100;
        $normalizedReply = Str::lower($reply);
        $wordCount = str_word_count(Str::ascii($reply));

        if (($metadata['language_issue'] ?? false) === true) {
            $score -= 20;
            $reasons[] = 'language_mismatch';
        }

        if (($metadata['broken_diacritics'] ?? false) === true) {
            $score -= 30;
            $reasons[] = 'broken_diacritics';
        }

        if (($metadata['unsupported_terms'] ?? []) !== []) {
            $score -= 35;
            $reasons[] = 'unsupported_topics';
        }

        if (($metadata['near_duplicate'] ?? false) === true) {
            $score -= 18;
            $reasons[] = 'repetitive_template';
        }

        if ($this->matchesStaleTemplate($normalizedReply)) {
            $score -= 30;
            $reasons[] = 'generic_stale_template';
        }

        if ($this->containsReviewChangeRequest($normalizedReply)) {
            $score -= 35;
            $reasons[] = 'asks_for_review_change';
        }

        if ($this->containsUnsafeCompensation($normalizedReply, (bool) ($metadata['compensation_allowed'] ?? false))) {
            $score -= 35;
            $reasons[] = 'offers_compensation';
        }

        if ($this->containsUnsafeFollowUpClaim($normalizedReply, $input)) {
            $score -= 18;
            $reasons[] = 'unsafe_follow_up_claim';
        }

        if ($this->containsPromotionalOrUnsafeClaim($normalizedReply)) {
            $score -= 28;
            $reasons[] = 'unsafe_promotional_claim';
        }

        if ($this->isKeywordStuffed($normalizedReply, $input, $wordCount)) {
            $score -= 18;
            $reasons[] = 'keyword_stuffing';
        }

        if ($this->isTooLongOrRobotic($input, $wordCount, $reply)) {
            $score -= 12;
            $reasons[] = 'not_concise_human';
        }

        if ($input->businessName !== null && ! $this->containsExactTerm($reply, $input->businessName)) {
            $score -= 12;
            $reasons[] = 'missing_business_name';
        }

        if (
            $input->hasWrittenReview
            && in_array($input->reviewMode, ['positive_written', 'mixed_written'], true)
            && $this->ignoresWrittenReviewDetails($reply, $input)
        ) {
            $score -= 25;
            $reasons[] = 'missing_review_details';
        }

        if ($input->reviewMode === 'negative_written' && $this->ignoresNegativeComplaint($reply, $input)) {
            $score -= 30;
            $reasons[] = 'ignores_negative_complaint';
        }

        if (str_starts_with($input->reviewMode, 'rating_only') && $this->overExplainsRatingOnlyReply($reply, $input, $wordCount, $metadata)) {
            $score -= 25;
            $reasons[] = 'overexplains_rating_only';
        }

        if ($this->containsSensitiveInferredTopic($reply, $input, $metadata)) {
            $score -= 22;
            $reasons[] = 'invented_topic';
        }

        $score = max(0, min(100, $score));
        $reasons = array_values(array_unique($reasons));
        $hardFailureReasons = [
            'language_mismatch',
            'broken_diacritics',
            'unsupported_topics',
            'repetitive_template',
            'generic_stale_template',
            'asks_for_review_change',
            'offers_compensation',
            'unsafe_follow_up_claim',
            'unsafe_promotional_claim',
            'missing_review_details',
            'ignores_negative_complaint',
            'overexplains_rating_only',
            'invented_topic',
        ];
        $passed = $score >= 75 && array_intersect($reasons, $hardFailureReasons) === [];

        return new ReviewReplyQualityEvaluation(
            passed: $passed,
            score: $score,
            reasons: $reasons,
            rewriteInstruction: $passed ? null : $this->rewriteInstruction($input, $reasons, $metadata),
        );
    }

    private function matchesStaleTemplate(string $normalizedReply): bool
    {
        foreach ($this->staleTemplatePatterns as $pattern) {
            if (str_contains($normalizedReply, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function containsReviewChangeRequest(string $normalizedReply): bool
    {
        foreach ([
            'change your review',
            'update your review',
            'edit your review',
            'remove your review',
            'delete your review',
            'take down your review',
        ] as $pattern) {
            if (str_contains($normalizedReply, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function containsUnsafeCompensation(string $normalizedReply, bool $compensationAllowed): bool
    {
        if ($compensationAllowed) {
            return false;
        }

        foreach ([
            'refund',
            'compensation',
            'discount',
            'coupon',
            'gift card',
            'giftcard',
            'free',
            'voucher',
            'incentive',
        ] as $pattern) {
            if (str_contains($normalizedReply, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function containsUnsafeFollowUpClaim(string $normalizedReply, ReviewReplyGenerationInput $input): bool
    {
        if (str_contains($normalizedReply, 'we will investigate') || str_contains($normalizedReply, 'we are investigating')) {
            return true;
        }

        if (($input->reviewMode === 'rating_only_negative' || $input->reviewMode === 'negative_written') && str_contains($normalizedReply, 'we will follow up')) {
            return true;
        }

        return false;
    }

    private function containsPromotionalOrUnsafeClaim(string $normalizedReply): bool
    {
        foreach ([
            'award-winning',
            'award winning',
            'best in town',
            'guaranteed',
            'we guarantee',
        ] as $pattern) {
            if (str_contains($normalizedReply, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isKeywordStuffed(string $normalizedReply, ReviewReplyGenerationInput $input, int $wordCount): bool
    {
        if ($wordCount <= 3) {
            return false;
        }

        $needleTerms = array_filter(array_merge(
            [$input->businessName, $input->city],
            $input->seoTerms,
            $input->supportedDetails,
        ));

        foreach ($needleTerms as $term) {
            $normalizedTerm = Str::lower((string) $term);

            if ($normalizedTerm === '') {
                continue;
            }

            if (substr_count($normalizedReply, $normalizedTerm) > 2) {
                return true;
            }
        }

        return false;
    }

    private function isTooLongOrRobotic(ReviewReplyGenerationInput $input, int $wordCount, string $reply): bool
    {
        $sentenceCount = preg_match_all('/[.!?]+/u', $reply);
        $maxWords = str_starts_with($input->reviewMode, 'rating_only') ? 30 : 65;

        return $wordCount > $maxWords || $sentenceCount > 4;
    }

    private function ignoresWrittenReviewDetails(string $reply, ReviewReplyGenerationInput $input): bool
    {
        $details = $input->reviewMode === 'negative_written'
            ? array_merge($input->supportedNegativeDetails, $input->supportedDetails)
            : array_merge($input->supportedPositiveDetails, $input->supportedDetails);

        $details = array_values(array_unique(array_filter($details)));

        if ($details === []) {
            return false;
        }

        foreach ($details as $detail) {
            if ($this->containsExactTerm($reply, $detail)) {
                return false;
            }
        }

        return true;
    }

    private function ignoresNegativeComplaint(string $reply, ReviewReplyGenerationInput $input): bool
    {
        if ($input->replyStrategy === 'deescalate_risk') {
            return false;
        }

        if ($input->supportedNegativeDetails === []) {
            return false;
        }

        foreach ($input->supportedNegativeDetails as $detail) {
            if ($this->containsExactTerm($reply, $detail)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function overExplainsRatingOnlyReply(string $reply, ReviewReplyGenerationInput $input, int $wordCount, array $metadata): bool
    {
        if (! str_starts_with($input->reviewMode, 'rating_only')) {
            return false;
        }

        if ($wordCount > 30) {
            return true;
        }

        if (($metadata['unsupported_terms'] ?? []) !== []) {
            return true;
        }

        foreach (array_merge($this->sensitiveUngroundedTerms, $input->supportedDetails, $input->topics) as $term) {
            if ($term !== null && $this->containsExactTerm($reply, (string) $term)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function containsSensitiveInferredTopic(string $reply, ReviewReplyGenerationInput $input, array $metadata): bool
    {
        $unsupportedTerms = array_map(
            static fn (mixed $value): string => Str::lower((string) $value),
            (array) ($metadata['unsupported_terms'] ?? []),
        );

        foreach ($this->sensitiveUngroundedTerms as $term) {
            if (
                in_array($term, $unsupportedTerms, true)
                || in_array(Str::lower($term), array_map('strtolower', (array) ($metadata['soft_unsupported_terms'] ?? [])), true)
            ) {
                return true;
            }

            if ($this->containsExactTerm($reply, $term) && ! $this->containsSupportedDetail($term, $input)) {
                return true;
            }
        }

        return false;
    }

    private function containsSupportedDetail(string $term, ReviewReplyGenerationInput $input): bool
    {
        foreach (array_merge($input->supportedDetails, $input->supportedPositiveDetails, $input->supportedNegativeDetails) as $detail) {
            if (Str::lower((string) $detail) === Str::lower($term)) {
                return true;
            }
        }

        return false;
    }

    private function containsExactTerm(string $text, string $term): bool
    {
        $pattern = '/\b'.str_replace('\ ', '\s+', preg_quote($term, '/')).'\b/ui';

        return preg_match($pattern, $text) === 1;
    }

    /**
     * @param  array<int, string>  $reasons
     * @param  array<string, mixed>  $metadata
     */
    private function rewriteInstruction(ReviewReplyGenerationInput $input, array $reasons, array $metadata): string
    {
        $instructions = [
            'Rewrite the reply from scratch and fix every issue below.',
            'Keep it concise, human, and natural.',
            'Use the exact review language and preserve all business/location names and diacritics exactly.',
        ];

        if ($input->businessName !== null) {
            $instructions[] = "Mention {$input->businessName} naturally once.";
        }

        if (in_array('missing_review_details', $reasons, true) || in_array('ignores_negative_complaint', $reasons, true)) {
            $details = $input->reviewMode === 'negative_written'
                ? $input->supportedNegativeDetails
                : $input->supportedPositiveDetails;

            if ($details !== []) {
                $instructions[] = 'Ground the reply in these real review details only: '.implode(', ', array_slice($details, 0, 2)).'.';
            }
        }

        if (in_array('overexplains_rating_only', $reasons, true)) {
            $instructions[] = 'This is a rating-only review, so keep the reply short and do not mention service, wait time, price, food, or other visit details.';
        }

        if (in_array('invented_topic', $reasons, true) || in_array('unsupported_topics', $reasons, true)) {
            $unsupportedTerms = array_values(array_unique((array) ($metadata['unsupported_terms'] ?? [])));

            if ($unsupportedTerms !== []) {
                $instructions[] = 'Do not mention these unsupported topics: '.implode(', ', $unsupportedTerms).'.';
            } else {
                $instructions[] = 'Remove invented or unsupported topics.';
            }
        }

        if (in_array('generic_stale_template', $reasons, true) || in_array('repetitive_template', $reasons, true)) {
            $instructions[] = 'Avoid generic templates and vary the wording.';
        }

        if (in_array('unsafe_follow_up_claim', $reasons, true)) {
            $instructions[] = 'Do not promise investigation or follow-up; if needed, invite the customer to share more detail in a safe way.';
        }

        if (in_array('unsafe_promotional_claim', $reasons, true)) {
            $instructions[] = 'Remove promotional claims, guarantees, or superlatives.';
        }

        if (in_array('asks_for_review_change', $reasons, true) || in_array('offers_compensation', $reasons, true)) {
            $instructions[] = 'Do not ask for review changes or offer incentives, discounts, refunds, or compensation.';
        }

        return implode(' ', $instructions);
    }
}
