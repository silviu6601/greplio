<?php

namespace App\Services\Greplio\ReviewGrowth;

/**
 * Step 32C.1 — Greplio-owned customer wording for the two-layer contract.
 *
 * The customer never sees the internal enum names. Every message states the
 * opportunity truth first and the execution next step second.
 */
class ReviewGrowthCustomerCopy
{
    /**
     * @return array{headline: string, message: string, action_label: string|null, action_kind: string|null, opportunity_headline: string, execution_headline: string}
     */
    public function for(string $opportunityDecision, string $executionState): array
    {
        $opportunityHeadline = match ($opportunityDecision) {
            'ACTION_WARRANTED' => __('Review growth could help this location'),
            'GATHER_MORE_DATA' => __('Greplio is still gathering enough evidence'),
            default => __('Nothing to do right now'),
        };

        [$message, $actionLabel, $actionKind, $executionHeadline] = match (true) {
            $opportunityDecision === 'GATHER_MORE_DATA' => [
                __('We’ll reassess when the missing profile or review data is available.'),
                null,
                null,
                __('Gathering evidence'),
            ],
            $opportunityDecision !== 'ACTION_WARRANTED' => [
                __('Your recent review activity looks healthy. Greplio will keep monitoring.'),
                null,
                null,
                __('Greplio is monitoring'),
            ],
            $executionState === ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED => [
                __('Review the prepared campaign before sending. Nothing is sent without your approval.'),
                __('Review the prepared campaign'),
                'review_campaign',
                __('Your review campaign is ready'),
            ],
            $executionState === ReviewGrowthExecutionReadiness::RECENT_CAMPAIGN_COOLDOWN => [
                __('A review request was sent recently, so Greplio will wait before asking the same customers again.'),
                null,
                null,
                __('Waiting before the next campaign'),
            ],
            $executionState === ReviewGrowthExecutionReadiness::NEED_CUSTOMERS => [
                __('Add customers who gave permission and Greplio will prepare the campaign.'),
                __('Add customers'),
                'add_customers',
                __('We need customers first'),
            ],
            $executionState === ReviewGrowthExecutionReadiness::SENDER_NEEDS_SETUP => [
                __('Finish sending setup and Greplio can prepare the campaign.'),
                __('Open sending setup'),
                'sending_setup',
                __('Sending setup needed'),
            ],
            $executionState === ReviewGrowthExecutionReadiness::DESTINATION_NEEDS_SETUP => [
                __('Add this location’s Google review link and Greplio can prepare the campaign.'),
                __('Add review link'),
                'review_link',
                __('Review link needed'),
            ],
            $executionState === ReviewGrowthExecutionReadiness::READY_TO_PREPARE => [
                __('No messages will be sent without your approval.'),
                __('Review & send'),
                'review_and_send',
                __('Greplio can prepare a review campaign'),
            ],
            default => [
                __('Greplio will keep monitoring this location.'),
                null,
                null,
                __('Greplio is monitoring'),
            ],
        };

        return [
            'headline' => $opportunityHeadline,
            'message' => $message,
            'action_label' => $actionLabel,
            'action_kind' => $actionKind,
            'opportunity_headline' => $opportunityHeadline,
            'execution_headline' => $executionHeadline,
        ];
    }
}
