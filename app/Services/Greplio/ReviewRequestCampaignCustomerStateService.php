<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Step 32A — one customer-facing workflow state per campaign.
 *
 * The campaign row, the primary action and the drawer all read this single
 * normalisation so a customer never sees the internal status and the internal
 * approval flag as two competing truths. Every value here is derived from
 * persisted campaign/sender state; nothing is invented and nothing calls a
 * provider.
 */
class ReviewRequestCampaignCustomerStateService
{
    public const STATE_NEEDS_SETUP = 'needs_setup';

    public const STATE_NEEDS_CUSTOMERS = 'needs_customers';

    public const STATE_NEEDS_REVIEW = 'needs_review';

    public const STATE_READY_TO_SEND = 'ready_to_send';

    public const STATE_SCHEDULED = 'scheduled';

    public const STATE_SENDING = 'sending';

    public const STATE_COMPLETED = 'completed';

    public const STATE_FAILED = 'failed';

    public const STATE_CANCELLED = 'cancelled';

    public const ACTION_FINISH_SETUP = 'finish_setup';

    public const ACTION_FIX_SENDER = 'fix_sender';

    public const ACTION_ACKNOWLEDGE_COMPLIANCE = 'acknowledge_compliance';

    public const ACTION_ADD_REVIEW_LINK = 'add_review_link';

    public const ACTION_ADD_CUSTOMERS = 'add_customers';

    public const ACTION_REVIEW_CAMPAIGN = 'review_campaign';

    public const ACTION_REVIEW_AND_SEND = 'review_and_send';

    public const ACTION_VIEW_SCHEDULE = 'view_schedule';

    public const ACTION_VIEW_PROGRESS = 'view_progress';

    public const ACTION_VIEW_RESULTS = 'view_results';

    public const ACTION_REVIEW_PROBLEM = 'review_problem';

    public const ACTION_VIEW_CAMPAIGN = 'view_campaign';

