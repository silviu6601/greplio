<?php

namespace App\Services\Greplio;

use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\Tenant;

class ReviewRequestLeadExportService
{
    /**
     * @return array<int, string>
     */
    public function headers(): array
    {
        return [
            'first_name',
            'last_name',
            'email',
            'phone',
            'email_consent',
            'sms_consent',
            'consent_source',
            'consented_at',
            'email_opted_out_at',
            'sms_opted_out_at',
            'channel_preference',
            'selected_for_campaign',
            'last_sent_at',
            'status',
            'skip_failure_reason',
        ];
    }

    public function forTenant(Tenant $tenant): string
    {
        $rows = ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get()
            ->map(fn (ReviewRequestRecipient $recipient): array => $this->recipientRow($recipient));

        return $this->csv($rows->all());
    }

    public function forCampaign(ReviewRequestCampaign $campaign): string
    {
        $rows = $campaign->campaignRecipients()
            ->with('recipient')
            ->where('tenant_id', $campaign->tenant_id)
            ->orderBy('id')
            ->get()
            ->map(fn (ReviewRequestCampaignRecipient $campaignRecipient): array => $this->campaignRecipientRow($campaignRecipient));

        return $this->csv($rows->all());
    }

    /**
     * @return array<int, mixed>
     */
    private function recipientRow(ReviewRequestRecipient $recipient): array
    {
        return [
            $recipient->first_name,
            $recipient->last_name,
            $recipient->email,
            $recipient->phone,
            $recipient->email_consent ? 'yes' : 'no',
            $recipient->sms_consent ? 'yes' : 'no',
            $recipient->consent_source,
            $recipient->consented_at?->toDateTimeString(),
            $recipient->email_opted_out_at?->toDateTimeString(),
            $recipient->sms_opted_out_at?->toDateTimeString(),
            $recipient->channel_preference,
            '',
            $recipient->last_sent_at?->toDateTimeString(),
            '',
            '',
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function campaignRecipientRow(ReviewRequestCampaignRecipient $campaignRecipient): array
    {
        $recipient = $campaignRecipient->recipient;

        return [
            $recipient->first_name,
            $recipient->last_name,
            $recipient->email,
            $recipient->phone,
            $recipient->email_consent ? 'yes' : 'no',
            $recipient->sms_consent ? 'yes' : 'no',
            $recipient->consent_source,
            $recipient->consented_at?->toDateTimeString(),
            $recipient->email_opted_out_at?->toDateTimeString(),
            $recipient->sms_opted_out_at?->toDateTimeString(),
            $recipient->channel_preference,
            $campaignRecipient->is_selected ? 'yes' : 'no',
            $recipient->last_sent_at?->toDateTimeString(),
            $campaignRecipient->status,
            $campaignRecipient->skip_reason ?: $campaignRecipient->failure_reason,
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $this->headers());

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return (string) $csv;
    }
}
