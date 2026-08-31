<?php

namespace App\Services\Greplio\LocalVisibility;

/**
 * Step 4B.2 — deterministic claim validation for the bounded AI visibility
 * explanation.
 *
 * Provider success does not mean accepted analysis. This validator rejects
 * output that changes the deterministic decision, invents facts, claims
 * ranking causation, promises ranking improvement, recommends keyword
 * stuffing, recommends unsupported service/category changes, ignores the
 * strong-vs-weak dual-origin truth, or recommends work that duplicates
 * existing prepared content.
 */
class LocalVisibilityManagerAnalysisValidator
{
    public const MAX_SUMMARY_LENGTH = 500;

    public const MAX_WHY_LENGTH = 500;

    public const MAX_RECOMMENDATION_LENGTH = 500;

    public const MAX_NEXT_STEP_LENGTH = 300;

    public const MAX_CAVEAT_LENGTH = 240;

    /**
     * Conservative phrase guards. These are product heuristics, not a
     * natural-language classifier.
     */
    private const FORBIDDEN_PATTERNS = [
        '/\bbecause\b/i',
        '/\boutrank(s|ed|ing)?\b/i',
        '/\branks? above\b/i',
        '/\bbeats? you\b/i',
        '/caused your/i',
        '/caused the (rank|decline|drop)/i',
        '/google favors/i',
        '/google prefers/i',
        '/algorithm/i',
        '/will move you/i',
        '/will (boost|improve|raise) your (rank|position|visibility)/i',
        '/\bdefinitely\b/i',
        '/put [\x27"]/i',
        '/everywhere/i',
        '/keyword stuffing/i',
        '/link building/i',
        '/citation campaign/i',
        '/paid ads?\b/i',
        '/website redesign/i',
        '/change your (google )?category/i',
        '/city-wide/i',
        '/dominates/i',
        '/your visibility is bad/i',
        '/100%/i',
        '/get \d+ reviews?\b/i',
        '/more reviews will/i',
    ];

    /**
     * @param  array<string, mixed>  $evidence
     * @param  array<string, mixed>  $output
     * @return array{ok: bool, errors: array<int, string>, output: array<string, mixed>}
     */
    public function validate(array $evidence, array $output): array
    {
        $errors = [];

        foreach ([
            'summary' => self::MAX_SUMMARY_LENGTH,
            'why_it_matters' => self::MAX_WHY_LENGTH,
            'recommendation' => self::MAX_RECOMMENDATION_LENGTH,
            'greplio_next_step' => self::MAX_NEXT_STEP_LENGTH,
        ] as $field => $maxLength) {
            $value = $output[$field] ?? null;
            if (! is_string($value) || blank(trim($value))) {
                $errors[] = "missing_{$field}";

                continue;
            }

            if (mb_strlen($value) > $maxLength) {
                $errors[] = "too_long_{$field}";
            }
        }

        if (isset($output['caveat']) && ! is_string($output['caveat'])) {
            $errors[] = 'caveat_not_string';
        } elseif (isset($output['caveat']) && mb_strlen((string) $output['caveat']) > self::MAX_CAVEAT_LENGTH) {
            $errors[] = 'too_long_caveat';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'output' => $output];
        }

        $combined = mb_strtolower(implode(' ', array_filter([
            (string) $output['summary'],
            (string) $output['why_it_matters'],
            (string) $output['recommendation'],
            (string) $output['greplio_next_step'],
            isset($output['caveat']) ? (string) $output['caveat'] : null,
        ], fn (mixed $value): bool => is_string($value))));

        foreach (self::FORBIDDEN_PATTERNS as $pattern) {
            if (preg_match($pattern, $combined) === 1) {
                $errors[] = 'forbidden_phrase';

                break;
            }
        }

        if ($errors === []
            && preg_match('/\bguarantee/i', $combined) === 1
            && ! str_contains($combined, 'does not guarantee')
            && ! str_contains($combined, 'no guarantee')) {
            $errors[] = 'ranking_guarantee';
        }

        if ($errors === []) {
            $errors = array_merge($errors, $this->inventedPositionErrors($evidence, $combined));
        }

        if ($errors === []) {
            $errors = array_merge($errors, $this->inventedMetricErrors($evidence, $combined));
        }

        if ($errors === []) {
            $errors = array_merge($errors, $this->quotedQueryErrors($evidence, $combined));
        }

        if ($errors === []) {
            $errors = array_merge($errors, $this->ratingExaggerationErrors($evidence, $combined));
        }

        if ($errors === [] && $this->requiresDualOriginTruth($evidence)) {
            $nearSignal = preg_match('/\bnear\b|venue|close to/i', $combined) === 1
                || ($evidence['near_position'] !== null && str_contains($combined, '#'.(int) $evidence['near_position']));
            $marketSignal = preg_match('/\bmarket\b|broader/i', $combined) === 1
                || ($evidence['market_position'] !== null && str_contains($combined, '#'.(int) $evidence['market_position']));

            if (! $nearSignal || ! $marketSignal) {
                $errors[] = 'missing_dual_origin_truth';
            }
        }

