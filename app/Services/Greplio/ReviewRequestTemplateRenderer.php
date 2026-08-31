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

    public const DEFAULT_EMAIL_FOOTER = '';

    /**
     * @return array{subject: ?string, body: string}
     */
    public function render(
        ReviewRequestCampaign $campaign,
        ReviewRequestRecipient $recipient,
        ?ReviewRequestSendingSetting $setting = null,
        ?string $optOutLink = null,
        ?string $reviewLink = null,
    ): array {
        $campaign->loadMissing('location.tenant');
        $locationName = filled($campaign->location?->name)
            ? (string) $campaign->location->name
            : ((filled($campaign->tenant?->name) ? (string) $campaign->tenant->name : 'our team'));
        $companyName = filled($campaign->tenant?->name) ? (string) $campaign->tenant->name : $locationName;
        $optOutUrl = $optOutLink ?? url('/review-requests/opt-out');
        $tokens = [
            '{{First Name}}' => (string) ($recipient->first_name ?? ''),
            '{{FirstName}}' => (string) ($recipient->first_name ?? ''),
            '{{Last Name}}' => (string) ($recipient->last_name ?? ''),
            '{{LastName}}' => (string) ($recipient->last_name ?? ''),
            '{{Location Name}}' => $locationName,
            '{{LocationName}}' => $locationName,
            '{{Review Link}}' => (string) ($reviewLink ?? $campaign->review_url),
            '{{ReviewLink}}' => (string) ($reviewLink ?? $campaign->review_url),
            '{{Company Name}}' => $companyName,
            '{{CompanyName}}' => $companyName,
            '{{Opt Out Link}}' => $optOutUrl,
            '{{OptOutLink}}' => $optOutUrl,
            '{{ Opt Out Link }}' => $optOutUrl,
        ];

        $bodyTemplate = $this->appendFooterIfNeeded($campaign->message_body, $campaign->channel, $setting);
        $body = $this->cleanRenderedText(str_replace(array_keys($tokens), array_values($tokens), $bodyTemplate), $campaign->channel);
        $subject = $campaign->subject === null ? null : $this->cleanRenderedText(str_replace(array_keys($tokens), array_values($tokens), $campaign->subject), $campaign->channel);

        return [
            'subject' => $subject,
            'body' => trim($body),
        ];
    }

    public function hasUnresolvedRequiredTokens(string $body): bool
    {
        return preg_match('/{{\s*(Review\s*Link|ReviewLink|Location\s*Name|LocationName|Company\s*Name|CompanyName|Opt\s*Out\s*Link|OptOutLink)\s*}}/i', $body) === 1;
    }

    public function snapshotCampaignRecipient(
        ReviewRequestCampaignRecipient $campaignRecipient,
        ?ReviewRequestSendingSetting $setting = null,
        ?string $trackedUrl = null,
    ): ReviewRequestCampaignRecipient {
        $campaignRecipient->loadMissing('campaign.location.tenant', 'recipient');

        $reviewLink = $trackedUrl;
        if ($reviewLink === null && filled($campaignRecipient->campaign?->review_url)) {
            $reviewLink = app(ReviewRequestTrackedLinkService::class)->trackedUrl($campaignRecipient);
        }

        $rendered = $this->render(
            $campaignRecipient->campaign,
            $campaignRecipient->recipient,
            $setting,
            route('review-requests.opt-out', ['token' => $campaignRecipient->recipient->unsubscribe_token]),
            $reviewLink,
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
            return $body;
        }

        return $body;
    }

    private function cleanRenderedText(string $text, string $channel): string
    {
        $text = preg_replace('/Hi\s+,/i', 'Hi,', $text) ?? $text;
        $text = preg_replace('/Hello\s+,/i', 'Hello,', $text) ?? $text;

        if ($channel === ReviewRequestChannel::SMS) {
            $text = preg_replace('/[ \t\r\n]+/', ' ', $text) ?? $text;
        }

        return trim($text);
    }
}