    /**
     * Customer status labels keyed by state.
     *
     * @return array<string, string>
     */
    public static function stateLabels(): array
    {
        return [
            self::STATE_NEEDS_SETUP => __('Needs setup'),
            self::STATE_NEEDS_CUSTOMERS => __('Needs customers'),
            self::STATE_NEEDS_REVIEW => __('Needs review'),
            self::STATE_READY_TO_SEND => __('Ready to send'),
            self::STATE_SCHEDULED => __('Scheduled'),
            self::STATE_SENDING => __('Sending'),
            self::STATE_COMPLETED => __('Completed'),
            self::STATE_FAILED => __('Failed'),
            self::STATE_CANCELLED => __('Cancelled'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function stateColors(): array
    {
        return [
            self::STATE_NEEDS_SETUP => 'warning',
            self::STATE_NEEDS_CUSTOMERS => 'warning',
            self::STATE_NEEDS_REVIEW => 'info',
            self::STATE_READY_TO_SEND => 'success',
            self::STATE_SCHEDULED => 'info',
            self::STATE_SENDING => 'warning',
            self::STATE_COMPLETED => 'success',
            self::STATE_FAILED => 'danger',
            self::STATE_CANCELLED => 'gray',
        ];
    }

    /**
     * Primary next action labels keyed by action key.
     *
     * @return array<string, string>
     */
    public static function actionLabels(): array
    {
        return [
            self::ACTION_FINISH_SETUP => __('Finish setup'),
            self::ACTION_FIX_SENDER => __('Fix sender'),
            self::ACTION_ACKNOWLEDGE_COMPLIANCE => __('Acknowledge compliance'),
            self::ACTION_ADD_REVIEW_LINK => __('Add review link'),
            self::ACTION_ADD_CUSTOMERS => __('Add customers'),
            self::ACTION_REVIEW_CAMPAIGN => __('Review campaign'),
            self::ACTION_REVIEW_AND_SEND => __('Review & send'),
            self::ACTION_VIEW_SCHEDULE => __('View schedule'),
            self::ACTION_VIEW_PROGRESS => __('View progress'),
            self::ACTION_VIEW_RESULTS => __('View results'),
            self::ACTION_REVIEW_PROBLEM => __('Review problem'),
            self::ACTION_VIEW_CAMPAIGN => __('View campaign'),
        ];
    }

    /**
     * @return array{key: string, label: string, color: string, action: string, action_label: string, recipients_label: string, prepared_recipients: int, sent_count: int, failed_count: int, last_activity_at: \DateTimeInterface|null, last_activity_label: string, sender_ready: bool, sender_label: string, compliance_ready: bool, review_link_ready: bool}
     */
    public function state(ReviewRequestCampaign $campaign, Tenant $tenant): array
    {
        $setting = $tenant->reviewRequestSendingSetting;

        if (! $setting instanceof ReviewRequestSendingSetting) {
            $setting = null;
        }

        $readiness = app(ReviewRequestSendingReadinessService::class);

        $senderResult = $campaign->channel === ReviewRequestChannel::SMS
            ? $readiness->checkSmsSetting($setting)
            : $readiness->checkEmailSetting($setting);

        $senderReady = $senderResult['is_ready'];
        $complianceReady = $setting?->getAttribute('compliance_acknowledged_at') !== null;
        $reviewLinkReady = filled($campaign->review_url);

        $key = $this->resolveKey($campaign, $senderReady, $complianceReady, $reviewLinkReady);
        $labels = self::stateLabels();
        $colors = self::stateColors();

        $action = $this->resolveAction($key, $senderReady, $complianceReady, $reviewLinkReady);
        $actionLabels = self::actionLabels();

        $sentCount = (int) $campaign->sent_count;
        $preparedRecipients = (int) $campaign->eligible_recipients_count + $sentCount;

        return [
            'key' => $key,
            'label' => $labels[$key],
            'color' => $colors[$key],
            'action' => $action,
            'action_label' => $actionLabels[$action],
            'recipients_label' => $this->recipientsLabel($preparedRecipients, $sentCount),
            'prepared_recipients' => $preparedRecipients,
            'sent_count' => $sentCount,
            'failed_count' => (int) $campaign->failed_count,
            'last_activity_at' => $this->lastActivityAt($campaign),
            'last_activity_label' => $this->lastActivityLabel($campaign),
            'sender_ready' => $senderReady,
            'sender_label' => $senderReady
                ? ($campaign->channel === ReviewRequestChannel::SMS ? __('SMS sender ready') : __('Email sender ready'))
                : ($campaign->channel === ReviewRequestChannel::SMS ? __('SMS sender needs setup') : __('Email sender needs setup')),
            'compliance_ready' => $complianceReady,
            'review_link_ready' => $reviewLinkReady,
        ];
    }

    /**
     * Customers currently included in this campaign's audience.
     */
    public static function selectedCustomersCount(ReviewRequestCampaign $campaign): int
    {
        return (int) $campaign->campaignRecipients()->where('is_selected', true)->count();
    }

    /**
     * Step 32B — the customer-language "Review & send" summary for the campaign
     * builder. It reuses the readiness checklist (message, review link, sender,
     * compliance, customers) but never shows SMTP/Twilio/implementation wording
     * and never mentions the internal rollout gate.
     *
     * @return array{is_ready: bool, headline: string, lines: array<int, array{label: string, ready: bool}>, blocker: array{message: string, action: string, action_label: string}|null, primary: array{action: string, label: string}}
     */
    public function builderSummary(ReviewRequestCampaign $campaign, Tenant $tenant): array
    {
        $state = $this->state($campaign, $tenant);
        $checklist = app(ReviewRequestSendingReadinessService::class)->check($tenant, $campaign)['checklist'];
        $isSms = $campaign->channel === ReviewRequestChannel::SMS;

        $customersReady = ($checklist['selected_eligible_leads']['status'] ?? null) === 'ready';
        $reviewLinkReady = (bool) $state['review_link_ready'];
        $senderReady = (bool) $state['sender_ready'];
        $complianceReady = (bool) $state['compliance_ready'];
        $messageReady = ($checklist['message_compliant']['status'] ?? null) === 'ready';

        /*
         * The customers line follows the checklist truth (eligibility and
         * selection), never a stale denormalised counter.
         */
        $customerCount = $customersReady ? self::selectedCustomersCount($campaign) : 0;

        $lines = [
            [
                'label' => $customerCount > 0
                    ? trans_choice('{1} :count customer|[2,*] :count customers', $customerCount, ['count' => $customerCount])
                    : __('No customers selected yet'),
                'ready' => $customersReady,
            ],
            [
                'label' => $isSms ? __('Text message (SMS)') : __('Email'),
                'ready' => true,
            ],
            [
                'label' => $reviewLinkReady ? __('Google review link ready') : __('Google review link needs setup'),
                'ready' => $reviewLinkReady,
            ],
            [
                'label' => $isSms
                    ? ($senderReady ? __('SMS sending ready') : __('SMS sending needs setup'))
                    : ($senderReady ? __('Email sending ready') : __('Email sending needs setup')),
                'ready' => $senderReady,
            ],
            [
                'label' => $messageReady ? __('Message ready') : __('Message needs a small edit'),
                'ready' => $messageReady,
            ],
            [
                'label' => $complianceReady ? __('Permission rules acknowledged') : __('Permission rules need acknowledgement'),
                'ready' => $complianceReady,
            ],
        ];

        $blocker = match (true) {
            ! $customersReady => [
                'message' => __('Select the customers who gave permission to receive this request.'),
                'action' => 'add_customers',
                'action_label' => __('Add customers'),
            ],
            ! $senderReady => [
                'message' => $isSms ? __('SMS sending needs setup.') : __('Email sending needs setup.'),
                'action' => 'sending_setup',
                'action_label' => $isSms ? __('Set up SMS') : __('Set up email'),
            ],
            ! $reviewLinkReady => [
                'message' => __('This location needs a Google review link before Greplio can ask for reviews.'),
                'action' => 'review_link',
                'action_label' => __('Fix review link'),
            ],
            ! $complianceReady => [
                'message' => __('Acknowledge Greplio’s honest-feedback rules before sending.'),
                'action' => 'sending_setup',
                'action_label' => __('Review permissions'),
            ],
            ! $messageReady => [
                'message' => __('The message needs a small edit before it can be sent.'),
                'action' => 'edit_message',
                'action_label' => __('Edit message'),
            ],
            default => null,
        };

        $isReady = $blocker === null;

        return [
            'is_ready' => $isReady,
            'headline' => $isReady ? __('Ready to send') : __('Needs attention'),
            'lines' => $lines,
            'blocker' => $blocker,
            'primary' => $isReady
                ? ['action' => 'review_and_send', 'label' => __('Review & send')]
                : ['action' => $blocker['action'], 'label' => $blocker['action_label']],
        ];
    }

    private function resolveKey(
        ReviewRequestCampaign $campaign,
        bool $senderReady,
        bool $complianceReady,
        bool $reviewLinkReady,
    ): string {
        return match ($campaign->status) {
            ReviewRequestCampaignStatus::COMPLETED => self::STATE_COMPLETED,
            ReviewRequestCampaignStatus::SENDING => self::STATE_SENDING,
            ReviewRequestCampaignStatus::FAILED => self::STATE_FAILED,
            ReviewRequestCampaignStatus::SCHEDULED => self::STATE_SCHEDULED,
            ReviewRequestCampaignStatus::CANCELLED => self::STATE_CANCELLED,
            default => $this->draftOrReadyKey($campaign, $senderReady, $complianceReady, $reviewLinkReady),
        };
    }

    private function draftOrReadyKey(
        ReviewRequestCampaign $campaign,
        bool $senderReady,
        bool $complianceReady,
        bool $reviewLinkReady,
    ): string {
        if (! $senderReady || ! $complianceReady || ! $reviewLinkReady) {
            return self::STATE_NEEDS_SETUP;
        }

        if (((int) $campaign->eligible_recipients_count + (int) $campaign->sent_count) === 0) {
            return self::STATE_NEEDS_CUSTOMERS;
        }

        if ($campaign->approved_at === null && $campaign->status !== ReviewRequestCampaignStatus::READY) {
            return self::STATE_NEEDS_REVIEW;
        }

        return self::STATE_READY_TO_SEND;
    }

    private function resolveAction(
        string $key,
        bool $senderReady,
        bool $complianceReady,
        bool $reviewLinkReady,
    ): string {
        return match ($key) {
            self::STATE_NEEDS_SETUP => $this->setupAction($senderReady, $complianceReady, $reviewLinkReady),
            self::STATE_NEEDS_CUSTOMERS => self::ACTION_ADD_CUSTOMERS,
            self::STATE_NEEDS_REVIEW => self::ACTION_REVIEW_CAMPAIGN,
            self::STATE_READY_TO_SEND => self::ACTION_REVIEW_AND_SEND,
            self::STATE_SCHEDULED => self::ACTION_VIEW_SCHEDULE,
            self::STATE_SENDING => self::ACTION_VIEW_PROGRESS,
            self::STATE_COMPLETED => self::ACTION_VIEW_RESULTS,
            self::STATE_FAILED => self::ACTION_REVIEW_PROBLEM,
            default => self::ACTION_VIEW_CAMPAIGN,
        };
    }

    private function setupAction(bool $senderReady, bool $complianceReady, bool $reviewLinkReady): string
    {
        if (! $senderReady && $complianceReady && $reviewLinkReady) {
            return self::ACTION_FIX_SENDER;
        }

        if (! $complianceReady && $senderReady && $reviewLinkReady) {
            return self::ACTION_ACKNOWLEDGE_COMPLIANCE;
        }

        if (! $reviewLinkReady && $senderReady && $complianceReady) {
            return self::ACTION_ADD_REVIEW_LINK;
        }

        return self::ACTION_FINISH_SETUP;
    }

    private function recipientsLabel(int $preparedRecipients, int $sentCount): string
    {
        if ($preparedRecipients === 0) {
            return __('0 recipients');
        }

        if ($sentCount > 0) {
            return __(':selected selected · :sent sent', [
                'selected' => $preparedRecipients,
                'sent' => $sentCount,
            ]);
        }

        return __(':count recipients', ['count' => $preparedRecipients]);
    }

    private function lastActivityAt(ReviewRequestCampaign $campaign): ?\DateTimeInterface
    {
        foreach (['last_sent_at', 'scheduled_at', 'campaign_completed_at', 'updated_at'] as $attribute) {
            $value = $campaign->getAttribute($attribute);

            if ($value instanceof \DateTimeInterface) {
                return $value;
            }

            if (is_string($value) && $value !== '') {
                return Carbon::parse($value);
            }
        }

        return null;
    }

    private function lastActivityLabel(ReviewRequestCampaign $campaign): string
    {
        $activity = $this->lastActivityAt($campaign);
        $timestamp = $activity?->format(config('app.datetime_format', 'M j, Y H:i')) ?? __('Not yet');

        return match (true) {
            $campaign->last_sent_at !== null => __('Sent :time', ['time' => $timestamp]),
            $campaign->scheduled_at !== null => __('Scheduled for :time', ['time' => $timestamp]),
            $campaign->campaign_completed_at !== null => __('Completed :time', ['time' => $timestamp]),
            default => __('Updated :time', ['time' => $timestamp]),
        };
    }
}
