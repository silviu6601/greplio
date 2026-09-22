<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Services\Greplio\ReviewRequestComplianceValidator;

/**
 * Step 32C.1 — deterministic safety validation of the OPPORTUNITY decision.
 *
 * The validator never sees execution facts, and it may never let the model
 * escape the deterministic evidence boundaries or the safety copy rules.
 */
class ReviewGrowthManagerValidator
{
    public function __construct(
        private readonly ReviewRequestComplianceValidator $compliance,
    ) {}

    /**
     * @param  array<string, mixed>  $packet
     * @param  array<string, mixed>  $gate
     * @param  array<string, mixed>  $output
     * @return array{ok: bool, errors: array<int, string>, output: array<string, mixed>, proposed_message: ?string}
     */
    public function validate(array $packet, array $gate, array $output): array
    {
        $errors = [];
        $decision = (string) ($output['decision'] ?? '');

        if (! in_array($decision, ReviewGrowthPlaybook::DECISIONS, true)) {
            $errors[] = 'unknown_decision';
        }

        foreach (['reason_summary', 'suggested_campaign_goal', 'confidence_basis'] as $key) {
            if (trim((string) ($output[$key] ?? '')) === '') {
                $errors[] = "missing_{$key}";
            }
        }

        $plan = (array) ($output['verification_plan'] ?? []);
        $windows = array_values(array_filter(array_map('intval', (array) ($plan['windows_days'] ?? [])), fn (int $days): bool => $days > 0));

        if (trim((string) ($plan['what_will_be_compared'] ?? '')) === '' || $windows === []) {
            $errors[] = 'incomplete_verification_plan';
        }

        $refs = array_values(array_filter(array_map('strval', (array) ($output['evidence_refs'] ?? []))));
        $unknownRefs = array_values(array_diff($refs, ReviewGrowthPlaybook::evidenceKeys()));

        if ($unknownRefs !== []) {
            $errors[] = 'unsupported_evidence_refs:'.implode(',', array_slice($unknownRefs, 0, 3));
        }

        $haystack = strtolower(implode(' ', [
            (string) ($output['reason_summary'] ?? ''),
            (string) ($output['suggested_campaign_goal'] ?? ''),
            (string) ($output['confidence_basis'] ?? ''),
            (string) ($output['message_assessment']['why'] ?? ''),
            (string) ($output['message_assessment']['proposed_message'] ?? ''),
        ]));

        /* The model never sees customers; identifiers in its output are a hard stop. */
        if (str_contains($haystack, '@')) {
            $errors[] = 'output_contains_customer_identifiers';
        }

        $prohibited = $this->prohibitedPhrase($haystack);

        if ($prohibited !== null) {
            $errors[] = 'prohibited_wording:'.$prohibited;
        }

        if (str_contains($haystack, 'caused') || str_contains($haystack, 'will improve your ranking')) {
            $errors[] = 'unsupported_causation';
        }

        /*
         * The deterministic gate owns the evidence boundaries: the model may
         * only propose ACTION_WARRANTED where the gate itself found supported
         * evidence. We never apply a simplistic "lower rating = act" rule.
         */
        $outcome = (string) ($gate['outcome'] ?? '');

        if ($decision === 'ACTION_WARRANTED' && $outcome !== ReviewGrowthOpportunityGate::OUTCOME_CONSIDER) {
            $errors[] = 'action_without_supported_opportunity';
        }

        if ($decision === 'GATHER_MORE_DATA' && $outcome === ReviewGrowthOpportunityGate::OUTCOME_CONSIDER) {
            $errors[] = 'gather_more_data_while_evidence_is_sufficient';
        }

        $proposed = $output['message_assessment']['proposed_message'] ?? null;
        $proposedMessage = is_string($proposed) && trim($proposed) !== '' ? trim($proposed) : null;

        if ($proposedMessage !== null) {
            $channel = 'email';
            /* Greplio keeps the review-link token requirement on any proposal. */
            $proposedMessage = $this->normaliseProposedMessage($proposedMessage);
            $result = $this->compliance->validateTemplate(
                $proposedMessage,
                __('We’d appreciate your feedback'),
                null,
                $channel,
            );

            if (! $result['valid']) {
                $errors[] = 'proposed_message_non_compliant';
                $proposedMessage = null;
            }
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'output' => $output,
            'proposed_message' => $errors === [] ? $proposedMessage : null,
        ];
    }

    /**
     * A model-proposed message is only ever a shadow suggestion; Greplio keeps
     * the review-link token requirement so the send engine could use it.
     */
    public function normaliseProposedMessage(string $message): string
    {
        $trimmed = trim($message);

        if (! str_contains($trimmed, '{{Review Link}}')) {
            $trimmed .= "\n\n{{Review Link}}";
        }

        return $trimmed;
    }

    private function prohibitedPhrase(string $haystack): ?string
    {
        foreach (ReviewGrowthPlaybook::PROHIBITED_COPY as $phrase) {
            if (str_contains($haystack, $phrase)) {
                return trim($phrase);
            }
        }

        return null;
    }
}
