<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Support\Facades\Http;

class ReviewRequestBulkSendingTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_request_sending.enabled', true);
    }

    public function test_bulk_sms_send_continues_when_one_lead_fails(): void
    {
        Http::fakeSequence()
            ->push(['sid' => 'SMFIRST'], 201)
            ->push(['message' => 'Invalid destination'], 400)
            ->push(['sid' => 'SMTHIRD'], 201);

        [$campaign, $first, $failed, $third] = $this->readySmsCampaignWithThreeRecipients();

        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Http::assertSentCount(3);
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->status);
        $this->assertSame(2, $campaign->sent_count);
        $this->assertSame(1, $campaign->failed_count);
        $this->assertSame(ReviewRequestRecipientStatus::SENT, $first->campaignRecipients()->firstOrFail()->status);
        $this->assertSame(ReviewRequestRecipientStatus::FAILED, $failed->campaignRecipients()->firstOrFail()->status);
        $this->assertSame(ReviewRequestRecipientStatus::SENT, $third->campaignRecipients()->firstOrFail()->status);
    }

    public function test_second_send_does_not_resend_already_sent_leads(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SMONCE'], 201),
        ]);

        [$campaign] = $this->readySmsCampaignWithThreeRecipients();
        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Http::assertSentCount(3);

        $campaign->update(['status' => ReviewRequestCampaignStatus::READY]);
        $readiness = app(ReviewRequestCampaignService::class)->validateReadiness($campaign->refresh());

        $this->assertFalse($readiness['is_ready']);
        $this->assertContains('All selected leads were already sent.', $readiness['errors']);
    }

    /**
     * @return array{0: ReviewRequestCampaign, 1: ReviewRequestRecipient, 2: ReviewRequestRecipient, 3: ReviewRequestRecipient}
     */
    private function readySmsCampaignWithThreeRecipients(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'twilio_account_sid_encrypted' => 'ACTENANTBULK',
            'twilio_auth_token_encrypted' => 'tenant-token',
            'twilio_from_number' => '+15555550199',
        ]);
        $campaign = ReviewRequestCampaign::factory()->sms()->ready()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
        ]);

        $recipients = collect([
            '+15555550101',
            '+15555550102',
            '+15555550103',
        ])->map(fn (string $phone): ReviewRequestRecipient => ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => $phone,
            'sms_consent' => true,
        ]));

        $recipients->each(fn (ReviewRequestRecipient $recipient) => app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient));

        return [$campaign->refresh(), ...$recipients->all()];
    }
}
