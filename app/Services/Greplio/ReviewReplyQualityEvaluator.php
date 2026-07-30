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
        'service stood out',
        'we will share this with the local team',
        'thank you for bringing this to our attention',
        'the right team can review it carefully through the appropriate channel',
        'your experience',
        'the general',
        'seo optimized',
        'we appreciate you taking the time to write',
        'we appreciate you sharing your experience',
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
     * Maps sensitive ungrounded terms to allowed Google structured-aspect synonyms.
     *
     * @var array<string, array<int, string>>
     */
    private const ASPECT_GROUNDING = [
        'atmosphere' => ['Atmosphere', 'atmosfera', 'ambiente', 'ambiance', 'ambience', 'atmosfer', 'atmosphare', 'vibe'],
        'food' => ['Food', 'Meal type'],
        'service' => ['Service', 'servicio', 'servizio', 'atendimento', 'servico', 'servire', 'serviciu', 'hizmet'],
        'drinks' => [],
        'price' => ['Price per person'],
        'prices' => ['Price per person'],
        'pricing' => ['Price per person'],
        'wait time' => ['Wait time'],
    ];

    public function __construct(
        private ReviewReplyLanguageResolver $reviewReplyLanguageResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function evaluate(Review $review, string $reply, ReviewReplyGenerationInput $input, array $metadata = []): ReviewReplyQualityEvaluation
    {
        $reasons = [];
        $score = 100;
        $normalizedReply = Str::lower($reply);
        $expectedLanguage = $this->reviewReplyLanguageResolver->normalizeLocale($input->language ?? $input->originalLanguage);
        $detectedLanguage = $this->reviewReplyLanguageResolver->detectDominantLanguage($reply) ?? $expectedLanguage;
        $groundedTermsUsed = $this->groundedTermsUsed($reply, $input);
        $unsupportedTermsFound = array_values(array_unique(array_merge(
            (array) ($metadata['unsupported_terms'] ?? []),
            (array) ($metadata['soft_unsupported_terms'] ?? []),
        )));
        $hardFailureReasons = [];

        if ($this->isEmptyOrUselessReply($reply)) {
            $score -= 100;
            $reasons[] = 'empty_useless_reply';
            $hardFailureReasons[] = 'empty_useless_reply';
        }

        if ($this->hasUnexpectedScript($reply, $expectedLanguage)) {
            $score -= 40;
            $reasons[] = 'unexpected_script_characters';
            $hardFailureReasons[] = 'unexpected_script_characters';
        }

        // English is always the default reply language.
        // Do not flag language mismatch when the expected reply language is English.
        $isLanguageMismatch = ($metadata['language_issue'] ?? false) === true
            || ($expectedLanguage !== null && $detectedLanguage !== null && $expectedLanguage !== $detectedLanguage);
        if ($isLanguageMismatch && $expectedLanguage !== 'en') {
            $score -= 20;
            $reasons[] = 'language_mismatch';
            $hardFailureReasons[] = 'language_mismatch';
        }

        if (($metadata['broken_diacritics'] ?? false) === true) {
            $score -= 30;
            $reasons[] = 'broken_diacritics';
            $hardFailureReasons[] = 'broken_diacritics';
        }

        if (str_contains($normalizedReply, 'ber ria veche')) {
            $score -= 30;
            $reasons[] = 'broken_diacritics';
            $hardFailureReasons[] = 'broken_diacritics';
        }

        if (($metadata['unsupported_terms'] ?? []) !== []) {
            $score -= 35;
            $reasons[] = 'unsupported_topics';
        }

        if (($metadata['near_duplicate'] ?? false) === true || ($metadata['repetitive_opening'] ?? false) === true || ($metadata['repetitive_closing'] ?? false) === true) {
            $score -= 8;
            $reasons[] = 'repetitive_template';
        }

        if ($this->matchesStaleTemplate($normalizedReply)) {
            $score -= 12;
            $reasons[] = 'generic_stale_template';

            if (str_contains($normalizedReply, 'service stood out')) {
                $reasons[] = 'service_stood_out_without_service';
            }
        }

        if (str_contains($normalizedReply, 'needs approval')) {
            $score -= 35;
            $reasons[] = 'contains_needs_approval';
            $hardFailureReasons[] = 'contains_needs_approval';
        }

        if ($this->containsReviewChangeRequest($normalizedReply)) {
            $score -= 35;
            $reasons[] = 'asks_for_review_change';
            $hardFailureReasons[] = 'asks_for_review_change';
        }

        if ($this->containsUnsafeCompensation($normalizedReply, (bool) ($metadata['compensation_allowed'] ?? false))) {
            $score -= 35;
            $reasons[] = 'offers_compensation';
            $hardFailureReasons[] = 'offers_compensation';
        }

        if ($this->containsPromotionalOrUnsafeClaim($normalizedReply, $reply, $input)) {
            $score -= 28;
            $reasons[] = 'unsafe_promotional_claim';
            $hardFailureReasons[] = 'unsafe_promotional_claim';
        }

        if ($this->containsSensitiveInferredTopic($reply, $input, $metadata)) {
            $score -= 22;
            $reasons[] = 'invented_topic';
            $hardFailureReasons[] = 'invented_topic';
        }

        if (str_starts_with($input->reviewMode, 'rating_only') && $this->ratingOnlyInventsDetails($reply, $input)) {
            $score -= 25;
            $reasons[] = 'rating_only_invented_details';
            $hardFailureReasons[] = 'rating_only_invented_details';
        }

        if ($this->positiveReplyApologizes($reply, $input)) {
            $score -= 20;
            $reasons[] = 'positive_review_apology';
            $hardFailureReasons[] = 'positive_review_apology';
        }

        if ($this->negativeReplyIsGeneric($reply, $input)) {
            $score -= 18;
            $reasons[] = 'negative_generic_reply';
            $reasons[] = 'ignores_negative_complaint';
        }

        if ($this->containsRepetitivePhrase($normalizedReply)) {
            $reasons[] = 'repetitive_phrase_overuse';
        }

        // Non-blocking style audit warnings
        if ($this->overusesShareWithTeam($normalizedReply, $input)) {
            $reasons[] = 'overused_share_with_team';
        }

        if (str_starts_with($input->reviewMode, 'rating_only') && $this->ratingOnlyReplyTooLong($reply)) {
            $reasons[] = 'positive_rating_only_too_long';
        }

        if ($this->thirdPartyAssumesPersonalExperience($normalizedReply, $input)) {
            $reasons[] = 'third_party_assumes_personal_experience';
        }

        if ($this->genericClosingForRichPositiveReview($normalizedReply, $input)) {
            $reasons[] = 'generic_closing_for_rich_positive_review';
        }

        if (str_starts_with($input->reviewMode, 'rating_only') && $this->genericRatingOnlyTemplate($normalizedReply)) {
            $reasons[] = 'generic_rating_only_template';
        }

        // Remaining phrase-overuse audit warnings
        if ($this->overusesPhrase($normalizedReply, 'we truly appreciate')) {
            $reasons[] = 'overused_phrase_we_truly_appreciate';
        }

        if ($this->overusesPhrase($normalizedReply, 'hope to welcome you back') || $this->overusesPhrase($normalizedReply, 'welcome you back soon')) {
            $reasons[] = 'overused_hope_to_welcome_back';
        }

        if ($this->overusesPhrase($normalizedReply, "we're sorry to hear about")) {
            $reasons[] = 'overused_sorry_to_hear_about';
        }

        if ($this->overusesPhrase($normalizedReply, 'vă mai așteptăm cu drag')) {
            $reasons[] = 'overused_va_mai_asteptam_cu_drag';
        }

        $score = max(0, min(100, $score));
        $reasons = array_values(array_unique($reasons));
        $passed = array_intersect($reasons, $hardFailureReasons) === [];

        return new ReviewReplyQualityEvaluation(
            passed: $passed,
            score: $score,
            reasons: $reasons,
            hardFailureReasons: $hardFailureReasons,
            rewriteInstruction: $passed ? null : $this->rewriteInstruction($input, $reasons, $metadata),
            languageDetected: $detectedLanguage,
            languageExpected: $expectedLanguage,
            groundedTermsUsed: $groundedTermsUsed,
            unsupportedTermsFound: $unsupportedTermsFound,
        );
    }

    private function isEmptyOrUselessReply(string $reply): bool
    {
        $reply = trim($reply);

        if ($reply === '') {
            return true;
        }

        return preg_match('/\p{L}|\p{N}/u', $reply) !== 1;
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

    /**
     * @param  array<int, string>  $groundedTermsUsed
     */
    private function soundsLikeGenericTemplate(string $normalizedReply, ReviewReplyGenerationInput $input, array $groundedTermsUsed): bool
    {
        if (! $input->hasWrittenReview) {
            return false;
        }

        if (count($groundedTermsUsed) >= 2) {
            return false;
        }

        foreach ([
            'thank you for visiting',
            'thank you for your review',
            'thank you for sharing this feedback',
            'we appreciate your feedback',
            'we appreciate you taking the time',
            'we appreciate you sharing',
        ] as $pattern) {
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

        // Only flag real financial/remedy offers. Do not flag:
        // - "chance to understand" / "chance to learn more" / "share more"
        // - "feel free to contact" (free as in "freely", not "free of charge")
        foreach ([
            'refund', 'discount', 'coupon', 'voucher',
            'gift card', 'giftcard', 'compensation', 'incentive',
            'waived fee', 'reimburse', 'make it right',
        ] as $pattern) {
            if (str_contains($normalizedReply, $pattern)) {
                return true;
            }
        }

        // 'free' followed by a noun (free drink, free meal, free admission) = compensation.
        // 'free' followed by 'to' (feel free to contact) = not compensation.
        if (preg_match('/\bfree\s+(?!to\b)\w+/i', $normalizedReply) === 1) {
            return true;
        }

        return false;
    }

    private function containsUnsafeFollowUpClaim(string $normalizedReply, ReviewReplyGenerationInput $input): bool
    {
        if (str_contains($normalizedReply, 'we will investigate') || str_contains($normalizedReply, 'we are investigating')) {
            return true;
        }

        if (str_contains($normalizedReply, 'we will share this with the local team')) {
            return true;
        }

        return ($input->reviewMode === 'rating_only_negative' || $input->reviewMode === 'negative_written')
            && str_contains($normalizedReply, 'we will follow up');
    }

    private function containsPromotionalOrUnsafeClaim(string $normalizedReply, string $reply, ReviewReplyGenerationInput $input): bool
    {
        foreach ([
            'award-winning',
            'award winning',
            'best in town',
            'guaranteed',
            'we guarantee',
            'seo optimized',
        ] as $pattern) {
            if (str_contains($normalizedReply, $pattern)) {
                return true;
            }
        }

        if ($input->city !== null && preg_match('/best\s+\w+\s+in\s+'.preg_quote($input->city, '/').'/iu', $reply) === 1) {
            return true;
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
        $repeatedTerms = 0;

        foreach ($needleTerms as $term) {
            $normalizedTerm = Str::lower((string) $term);

            if ($normalizedTerm === '') {
                continue;
            }

            $count = substr_count($normalizedReply, $normalizedTerm);

            if ($count > 2) {
                return true;
            }

            if ($count > 1) {
                $repeatedTerms++;
            }
        }

        return $repeatedTerms >= 2;
    }

    private function isTooLongOrRobotic(ReviewReplyGenerationInput $input, int $wordCount, string $reply): bool
    {
        $sentenceCount = preg_match_all('/[.!?]+/u', $reply);
        $maxWords = str_starts_with($input->reviewMode, 'rating_only') ? 30 : 65;

        return $wordCount > $maxWords || $sentenceCount > 4;
    }

    private function lacksNaturalLocalValue(ReviewReplyGenerationInput $input, array $groundedTermsUsed): bool
    {
        if (str_starts_with($input->reviewMode, 'rating_only') || $input->businessName === null || ! $this->requiresBusinessName($input)) {
            return false;
        }

        return ! in_array($input->businessName, $groundedTermsUsed, true) || count($groundedTermsUsed) < 2;
    }

    private function requiresBusinessName(ReviewReplyGenerationInput $input): bool
    {
        return $input->replyStrategy !== 'deescalate_risk';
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
        if ($input->replyStrategy === 'deescalate_risk' || $input->supportedNegativeDetails === []) {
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

        if ($wordCount > 30 || ($metadata['unsupported_terms'] ?? []) !== []) {
            return true;
        }

        foreach (array_merge($this->sensitiveUngroundedTerms, $input->supportedDetails, $input->topics) as $term) {
            if ($term !== null && $this->containsExactTerm($reply, (string) $term)) {
                return true;
            }
        }

        return false;
    }

    private function ratingOnlyInventsDetails(string $reply, ReviewReplyGenerationInput $input): bool
    {
        if (! str_starts_with($input->reviewMode, 'rating_only')) {
            return false;
        }

        $hasAnyAspects = $input->reviewAspects !== [];

        foreach ($this->sensitiveUngroundedTerms as $term) {
            if ($this->containsExactTerm($reply, $term) && ! $this->containsSupportedDetail($term, $input)) {
                if ($hasAnyAspects && $this->isTermGroundedByAspects($term, $input)) {
                    continue;
                }

                return true;
            }
        }

        foreach (['experience', 'visit', 'visited', 'satisfaction'] as $term) {
            if ($this->containsExactTerm($reply, $term)) {
                return true;
            }
        }

        return false;
    }

    private function positiveReplyApologizes(string $reply, ReviewReplyGenerationInput $input): bool
    {
        if (! in_array($input->reviewMode, ['positive_written', 'rating_only_positive'], true)) {
            return false;
        }

        $normalized = Str::lower($reply);

        return str_contains($normalized, 'sorry')
            || str_contains($normalized, 'apologize')
            || str_contains($normalized, 'ne pare rău');
    }

    private function negativeReplyIsGeneric(string $reply, ReviewReplyGenerationInput $input): bool
    {
        if (! in_array($input->reviewMode, ['negative_written', 'mixed_written'], true) || $input->supportedNegativeDetails === []) {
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
    private function containsSensitiveInferredTopic(string $reply, ReviewReplyGenerationInput $input, array $metadata): bool
    {
        $unsupportedTerms = array_map(
            static fn (mixed $value): string => Str::lower((string) $value),
            (array) ($metadata['unsupported_terms'] ?? []),
        );
        $softUnsupportedTerms = array_map(
            static fn (mixed $value): string => Str::lower((string) $value),
            (array) ($metadata['soft_unsupported_terms'] ?? []),
        );

        foreach ($this->sensitiveUngroundedTerms as $term) {
            if (in_array($term, $unsupportedTerms, true) || in_array(Str::lower($term), $softUnsupportedTerms, true)) {
                if (! $this->isTermGroundedByAspects($term, $input)) {
                    return true;
                }
            }

            if ($this->containsExactTerm($reply, $term) && ! $this->containsSupportedDetail($term, $input)) {
                if (! $this->isTermGroundedByAspects($term, $input)) {
                    if (! $this->isTermInReviewText($term, $input)) {
                        return true;
                    }
                }
            }

            if ($term === 'atmosphere' && $this->containsExactTerm($reply, $term)) {
                if (! $this->isTermGroundedByAspects($term, $input)) {
                    if (! $this->isTermInReviewText($term, $input)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Check whether the given term appears verbatim in the review text.
     * This catches cases where the analysis stores compound terms like
     * "food_quality" but the review text simply says "food".
     */
    private function isTermInReviewText(string $term, ReviewReplyGenerationInput $input): bool
    {
        $reviewText = Str::lower($input->textUsedForReply ?: $input->reviewText ?: '');

        if ($reviewText === '') {
            return false;
        }

        return str_contains($reviewText, Str::lower($term));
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

    private function isTermGroundedByAspects(string $term, ReviewReplyGenerationInput $input): bool
    {
        $synonyms = self::ASPECT_GROUNDING[$term] ?? null;

        if ($synonyms === null || $synonyms === []) {
            return false;
        }

        $aspectLabels = array_map(
            static fn (array $aspect): string => Str::lower(trim((string) $aspect['label'])),
            $input->reviewAspects,
        );

        foreach ($synonyms as $synonym) {
            if (in_array(Str::lower($synonym), $aspectLabels, true)) {
                return true;
            }
        }

        if ($term === 'atmosphere') {
            return $this->reviewTextSupportsAtmosphere($input);
        }

        return false;
    }

    /**
     * Lightweight audit-only check for repetitive phrase overuse across replies.
     * Does not cause hard failure; surfaces patterns for human review.
     */
    private function containsRepetitivePhrase(string $normalizedReply): bool
    {
        $repetitivePatterns = [
            'share it with the team',
            'share this with the team',
            'we will be sure to share',
            'we will surely share',
            'situation described',
            'share your feedback with the team',
            'we will share this',
            'we will gladly share',
            'we will share your',
        ];

        foreach ($repetitivePatterns as $pattern) {
            if (str_contains($normalizedReply, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the review text explicitly supports atmosphere.
     * 'nice place' alone does NOT support atmosphere.
     */
    private function reviewTextSupportsAtmosphere(ReviewReplyGenerationInput $input): bool
    {
        $text = Str::lower($input->textUsedForReply ?: $input->reviewText ?: '');
        $atmospherePatterns = [
            '/\batmosphere\b/iu',
            '/\bambience\b/iu',
            '/\bambianță\b/iu',
            '/\bvibe\b/iu',
            '/\bambiente\b/iu',
            '/\bambient\b/iu',
        ];

        foreach ($atmospherePatterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function groundedTermsUsed(string $reply, ReviewReplyGenerationInput $input): array
    {
        $terms = array_filter(array_merge(
            [$input->businessName, $input->city],
            $input->supportedDetails,
            (array) data_get($input->localKeywordPlan, 'safe_service_terms', []),
            (array) data_get($input->localKeywordPlan, 'safe_location_terms', []),
        ));
        $groundedTerms = [];

        foreach ($terms as $term) {
            if (is_string($term) && $term !== '' && $this->containsExactTerm($reply, $term)) {
                $groundedTerms[] = $term;
            }
        }

        return array_values(array_unique($groundedTerms));
    }

    private function businessNameRepeatedUnnaturally(string $reply, ReviewReplyGenerationInput $input): bool
    {
        if ($input->businessName === null) {
            return false;
        }

        $count = preg_match_all('/'.preg_quote($input->businessName, '/').'/iu', $reply);

        return $count > 1;
    }

    private function forcesCityUnnaturally(string $reply, ReviewReplyGenerationInput $input): bool
    {
        if ($input->city === null || ! $this->containsExactTerm($reply, $input->city)) {
            return false;
        }

        $cityMentions = preg_match_all('/'.preg_quote($input->city, '/').'/iu', $reply);

        if ($cityMentions <= 1) {
            return false;
        }

        return ! (bool) data_get($input->localKeywordPlan, 'allow_city_mention', false);
    }

    /**
     * @param  array<int, string>  $reasons
     * @param  array<string, mixed>  $metadata
     */
    private function rewriteInstruction(ReviewReplyGenerationInput $input, array $reasons, array $metadata): string
    {
        $instructions = [
            'You previously generated a reply that failed quality checks. Rewrite from scratch.',
            'Write for the customer first and keep it concise, human, and natural.',
            'Use the exact review language and preserve all names with diacritics exactly.',
            'Do NOT produce a generic fallback. Ground every detail in the review text or safe aspects only.',
            'Preserve the reviewer sentiment — positive, negative, or mixed — exactly as expressed.',
        ];

        // Include review text summary for context
        $reviewText = $input->textUsedForReply ?: ($input->reviewText ?: '');
        if ($reviewText !== '') {
            $excerpt = mb_strlen($reviewText) > 300
                ? mb_substr($reviewText, 0, 300).'…'
                : $reviewText;
            $instructions[] = "Review text: {$excerpt}";
        }

        // Include safe allowed details
        $safeAllowed = array_values(array_unique(array_merge(
            $input->supportedPositiveDetails,
            $input->supportedNegativeDetails,
        )));
        if ($safeAllowed !== []) {
            $instructions[] = 'Allowed facts from review: '.implode(', ', array_slice($safeAllowed, 0, 5)).'.';
        }

        // Include safe aspects
        $safeAspects = $input->safeAspectLabels();
        if ($safeAspects !== []) {
            $instructions[] = 'Safe aspects you may mention: '.implode(', ', $safeAspects).'.';
        }

        if ($input->businessName !== null) {
            $instructions[] = "Mention {$input->businessName} naturally no more than once.";
        }

        if (in_array('language_mismatch', $reasons, true)) {
            $expectedLang = $input->language ?? $input->originalLanguage ?? 'the review language';
            $instructions[] = "Write ONLY in {$expectedLang}. Do not mix languages.";
        }

        if (in_array('forced_location', $reasons, true)) {
            $instructions[] = 'Do not force the city or local area into the reply unless the review clearly makes it natural.';
        }

        if (in_array('business_name_repeated', $reasons, true)) {
            $instructions[] = 'Do not repeat the business name; use we or our team naturally after the first mention.';
        }

        if (in_array('ignores_negative_complaint', $reasons, true)) {
            $negDetails = $input->supportedNegativeDetails;
            if ($negDetails !== []) {
                $instructions[] = 'You MUST acknowledge these improvement points: '.implode(', ', array_slice($negDetails, 0, 3)).'.';
            } else {
                $instructions[] = 'Acknowledge the customer\'s concerns genuinely. Do not ignore complaints.';
            }
        }

        if (in_array('missing_review_details', $reasons, true)) {
            $posDetails = $input->supportedPositiveDetails;
            if ($posDetails !== []) {
                $instructions[] = 'Reference these specific positive details: '.implode(', ', array_slice($posDetails, 0, 3)).'.';
            }
        }

        if (in_array('overexplains_rating_only', $reasons, true)) {
            $instructions[] = 'This is a rating-only review, so keep the reply short and do not invent visit details.';
        }

        if (in_array('invented_topic', $reasons, true)) {
            $inventedTerms = array_values(array_unique((array) ($metadata['unsupported_terms'] ?? [])));
            if ($inventedTerms !== []) {
                $instructions[] = 'STRICTLY REMOVE these invented/ungrounded topics: '.implode(', ', $inventedTerms).'.';
            }
            $instructions[] = 'Only mention topics explicitly present in the review text or safe aspects. If a topic caused rejection, replace it with a grounded alternative.';
        }

        if (in_array('unsupported_topics', $reasons, true) && ! in_array('invented_topic', $reasons, true)) {
            $unsupportedTerms = array_values(array_unique((array) ($metadata['unsupported_terms'] ?? [])));
            if ($unsupportedTerms !== []) {
                $instructions[] = 'Do not mention: '.implode(', ', $unsupportedTerms).'.';
            }
            $instructions[] = 'Use only facts explicitly present in the review text or safe aspects.';
        }

        if (in_array('generic_stale_template', $reasons, true) || in_array('repetitive_template', $reasons, true)) {
            $instructions[] = 'This was rejected as repetitive/generic template. Completely vary your opening, middle, and closing. Use specific details from the review text. Do not use generic closings like "we hope to welcome you back soon."';
        }

        if (in_array('negative_generic_reply', $reasons, true)) {
            $instructions[] = 'This review has complaints. Do not reply with a generic positive template. Acknowledge the specific concerns.';
        }

        if (in_array('unsafe_follow_up_claim', $reasons, true)) {
            $instructions[] = 'Do not promise investigation or follow-up; invite the customer to share more detail only in a safe way.';
        }

        if (in_array('unsafe_promotional_claim', $reasons, true) || in_array('keyword_stuffing', $reasons, true)) {
            $instructions[] = 'Remove exaggerated search-style claims, business-plus-city repetition, and any keyword-stuffed phrasing.';
        }

        if (in_array('contains_needs_approval', $reasons, true)) {
            $instructions[] = 'Never mention internal workflow phrases such as Needs approval.';
        }

        if (in_array('asks_for_review_change', $reasons, true) || in_array('offers_compensation', $reasons, true)) {
            $instructions[] = 'Do not ask for review changes or offer incentives, discounts, refunds, or compensation.';
        }

        if (in_array('positive_review_apology', $reasons, true)) {
            $instructions[] = 'This is a positive or neutral review. Do not apologize. Keep the reply appreciative.';
        }

        if (in_array('rating_only_invented_details', $reasons, true)) {
            $instructions[] = 'This is a rating-only review. Do not mention any visit details, experiences, or items. Keep it minimal.';
        }

        if (in_array('unexpected_script_characters', $reasons, true)) {
            $instructions[] = 'Use only Latin-script characters appropriate for the reply language. Remove any non-Latin characters.';
        }

        if (in_array('broken_diacritics', $reasons, true)) {
            $instructions[] = 'Fix all diacritics. Use proper accented characters, not ASCII replacements.';
        }

        return implode(' ', array_values(array_unique($instructions)));
    }

    /**
     * Reject Latin-script-language replies that contain unexpected non-Latin scripts.
     * This catches AI corruption like Georgian chars mixed into Romanian text.
     * Valid Romanian diacritics pass through.
     */
    private function hasUnexpectedScript(string $reply, ?string $expectedLanguage): bool
    {
        $latinLanguages = ['ro', 'en', 'es', 'fr', 'it', 'pt', 'tr', 'de'];

        if ($expectedLanguage === null || ! in_array($expectedLanguage, $latinLanguages, true)) {
            return false;
        }

        // Robust whitelist: for Latin-script reply languages, reject any
        // letter that is not Latin script. Catches Armenian, Georgian,
        // Cyrillic, Arabic, Hebrew, CJK, Greek, Devanagari, Thai, and any
        // other non-Latin script — including scripts not manually listed.
        if (preg_match_all('/\p{L}/u', $reply, $matches) && $matches[0] !== []) {
            foreach ($matches[0] as $letter) {
                if (preg_match('/\p{Latin}/u', $letter) !== 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Style audit: reply overuses "share with the team" on positive or rating-only reviews.
     * Non-blocking warning only.
     */
    private function overusesShareWithTeam(string $normalizedReply, ReviewReplyGenerationInput $input): bool
    {
        if (! str_contains($normalizedReply, 'share') || ! str_contains($normalizedReply, 'team')) {
            return false;
        }

        if ($input->isRatingOnly && ($input->rating ?? 0) >= 3) {
            return true;
        }

        if (str_starts_with($input->reviewMode, 'positive_written') || ($input->reviewMode === 'mixed_written' && ($input->rating ?? 0) >= 4)) {
            return true;
        }

        return false;
    }

    /**
     * Style audit: rating-only reply is too verbose.
     * Non-blocking warning only.
     */
    private function ratingOnlyReplyTooLong(string $reply): bool
    {
        $wordCount = count(preg_split('/\s+/u', trim($reply), -1, PREG_SPLIT_NO_EMPTY));

        return $wordCount > 25;
    }

    /**
     * Style audit: third-party/hearsay review uses first-person-experience language.
     * Non-blocking warning only.
     */
    private function thirdPartyAssumesPersonalExperience(string $normalizedReply, ReviewReplyGenerationInput $input): bool
    {
        $reviewText = Str::lower($input->textUsedForReply ?: $input->reviewText ?: '');

        $thirdPartySignals = ['my wife', 'my husband', 'my friend', 'my cousin', 'my daughter', 'my son', 'i saw', 'i witnessed', 'i heard', 'someone'];
        $isThirdParty = false;
        foreach ($thirdPartySignals as $signal) {
            if (str_contains($reviewText, $signal)) {
                $isThirdParty = true;
                break;
            }
        }

        if (! $isThirdParty) {
            return false;
        }

        $personalPhrases = ['your experience', 'your visit', 'you enjoyed', 'you had', 'your anniversary', 'your celebration', 'your special'];
        foreach ($personalPhrases as $phrase) {
            if (str_contains($normalizedReply, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Style audit: rich positive review receives a generic short closing.
     * Non-blocking warning only.
     */
    private function genericClosingForRichPositiveReview(string $normalizedReply, ReviewReplyGenerationInput $input): bool
    {
        if ($input->isRatingOnly || ! str_starts_with($input->reviewMode, 'positive_written')) {
            return false;
        }

        $reviewText = $input->textUsedForReply ?: $input->reviewText ?: '';
        if (mb_strlen($reviewText) < 120) {
            return false;
        }

        $wordCount = count(preg_split('/\s+/u', trim($normalizedReply), -1, PREG_SPLIT_NO_EMPTY));
        if ($wordCount <= 12 && preg_match('/\b(thank you|thanks)\b.*\b(welcome|appreciate|feedback)\b/ui', $normalizedReply)) {
            return true;
        }

        return false;
    }

    /**
     * Style audit: rating-only reply matches a common generic template pattern.
     * Detects patterns like "Thank you for the N-star rating, Name! We truly appreciate your support!"
     * Non-blocking warning only.
     */
    private function genericRatingOnlyTemplate(string $normalizedReply): bool
    {
        $patterns = [
            '/thank (you|you so much) for the \d-?star rating.*we (truly )?appreciate (your support|it)/ui',
            '/thanks for the \d-?star rating.*we (truly )?appreciate (your support|it)/ui',
            '/thank (you|you so much) for the wonderful \d-?star rating.*we (truly )?appreciate/ui',
            '/va mulțumim pentru (ratingul|aprecierea|evaluarea) de 5 stele.*va mai așteptăm cu drag/ui',
            '/va mulțumim pentru (ratingul|aprecierea|evaluarea) de 5 stele.*ne bucurăm de susținerea/ui',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalizedReply) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Simple phrase detection for audit warnings. Non-blocking only.
     */
    private function overusesPhrase(string $normalizedReply, string $phrase): bool
    {
        return str_contains($normalizedReply, mb_strtolower($phrase));
    }
}
