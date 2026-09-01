<?php

namespace App\Jobs\Greplio;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestRecipientStatus;
use App\Models\ReviewRequestCampaignRecipient;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Step 9A — bounded per-recipient send job.
 *
 * Idempotent: only sends while the frozen campaign row is PENDING + selected
 * + approved + send-gated. A worker retry or double dispatch never sends the
 * same recipient twice. One failed recipient never affects the campaign or
 * other recipients.
 */
class SendReviewRequestCampaignRecipientJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [1, 5, 15];

    public int $uniqueFor = 3600;

    public function __construct(
        public int $campaignRecipientId,
    ) {}

    public function handle(ReviewRequestCampaignService $campaignService): void
    {
        $row = ReviewRequestCampaignRecipient::query()
            ->with(['campaign.tenant.reviewRequestSendingSetting', 'recipient'])
            ->find($this->campaignRecipientId);

        if ($row === null || ! $row->is_selected || $row->status !== ReviewRequestRecipientStatus::PENDING) {
            return;
        }

        $campaign = $row->campaign;
        if ($campaign === null || ! $campaign->isApproved()) {
            return;
        }

        if (! in_array($campaign->status, [
            ReviewRequestCampaignStatus::READY,
            ReviewRequestCampaignStatus::SCHEDULED,
            ReviewRequestCampaignStatus::FAILED,
            ReviewRequestCampaignStatus::SENDING,
        ], true)) {
            return;
        }

        if (! (bool) config('services.greplio.review_request_sending.enabled', false)) {
            return;
        }

        $setting = $campaign->tenant?->reviewRequestSendingSetting;
        if ($setting === null) {
            return;
        }

        $campaignService->sendCampaignRecipient($row, $setting);
    }

    public function uniqueId(): string
    {
        return 'review-request-recipient:'.$this->campaignRecipientId;
    }
}
