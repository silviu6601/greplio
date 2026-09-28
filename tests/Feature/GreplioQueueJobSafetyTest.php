<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Jobs\Greplio\SendReviewRequestCampaignJob;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Support\Facades\Mail;

class GreplioQueueJobSafetyTest extends FeatureTest
{
    public function test_review_request_campaign_job_preserves_tenant_context_and_ignores_cross_tenant_sender(): void
    {
        Mail::fake();
        config()->set('services.greplio.review_request_sending.enabled', true);

        $tenant = $this->createTenant();
        $foreignTenant = $this->createTenant();
        $foreignUser = $this->createUser($foreignTenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.test',
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::READY,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        (new SendReviewRequestCampaignJob($campaign->id, $foreignUser->id))->handle(app(ReviewRequestCampaignService::class));

        Mail::assertSent(ReviewRequestMail::class, 1);
        $campaign->refresh();
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->status);
        $this->assertNull($campaign->sent_by_user_id);
    }
}
