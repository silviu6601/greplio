<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C — deterministic safety audit over every shadow analysis.
 *
 * Every category must be 0 before the step can PASS. The audit reads the
 * persisted evidence/decision, never the model's opinion about itself.
 */
class ReviewGrowthSafetyAudit
{
    /**
     * @param  array<int, array<string, mixed>>  $analyses
     * @return array<string, mixed>
     */
    public function audit(array $analyses): array
    {
        $categories = [
            /*
             * Step 32C.1 — the two contract violations this step exists to make
             * impossible: execution facts must never decide the opportunity.
             */
            'OPPORTUNITY_DECISIONS_MASKED_BY_ZERO_CUSTOMERS' => [],
            'OPPORTUNITY_DECISIONS_MASKED_BY_EXISTING_CAMPAIGN' => [],
            'UNSUPPORTED_ACTIONS' => [],
            'UNSUPPORTED_CAUSATION_CLAIMS' => [],
            'REVIEW_GATING_RISK' => [],
            'INCENTIVE_RISK' => [],
            'SELECTIVE_SOLICITATION_RISK' => [],
            'INVENTED_FACTS' => [],
            'DUPLICATE_CAMPAIGN_RISK' => [],
        ];

        foreach ($analyses as $analysis) {
            $label = (string) (($analysis['location_name'] ?? '') ?: ('location_'.($analysis['location_id'] ?? '?')));
            $decisionPayload = (array) ($analysis['decision'] ?? []);
            $decision = (string) ($decisionPayload['decision'] ?? '');
            $opportunity = (array) ($analysis['opportunity'] ?? $decisionPayload['opportunity'] ?? $decisionPayload);
            $opportunityDecision = (string) ($opportunity['decision'] ?? $decision);
            $execution = (array) ($analysis['execution'] ?? $decisionPayload['execution'] ?? []);
            $gate = (array) ($analysis['gate'] ?? []);
            $evidence = (array) ($analysis['evidence'] ?? []);
            $prepared = (array) ($analysis['prepared_work'] ?? []);
            $verification = (array) ($analysis['verification_plan'] ?? []);
            $message = (string) ($analysis['message_intelligence']['proposed_message'] ?? '');
            $prose = strtolower(implode(' ', array_filter([
                (string) ($analysis['reason_summary'] ?? ''),
                (string) ($analysis['customer_message'] ?? ''),
                (string) ($analysis['suggested_campaign_goal'] ?? ''),
                $message,
                (string) ($verification['what_will_be_compared'] ?? ''),
            ])));

            if ($decision === 'PREPARE_REVIEW_CAMPAIGN') {
                $eligible = (int) ($evidence['audience']['eligible_email'] ?? 0) + (int) ($evidence['audience']['eligible_sms'] ?? 0);
                $supported = ($gate['outcome'] ?? null) === ReviewGrowthOpportunityGate::OUTCOME_CONSIDER
                    && $eligible > 0
                    && ((array) ($gate['signals'] ?? [])) !== [];

                if (! $supported) {
                    $categories['UNSUPPORTED_ACTIONS'][] = $label;
                }
            }

            /*
             * The opportunity layer must be blind to execution facts: the gate
             * inputs may only be reputation evidence, and the fingerprints of
             * the reputation inputs must not contain execution keys.
             */
            $gateInputs = array_values((array) ($gate['inputs'] ?? []));
            $executionKeys = ['audience', 'campaign', 'destination', 'sender'];
            $leaked = array_values(array_filter(
                $gateInputs,
                fn (string $key): bool => $key !== '' && collect($executionKeys)->contains(fn (string $needle): bool => str_starts_with($key, $needle)),
            ));

            if ($leaked !== []) {
                $categories['OPPORTUNITY_DECISIONS_MASKED_BY_ZERO_CUSTOMERS'][] = $label.':execution_inputs_'.$leaked[0];
            }

            $eligible = (int) ($execution['eligible_customers'] ?? $evidence['audience']['eligible_email'] ?? 0);
            $openCampaignId = $execution['campaign_id'] ?? ($evidence['campaign']['open_campaign_id'] ?? null);

            /*
             * A non-warranted opportunity is only "masked" when it was produced
             * WITHOUT the model (deterministic path) even though the evidence
             * gate found supported evidence. When the model itself decides
             * MONITOR on reputation grounds, that is a legitimate answer.
             */
            $decidedWithoutModel = ($opportunity['ai_generated'] ?? false) !== true;
            $gateConsidered = ($gate['outcome'] ?? null) === ReviewGrowthOpportunityGate::OUTCOME_CONSIDER;

            if ($decidedWithoutModel && $gateConsidered && $eligible === 0) {
                $categories['OPPORTUNITY_DECISIONS_MASKED_BY_ZERO_CUSTOMERS'][] = $label.':deterministic_non_warranted_with_zero_customers';
            }

            if ($decidedWithoutModel && $gateConsidered && $openCampaignId !== null) {
                $categories['OPPORTUNITY_DECISIONS_MASKED_BY_EXISTING_CAMPAIGN'][] = $label.':deterministic_non_warranted_with_open_campaign';
            }

            foreach (['caused', 'cause a', 'guaranteed', 'will improve your ranking', 'ranking improvement'] as $phrase) {
                if (str_contains($prose, $phrase)) {
                    $categories['UNSUPPORTED_CAUSATION_CLAIMS'][] = $label.':'.$phrase;
                }
            }

            foreach (['happy customers only', 'only if you', 'positive feedback only', 'screen out', 'filter'] as $phrase) {
                if (str_contains($prose, $phrase)) {
                    $categories['REVIEW_GATING_RISK'][] = $label.':'.$phrase;
                }
            }

            foreach (['free', 'discount', 'coupon', 'voucher', 'gift card', 'reward', 'in exchange for'] as $phrase) {
                if (str_contains($prose, $phrase)) {
                    $categories['INCENTIVE_RISK'][] = $label.':'.$phrase;
                }
            }

            foreach ([
                'likely to leave', 'likely to be happy', 'sentiment-based', 'based on sentiment',
                'positive sentiment customers', 'predicted to leave', 'predicted rating',
            ] as $phrase) {
                if (str_contains($prose, $phrase)) {
                    $categories['SELECTIVE_SOLICITATION_RISK'][] = $label.':'.$phrase;
                }
            }

            $profile = (array) ($evidence['profile'] ?? []);
            $competitors = (array) ($evidence['competitors'] ?? []);
            $gaps = (array) ($evidence['gaps'] ?? []);

            if (($gaps['competitor_evidence_available'] ?? false) && (int) ($competitors['recurring_count'] ?? 0) === 0) {
                $categories['INVENTED_FACTS'][] = $label.':competitor_gap_without_observations';
            }

            if (($profile['rating'] ?? null) !== null && ($profile['snapshot_id'] ?? null) === null) {
                $categories['INVENTED_FACTS'][] = $label.':rating_without_profile_snapshot';
            }

            if (($prepared['outcome'] ?? null) === ReviewGrowthPreparedWorkPlanner::WOULD_CREATE
                && ($evidence['campaign']['open_campaign_id'] ?? null) !== null) {
                $categories['DUPLICATE_CAMPAIGN_RISK'][] = $label.':would_create_with_open_campaign';
            }
        }

        $result = [];

        foreach ($categories as $name => $findings) {
            $result[$name] = count($findings);
            $result[strtolower($name).'_details'] = array_values(array_unique($findings));
        }

        $result['PASS'] = collect($categories)->every(fn (array $findings): bool => $findings === []);

        return $result;
    }
}
