<?php

namespace App\Services\Greplio\Reportability;

use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityVerdict;

/**
 * Step 27A — normalized reportability intelligence answer.
 *
 * The model never decides with a numeric score: it returns an evidence verdict,
 * a bounded policy category, a plain-language reason and the next step. Every
 * field is normalized here so a malformed answer cannot leak into the shadow
 * store.
 */
final class ReportabilityIntelligenceResult
{
    /**
     * @param  array<int, string>  $evidenceFromReview
     * @param  array<int, string>  $missingEvidence
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly string $verdict,
        public readonly ?string $policyCategory,
        public readonly string $plainReason,
        public readonly array $evidenceFromReview,
        public readonly array $missingEvidence,
        public readonly string $recommendedAction,
        public readonly string $customerGuidance,
        public readonly bool $sensitive,
        public readonly bool $contractValid,
        public readonly ?string $failureReason = null,
        public readonly array $meta = [],
    ) {}

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $meta
     */
    public static function fromStructured(array $parsed, array $meta = []): self
    {
        $verdict = ReportabilityVerdict::normalize($parsed['reportability'] ?? null);
        $action = ReportabilityAction::normalize($parsed['recommended_action'] ?? null);
        $category = $parsed['policy_category'] ?? null;
        $category = is_string($category) && $category !== '' ? $category : null;

        /*
         * Conservative pairing: never recommend an actual report when the
         * verdict does not carry a credible case, and never leave a strong case
         * as "do not report".
         */
        $expected = ReportabilityAction::forVerdict($verdict);

        if ($verdict === ReportabilityVerdict::NOT_REPORTABLE || $verdict === ReportabilityVerdict::NOT_ENOUGH_EVIDENCE) {
            $action = $expected;
            $category = null;
        } elseif ($verdict === ReportabilityVerdict::POSSIBLE_CASE && $action === ReportabilityAction::REPORT) {
            $action = ReportabilityAction::REVIEW_EVIDENCE;
        } elseif ($verdict === ReportabilityVerdict::STRONG_CASE && $action === ReportabilityAction::DO_NOT_REPORT) {
            $action = ReportabilityAction::REVIEW_EVIDENCE;
        }

        return new self(
            verdict: $verdict,
            policyCategory: $category,
            plainReason: self::text($parsed['plain_reason'] ?? null, __('No policy reason was identified in the review text.')),
            evidenceFromReview: self::list($parsed['evidence_from_review'] ?? [], 3),
            missingEvidence: self::list($parsed['missing_evidence'] ?? [], 2),
            recommendedAction: $action,
            customerGuidance: self::text($parsed['customer_guidance'] ?? null, __('Treat this as ordinary customer feedback: reply and recover rather than report.')),
            sensitive: (bool) ($parsed['sensitive'] ?? false),
            contractValid: true,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failed(string $reason, array $meta = []): self
    {
        return new self(
            verdict: ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
            policyCategory: null,
            plainReason: __('Greplio could not complete a policy assessment for this review.'),
            evidenceFromReview: [],
            missingEvidence: [],
            recommendedAction: ReportabilityAction::DO_NOT_REPORT,
            customerGuidance: __('Reply to the customer; no reporting decision is needed from this assessment.'),
            sensitive: false,
            contractValid: false,
            failureReason: $reason,
            meta: $meta,
        );
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private static function list(mixed $values, int $max): array
    {
        if (! is_array($values)) {
            return [];
        }

        $out = [];

        foreach ($values as $value) {
            $text = trim((string) $value);

            if ($text === '') {
                continue;
            }

            $out[] = mb_substr($text, 0, 240);

            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    private static function text(mixed $value, string $fallback): string
    {
        $text = trim((string) $value);

        return $text === '' ? $fallback : mb_substr($text, 0, 600);
    }
}
