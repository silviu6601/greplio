<?php

namespace App\Jobs\Greplio;

use App\Models\ReviewRequestCampaign;
use App\Models\User;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendReviewRequestCampaignJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $campaignId,
        public ?int $sentByUserId = null,
    ) {}

    public function handle(ReviewRequestCampaignService $campaignService): void
    {
        $campaign = ReviewRequestCampaign::query()->findOrFail($this->campaignId);
        $sentBy = $this->sentByUserId === null
            ? null
            : User::query()
                ->whereKey($this->sentByUserId)
                ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $campaign->tenant_id))
                ->first();

        $campaignService->sendCampaign($campaign, $sentBy);
    }
}
