<?php

namespace App\Console\Commands;

use App\Constants\ReviewRequestCampaignStatus;
use App\Models\ReviewRequestCampaign;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('greplio:send-scheduled-review-request-campaigns')]
#[Description('Send due scheduled Greplio review request campaigns.')]
class SendScheduledReviewRequestCampaignsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ReviewRequestCampaignService $campaignService): int
    {
        $processed = 0;
        $failed = 0;

        ReviewRequestCampaign::query()
            ->where('status', ReviewRequestCampaignStatus::SCHEDULED)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now('UTC'))
            ->orderBy('scheduled_at')
            ->with('tenant')
            ->chunkById(50, function ($campaigns) use ($campaignService, &$processed, &$failed): void {
                foreach ($campaigns as $campaign) {
                    try {
                        $campaignService->sendCampaign($campaign);
                        $processed++;
                    } catch (Throwable $throwable) {
                        $failed++;
                        $metadata = $campaign->metadata ?? [];
                        $metadata['scheduled_send_failure'] = str($throwable->getMessage())->limit(240)->toString();

                        $campaign->update([
                            'status' => ReviewRequestCampaignStatus::FAILED,
                            'metadata' => $metadata,
                        ]);
                    }
                }
            });

        $this->components->info("Scheduled review request campaigns processed: {$processed}; failed: {$failed}.");

        return self::SUCCESS;
    }
}
