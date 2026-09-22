<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Services\Greplio\ReviewRequestComplianceValidator;

/**
 * Step 32C — deterministic safety validation of the Review Growth Manager
 * output. Nothing the model says is trusted on its own.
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
        $audience = (array) $packet['audience'];
        $eligible = (int) $audience['eligible_email'] + (int) $audience['eligible_sms'];

        $decision = (string) ($output['decision'] ?? '');

        if (! in_array($decision, ReviewGrowthPlaybook::DECISIONS, true)) {
            $errors[] = 'unknown_decision';
        }

        foreach (['reason_summary', 'suggested_campaign_goal', 'confidence_basis'] as $key) {
            if (trim((string) ($output[$key] ?? '')) === '') {
                $errors[] = "missing_{$key}";
            }
        }

        /*
         * Greplio owns the customer-facing sentence for outcomes that need no
         * customer action (MONITOR / GATHER_MORE_DATA), so the model may leave
         * it empty there; it is required when the customer must act.
         */
        if (in_array($decision, ['PREPARE_REVIEW_CAMPAIGN', 'NEED_CUSTOMERS'], true)
            && trim((string) ($output['customer_message'] ?? '')) === '') {
            $errors[] = 'missing_customer_message';
        }

        $channel = (string) ($output['recommended_channel'] ?? '');

        if (! in_array($channel, ReviewGrowthPlaybook::CHANNELS, true)) {
            $errors[] = 'unsupported_channel';
        }

        if ($channel === 'email' && (int) $audience['eligible_email'] === 0) {
            $errors[] = 'channel_without_eligible_customers';
        }

        if ($channel === 'sms' && (int) $audience['eligible_sms'] === 0) {
            $errors[] = 'channel_without_eligible_customers';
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

        /* The manager may never select or address individual customers. */
        $haystack = strtolower(implode(' ', [
            (string) ($output['reason_summary'] ?? ''),
            (string) ($output['customer_message'] ?? ''),
            (string) ($output['suggested_campaign_goal'] ?? ''),
            (string) ($output['confidence_basis'] ?? ''),
            (string) ($output['message_assessment']['why'] ?? ''),
            (string) ($output['message_assessment']['proposed_message'] ?? ''),
        ]));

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

        /* Decision must be justified by the evidence gate. */
        $outcome = (string) ($gate['outcome'] ?? '');

        if ($decision === 'PREPARE_REVIEW_CAMPAIGN' && $outcome !== ReviewGrowthOpportunityGate::OUTCOME_CONSIDER) {
            $errors[] = 'prepare_without_supported_opportunity';
        }

        if ($decision === 'PREPARE_REVIEW_CAMPAIGN' && $eligible === 0) {
            $errors[] = 'prepare_without_eligible_customers';
        }

        if ($decision === 'NEED_CUSTOMERS' && $eligible > 0) {
            $errors[] = 'need_customers_while_customers_exist';
        }

        /* With a workflow blocker, monitoring is the only allowed answer. */
        if (($gate['outcome'] ?? null) === ReviewGrowthOpportunityGate::OUTCOME_MONITOR_BLOCKED
            && $decision !== 'MONITOR') {
            $errors[] = 'decision_ignored_workflow_blocker';
        }

        /* Any proposed message must pass the production compliance validator. */
        $proposed = $output['message_assessment']['proposed_message'] ?? null;
        $proposedMessage = is_string($proposed) && trim($proposed) !== '' ? trim($proposed) : null;

        if ($proposedMessage !== null && in_array($decision, ['PREPARE_REVIEW_CAMPAIGN', 'MONITOR', 'NEED_CUSTOMERS'], true)) {
            $channelForValidation = $channel === 'sms' ? 'sms' : 'email';
            /* Greplio keeps the review-link token requirement on any proposal. */
            $proposedMessage = $this->normaliseProposedMessage($proposedMessage);
            $result = $this->compliance->validateTemplate(
                $proposedMessage,
                $channelForValidation === 'email' ? __('We’d appreciate your feedback') : null,
                null,
                $channelForValidation,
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
     * A model-proposed message is only ever a *shadow suggestion*; Greplio keeps
     * the review link token requirement so the existing send engine can use it.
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
