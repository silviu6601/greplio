<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Support\Facades\Mail;

class ReviewRequestSchedulingTest extends FeatureTest
{
    public function test_scheduled_command_sends_due_campaigns_and_skips_future_campaigns(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $dueCampaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->subMinute(),
            'scheduled_timezone' => config('app.timezone'),
        ]);
        $futureCampaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->addHour(),
            'scheduled_timezone' => config('app.timezone'),
        ]);
        $dueRecipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        $futureRecipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($dueCampaign, $dueRecipient);
        app(ReviewRequestCampaignService::class)->attachRecipient($futureCampaign, $futureRecipient);

        $this->artisan('greplio:send-scheduled-review-request-campaigns')
            ->assertExitCode(0);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $dueCampaign->refresh()->status);
        $this->assertNotNull($dueCampaign->last_sent_at);
        $this->assertSame(ReviewRequestCampaignStatus::SCHEDULED, $futureCampaign->refresh()->status);
        $this->assertNull($futureCampaign->last_sent_at);
    }

    public function test_scheduled_command_fails_due_campaign_when_readiness_is_missing(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->subMinute(),
        ]);

        $this->artisan('greplio:send-scheduled-review-request-campaigns')
            ->assertExitCode(0);

        $campaign->refresh();

        $this->assertSame(ReviewRequestCampaignStatus::FAILED, $campaign->status);
        $this->assertArrayHasKey('scheduled_send_failure', $campaign->metadata);
    }

    public function test_scheduled_command_does_not_duplicate_completed_sends(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Client Reviews',
            'from_email' => 'reviews@example.com',
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->subMinute(),
            'scheduled_timezone' => config('app.timezone'),
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->artisan('greplio:send-scheduled-review-request-campaigns')->assertExitCode(0);
        $this->artisan('greplio:send-scheduled-review-request-campaigns')->assertExitCode(0);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->refresh()->status);
    }
}