        if ($errors === [] && $this->reviewVolumeIsNotTheGap($evidence)) {
            if (preg_match('/competitors? have more reviews|they have more reviews|get more reviews|more reviews than/i', $combined) === 1) {
                $errors[] = 'review_gap_contradicts_evidence';
            }
        }

        if ($errors === [] && ($evidence['cross_manager_facts']['content_manager_prepared_post'] ?? false) === true) {
            if (preg_match('/prepare (another|new|additional)|generate (another|new|additional)|create another/i', $combined) === 1) {
                $errors[] = 'duplicate_content_recommendation';
            }
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'output' => $output];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array<int, string>
     */
    private function inventedPositionErrors(array $evidence, string $combined): array
    {
        if (preg_match_all('/#(\d{1,3})/', $combined, $matches) === false) {
            return [];
        }

        $allowed = array_values(array_filter([
            $evidence['near_position'] ?? null,
            $evidence['market_position'] ?? null,
            $evidence['previous_market_position'] ?? null,
        ], fn (mixed $value): bool => $value !== null));

        foreach ($matches[1] as $position) {
            if (! in_array((int) $position, $allowed, true)) {
                return ['invented_position'];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array<int, string>
     */
    private function inventedMetricErrors(array $evidence, string $combined): array
    {
        $allowedReviews = [$evidence['our_public_metrics']['our_review_count'] ?? null];
        $allowedRatings = [$evidence['our_public_metrics']['our_rating'] ?? null];

        foreach ((array) ($evidence['relevant_competitors'] ?? []) as $competitor) {
            $allowedReviews[] = $competitor['review_count'] ?? null;
            $allowedRatings[] = $competitor['rating'] ?? null;
        }

        $allowedReviews = array_values(array_filter($allowedReviews, fn (mixed $value): bool => $value !== null));
        $allowedRatings = array_values(array_filter($allowedRatings, fn (mixed $value): bool => $value !== null));

        if (preg_match_all('/(\d{1,3}(?:,\d{3})*)\s+reviews?/i', $combined, $reviewMatches) !== false) {
            foreach ($reviewMatches[1] as $raw) {
                $number = (int) str_replace(',', '', $raw);
                if (! in_array($number, $allowedReviews, true)) {
                    return ['invented_review_count'];
                }
            }
        }

        if (preg_match_all('/(\d\.\d)\s*(?:stars?|rating)/i', $combined, $ratingMatches) !== false) {
            foreach ($ratingMatches[1] as $raw) {
                if (! in_array((float) $raw, $allowedRatings, true)) {
                    return ['invented_rating'];
                }
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array<int, string>
     */
    private function quotedQueryErrors(array $evidence, string $combined): array
    {
        $allowed = array_values(array_filter([
            $evidence['priority_query'] ?? null,
            ...(array) ($evidence['strong_comparison_queries'] ?? []),
        ], fn (mixed $value): bool => is_string($value) && filled($value)));

        if ($allowed === [] || preg_match_all('/[\'"]{1}([^\'"]{3,80})[\'"]{1}/', $combined, $matches) === false) {
            return [];
        }

        foreach ($matches[1] as $quoted) {
            $normalized = mb_strtolower(trim($quoted));
            $known = collect($allowed)
                ->map(fn (string $query): string => mb_strtolower($query))
                ->contains(fn (string $query): bool => str_contains($normalized, $query) || str_contains($query, $normalized));

            if (! $known) {
                return ['invented_priority_query'];
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array<int, string>
     */
    private function ratingExaggerationErrors(array $evidence, string $combined): array
    {
        $hasSignificantRating = false;

        foreach ((array) ($evidence['controllable_differences'] ?? []) as $difference) {
            if (($difference['type'] ?? null) === 'rating_difference' && ($difference['significant'] ?? false) === true) {
                $hasSignificantRating = true;

                break;
            }
        }

        if (! $hasSignificantRating && preg_match('/much (worse|lower)|significantly worse rating/i', $combined) === 1) {
            return ['rating_difference_exaggerated'];
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    private function requiresDualOriginTruth(array $evidence): bool
    {
        return ($evidence['priority_reason_code'] ?? null) === LocalVisibilityManagerDecisionService::REASON_STRONG_NEAR_WEAK_MARKET;
    }

    /**
     * True when our stored review count is not lower than every relevant
     * competitor — in that case any "get more reviews" advice is
     * contradicted by the evidence.
     *
     * @param  array<string, mixed>  $evidence
     */
    private function reviewVolumeIsNotTheGap(array $evidence): bool
    {
        $ours = $evidence['our_review_count'] ?? null;
        if (! is_numeric($ours)) {
            return false;
        }

        $competitors = is_array($evidence['relevant_competitors'] ?? null)
            ? $evidence['relevant_competitors']
            : [];

        foreach ($competitors as $competitor) {
            if (is_numeric($competitor['review_count'] ?? null) && (int) $competitor['review_count'] > (int) $ours) {
                return false;
            }
        }

        return true;
    }
}
