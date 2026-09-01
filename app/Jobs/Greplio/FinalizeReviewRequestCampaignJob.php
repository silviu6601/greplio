<?php

namespace App\Jobs\Greplio;

use App\Constants\ReviewRequestRecipientStatus;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Step 9A — finalize a campaign once every intended recipient send is
 * terminal. Idempotent; re-dispatch only until pending recipients drain.
 */
class FinalizeReviewRequestCampaignJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 15;

    public int $uniqueFor = 7200;

    public function __construct(
        public int $campaignId,
    ) {}

    public function handle(ReviewRequestCampaignService $campaignService): void
    {
        $campaign = ReviewRequestCampaign::query()->find($this->campaignId);

        if ($campaign === null) {
            return;
        }

        $pending = $campaign->campaignRecipients()
            ->where('status', ReviewRequestRecipientStatus::PENDING)
            ->where('is_selected', true)
            ->count();

        if ($pending > 0) {
            if (config('queue.default') === 'sync') {
                $campaignService->finalizeCampaign($campaign->refresh());

                return;
            }

            $this->release(60);

            return;
        }

        $campaignService->finalizeCampaign($campaign->refresh());
    }

    public function uniqueId(): string
    {
        return 'review-request-campaign-finalize:'.$this->campaignId;
    }
}
