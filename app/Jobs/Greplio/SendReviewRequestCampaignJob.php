<?php

namespace App\Jobs\Greplio;

use App\Models\ReviewRequestCampaign;
use App\Models\User;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendReviewRequestCampaignJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [1, 5, 15];

    public int $uniqueFor = 3600;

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

    public function uniqueId(): string
    {
        return 'review-request-campaign:'.$this->campaignId;
    }
}
