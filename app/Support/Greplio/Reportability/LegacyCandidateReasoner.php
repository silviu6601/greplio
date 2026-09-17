<?php

namespace App\Support\Greplio\Reportability;

/**
 * Step 27A.1 — why a current production reportability candidate is rejected by
 * the calibrated engine.
 *
 * Purely deterministic and read-only: it classifies the pattern behind each
 * current candidate (rating-only, positive-review keyword hit, weak heuristic
 * signal, deterministic keyword hit, ordinary experience complaint) so the
 * forensic artifact explains every one of the 24 disagreements by name.
 */
class LegacyCandidateReasoner
{
    /**
     * @param  array<string, mixed>  $entry
     * @return array{code: string, explanation: string}
     */
    public static function explain(array $entry): array
    {
        $current = (array) ($entry['current'] ?? []);
        $hasText = (bool) ($entry['has_text'] ?? false);
        $rating = (int) ($entry['rating'] ?? 0);
        $suggested = (string) ($current['suggested_category'] ?? $current['category'] ?? '');

        if (! $hasText) {
            return [
                'code' => 'rating_only_no_written_text',
                'explanation' => 'The review has a rating and no written text, so the supplied content itself provides no policy basis. A star rating is not a Google policy violation.',
            ];
        }

        if ($rating >= 4) {
            return [
                'code' => 'positive_review_keyword_false_positive',
                'explanation' => 'A positive review that merely mentions a keyword (for example a credit-card surcharge) was surfaced as a category signal. The text contains no policy violation, and personal-information rules only cover private details of an identifiable person.',
            ];
        }

        if (($current['category_gate_rejected'] ?? false) === true) {
            return [
                'code' => 'weak_heuristic_signal_rejected_by_the_category_gate',
                'explanation' => 'The analyzer proposed "'.($suggested !== '' ? $suggested : 'a category').'" but the evidence gate found no matching evidence, so the case was already known to be unsupported. The text is a normal customer experience complaint.',
            ];
        }

        if (($current['analysis_source'] ?? null) === 'deterministic_fallback') {
            return [
                'code' => 'deterministic_keyword_signal_without_policy_basis',
                'explanation' => 'A keyword rule (for example repeated generic text or a policy-related word) produced the signal. Keyword overlap is not a Google policy violation and vNext maps the text to no official category.',
            ];
        }

        return [
            'code' => 'ordinary_customer_experience_complaint',
            'explanation' => 'The review describes a disappointing experience with the business (service, staff conduct, seating or price rules). That is customer feedback to recover from, not a reviewer content-policy violation.',
        ];
    }
}
