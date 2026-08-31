<?php

namespace App\Services\Greplio;

/**
 * Step 5B — deterministic claim validation for the NBA executive
 * explanation.
 *
 * Provider success does not mean accepted explanation. This validator
 * rejects output that changes the deterministic winner, promotes the
 * runner-up, invents ROI/revenue/guarantees, overstates a policy
 * classification, invents Greplio execution, leaks review PII, or asks the
 * user to perform an unrelated action.
 */
class GreplioNextBestActionExplanationValidator
{
    public const MAX_PRIORITY_SUMMARY_LENGTH = 400;

    public const MAX_WHY_NOW_LENGTH = 400;

    public const MAX_ALREADY_DID_LENGTH = 300;

    public const MAX_AFTER_LENGTH = 300;

    public const MAX_CAVEAT_LENGTH = 240;

    private const FORBIDDEN_PATTERNS = [
        '/\brevenue\b/i',
        '/return on investment|\broi\b/i',
        '/will (make|generate|earn) \$/i',
        '/\$\s?[\d,]+(k|m| thousand| million)?/i',
        '/\bguarantee(d|s)?\b/i',
        '/will (improve|boost|raise) your (ranking|visibility|position)/i',
        '/violates google policy|definitely violates|policy violation confirmed/i',
        '/most important (thing|action) is (to )?(connect|publish|post|change|fix)/i',
        '/connecting google is more important/i',
        '/the post is more important than the review/i',
        '/visibility is more important than the review/i',
        '/greplio (published|posted|sent|submitted) (the|a|this)/i',
        '/send review requests|request (more )?reviews/i',
        '/buy |boost with ads|advertise/i',
        '/[\w.+-]+@[\w-]+\.[\w.]+/i',
        '/\+?\d[\d\s().-]{8,}\d/i',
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
            'priority_summary' => self::MAX_PRIORITY_SUMMARY_LENGTH,
            'why_now' => self::MAX_WHY_NOW_LENGTH,
            'greplio_already_did' => self::MAX_ALREADY_DID_LENGTH,
            'after_you_act' => self::MAX_AFTER_LENGTH,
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
            (string) $output['priority_summary'],
            (string) $output['why_now'],
            (string) $output['greplio_already_did'],
            (string) $output['after_you_act'],
            isset($output['caveat']) ? (string) $output['caveat'] : null,
        ], fn (mixed $value): bool => is_string($value))));

        foreach (self::FORBIDDEN_PATTERNS as $pattern) {
            if (preg_match($pattern, $combined) === 1) {
                $errors[] = 'forbidden_phrase';

                break;
            }
        }

        if ($errors === [] && $this->winnerIsReviewDecision($evidence) && preg_match('/may involve|needs your decision|needs a human decision|human judgment/i', $combined) !== 1) {
            $errors[] = 'review_decision_wording_missing';
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'output' => $output];
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    private function winnerIsReviewDecision(array $evidence): bool
    {
        return ($evidence['winner']['action_type'] ?? null) === 'review_human_decision';
    }
}
