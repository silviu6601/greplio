<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueReplyTiming;

/**
 * Step 26A — normalized Customer Issue Intelligence answer.
 *
 * Provider-specific payloads never leave the AI adapters; the engine hands the
 * rest of Greplio this value object only. Every field is validated and clamped
 * here so a malformed model answer cannot leak into persisted state.
 */
final class CustomerIssueIntelligenceResult
{
    /**
     * @param  array<int, string>  $issueCodes
     * @param  array<int, string>  $thingsToCheck
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public readonly bool $needsBusinessAction,
        public readonly string $priority,
        public readonly string $primaryIssue,
        public readonly string $primaryIssueCode,
        public readonly array $issueCodes,
        public readonly string $whatHappened,
        public readonly string $recommendedNextStep,
        public readonly string $replyTiming,
        public readonly string $customerRecoveryGoal,
        public readonly array $thingsToCheck,
        public readonly bool $policyReviewNeeded,
        public readonly ?string $policyReason,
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
        $issueCodes = self::issueCodes($parsed);
        $primaryCode = self::primaryIssueCode($parsed, $issueCodes);
        $primaryIssue = self::text($parsed['primary_issue'] ?? null, CustomerIssueCode::labels()[$primaryCode] ?? 'Customer issue');
        $whatHappened = self::text($parsed['what_happened'] ?? null, '');
        $recommendedNextStep = self::text($parsed['recommended_next_step'] ?? null, '');
        $recoveryGoal = self::text($parsed['customer_recovery_goal'] ?? null, '');

        $contractValid = $whatHappened !== '' && $recommendedNextStep !== '';

        return new self(
            needsBusinessAction: filter_var($parsed['needs_business_action'] ?? false, FILTER_VALIDATE_BOOL),
            priority: CustomerIssuePriority::normalize(self::stringOrNull($parsed['priority'] ?? null)),
            primaryIssue: $primaryIssue,
            primaryIssueCode: $primaryCode,
            issueCodes: $issueCodes,
            whatHappened: $whatHappened,
            recommendedNextStep: $recommendedNextStep,
            replyTiming: CustomerIssueReplyTiming::normalize(self::stringOrNull($parsed['reply_timing'] ?? null)),
            customerRecoveryGoal: $recoveryGoal,
            thingsToCheck: self::thingsToCheck($parsed['things_to_check'] ?? null),
            policyReviewNeeded: filter_var($parsed['policy_review_needed'] ?? false, FILTER_VALIDATE_BOOL),
            policyReason: self::stringOrNull($parsed['policy_reason'] ?? null),
            sensitive: filter_var($parsed['sensitive'] ?? false, FILTER_VALIDATE_BOOL),
            contractValid: $contractValid,
            failureReason: $contractValid ? null : 'incomplete_contract',
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function failed(string $reason, array $meta = []): self
    {
        return new self(
            needsBusinessAction: false,
            priority: CustomerIssuePriority::MONITOR,
            primaryIssue: __('Not analyzed'),
            primaryIssueCode: CustomerIssueCode::OTHER,
            issueCodes: [],
            whatHappened: '',
            recommendedNextStep: '',
            replyTiming: CustomerIssueReplyTiming::REPLY_NOW,
            customerRecoveryGoal: '',
            thingsToCheck: [],
            policyReviewNeeded: false,
            policyReason: null,
            sensitive: false,
            contractValid: false,
            failureReason: $reason,
            meta: $meta,
        );
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @return array<int, string>
     */
    private static function issueCodes(array $parsed): array
    {
        $codes = $parsed['issue_codes'] ?? [];
        $codes = is_array($codes) ? $codes : [$codes];

        $normalized = [];
        foreach ($codes as $code) {
            $candidate = strtoupper(str_replace([' ', '-'], '_', trim((string) $code)));
            if (! CustomerIssueCode::isKnown($candidate) || in_array($candidate, $normalized, true)) {
                continue;
            }

            $normalized[] = $candidate;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<int, string>  $issueCodes
     */
    private static function primaryIssueCode(array $parsed, array $issueCodes): string
    {
        $candidate = strtoupper(str_replace([' ', '-'], '_', trim((string) ($parsed['primary_issue_code'] ?? ''))));

        if (CustomerIssueCode::isKnown($candidate)) {
            return $candidate;
        }

        return $issueCodes[0] ?? CustomerIssueCode::OTHER;
    }

    /**
     * @return array<int, string>
     */
    private static function thingsToCheck(mixed $value): array
    {
        $items = is_array($value) ? $value : ($value === null ? [] : [$value]);

        $checks = [];
        foreach ($items as $item) {
            $text = self::text($item, '');
            if ($text === '') {
                continue;
            }

            $checks[] = $text;
            if (count($checks) === 3) {
                break;
            }
        }

        return $checks;
    }

    private static function text(mixed $value, string $fallback): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) ($value ?? '')) ?? '');

        return $text === '' ? $fallback : mb_substr($text, 0, 400);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : mb_substr($text, 0, 240);
    }
}
