<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestChannel;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;

class ReviewRequestTemplateRenderer
{
    public const DEFAULT_SMS_FOOTER = 'Reply STOP to opt out.';

    public const DEFAULT_EMAIL_FOOTER = 'You are receiving this because you agreed to receive feedback requests. You can opt out of future review requests here: {{Opt Out Link}}';

    /**
     * @return array{subject: ?string, body: string}
     */
    public function render(ReviewRequestCampaign $campaign, ReviewRequestRecipient $recipient, ?ReviewRequestSendingSetting $setting = null, ?string $optOutLink = null): array
    {
        $campaign->loadMissing('location.tenant');
        $tokens = [
            '{{First Name}}' => (string) ($recipient->first_name ?? ''),
            '{{Last Name}}' => (string) ($recipient->last_name ?? ''),
            '{{Location Name}}' => (string) $campaign->location->name,
            '{{Review Link}}' => (string) $campaign->review_url,
            '{{Company Name}}' => (string) $campaign->tenant->name,
            '{{Opt Out Link}}' => $optOutLink ?? url('/review-requests/opt-out'),
            '{{ Opt Out Link }}' => $optOutLink ?? url('/review-requests/opt-out'),
        ];

        $bodyTemplate = $this->appendFooterIfNeeded($campaign->message_body, $campaign->channel, $setting);
        $body = str_replace(array_keys($tokens), array_values($tokens), $bodyTemplate);
        $subject = $campaign->subject === null ? null : str_replace(array_keys($tokens), array_values($tokens), $campaign->subject);

        return [
            'subject' => $subject,
            'body' => trim($body),
        ];
    }

    public function hasUnresolvedRequiredTokens(string $body): bool
    {
        return preg_match('/{{\s*(Review Link|Location Name|Company Name)\s*}}/i', $body) === 1;
    }

    public function snapshotCampaignRecipient(ReviewRequestCampaignRecipient $campaignRecipient, ?ReviewRequestSendingSetting $setting = null): ReviewRequestCampaignRecipient
    {
        $campaignRecipient->loadMissing('campaign.location.tenant', 'recipient');
        $rendered = $this->render(
            $campaignRecipient->campaign,
            $campaignRecipient->recipient,
            $setting,
            route('review-requests.opt-out', ['token' => $campaignRecipient->recipient->unsubscribe_token]),
        );

        $campaignRecipient->fill([
            'destination_email' => $campaignRecipient->recipient->email,
            'destination_phone' => $campaignRecipient->recipient->phone_normalized ?: $campaignRecipient->recipient->phone,
            'personalized_subject' => $rendered['subject'],
            'personalized_body' => $rendered['body'],
        ]);

        return $campaignRecipient;
    }

    private function appendFooterIfNeeded(string $body, string $channel, ?ReviewRequestSendingSetting $setting): string
    {
        $validator = app(ReviewRequestComplianceValidator::class);

        if ($channel === ReviewRequestChannel::SMS && ! $validator->containsSmsOptOut($body)) {
            $footer = $setting?->default_sms_footer ?: self::DEFAULT_SMS_FOOTER;

            return trim($body)."\n".$footer;
        }

        if ($channel === ReviewRequestChannel::EMAIL && ! $validator->containsEmailOptOut($body)) {
            $footer = $setting?->default_email_footer ?: self::DEFAULT_EMAIL_FOOTER;

            return trim($body)."\n\n".$footer;
        }

        return $body;
    }
}
