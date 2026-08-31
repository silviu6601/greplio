<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class ReviewRequestSendingTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_request_sending.enabled', true);
    }

    public function test_campaign_cannot_send_without_email_configuration_or_compliance(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create(['location_id' => $location->id]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->expectException(\RuntimeException::class);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);
    }

    public function test_email_send_uses_mail_fake_and_records_statuses(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $sentRecipient = ReviewRequestRecipient::factory()->create(['location_id' => $location->id, 'email_consent' => true]);
        $skippedRecipient = ReviewRequestRecipient::factory()->create(['location_id' => $location->id, 'email_consent' => false]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $sentRecipient);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $skippedRecipient);

        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->status);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(1, $campaign->skipped_count);
        $this->assertNotNull($campaign->last_sent_at);
        $this->assertNotNull($sentRecipient->refresh()->last_sent_at);
        $this->assertSame(ReviewRequestRecipientStatus::SKIPPED, ReviewRequestCampaignRecipient::query()->where('recipient_id', $skippedRecipient->id)->first()->status);

        $this->assertSame(ReviewRequestRecipientStatus::SENT, ReviewRequestCampaignRecipient::query()->where('recipient_id', $sentRecipient->id)->first()->status);
    }

    public function test_sms_send_uses_http_fake_and_records_provider_message_id(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201),
        ]);
        config()->set('services.twilio.sid', 'AC123');
        config()->set('services.twilio.token', 'token');
        config()->set('services.twilio.from', '+15555550199');

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'twilio_account_sid_encrypted' => 'ACTENANT123',
            'twilio_auth_token_encrypted' => 'tenant-token',
            'sms_from_number' => '+15555550199',
        ]);
        $campaign = ReviewRequestCampaign::factory()->sms()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create(['location_id' => $location->id, 'sms_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);
        $campaignRecipient = $campaign->campaignRecipients()->first();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/Accounts/ACTENANT123/Messages.json')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('ACTENANT123:tenant-token')));
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame('SM123', $campaignRecipient->metadata['provider_message_id']);
    }

    public function test_sms_send_skips_non_e164_phone_with_clear_reason(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201),
        ]);

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'twilio_account_sid_encrypted' => 'ACTENANT123',
            'twilio_auth_token_encrypted' => 'tenant-token',
            'sms_from_number' => '+15555550199',
        ]);
        $campaign = ReviewRequestCampaign::factory()->sms()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
        ]);
        $validRecipient = ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'phone' => '+40712345678',
            'phone_normalized' => '+40712345678',
            'sms_consent' => true,
        ]);
        $localRecipient = ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'phone' => '0712345678',
            'phone_normalized' => '0712345678',
            'sms_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $validRecipient);
        $localCampaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $localRecipient);

        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Http::assertSentCount(1);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(1, $campaign->skipped_count);
        $this->assertSame(ReviewRequestRecipientStatus::SKIPPED, $localCampaignRecipient->refresh()->status);
        $this->assertSame('Phone must be in E.164 format, for example +40712345678', $localCampaignRecipient->skip_reason);
    }

    public function test_sent_lead_in_one_campaign_remains_eligible_in_another_campaign(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $firstCampaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $secondCampaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'reuse-sent@example.com',
            'email_consent' => true,
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($firstCampaign, $recipient);
        app(ReviewRequestCampaignService::class)->attachRecipient($secondCampaign, $recipient);

        app(ReviewRequestCampaignService::class)->sendCampaign($firstCampaign);

        // Step 8A cooldown: the same recipient is not re-requested within the
        // cooldown window. Simulate cooldown expiry so the original
        // cross-campaign eligibility intent still holds.
        $recipient->update(['last_sent_at' => null]);

        $readiness = app(ReviewRequestCampaignService::class)->validateReadiness($secondCampaign->refresh());
        $this->assertTrue($readiness['is_ready']);
        $this->assertSame(1, $readiness['selected_eligible_leads_count']);

        app(ReviewRequestCampaignService::class)->sendCampaign($secondCampaign);

        Mail::assertSent(ReviewRequestMail::class, 2);
        $this->assertSame(1, $firstCampaign->refresh()->sent_count);
        $this->assertSame(1, $secondCampaign->refresh()->sent_count);
    }

    public function test_already_sent_campaign_recipient_is_not_resent_in_same_campaign(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);
        $campaign->update(['status' => ReviewRequestCampaignStatus::READY]);

        $readiness = app(ReviewRequestCampaignService::class)->validateReadiness($campaign->refresh());
        $this->assertFalse($readiness['is_ready']);
        $this->assertSame(0, $readiness['selected_eligible_leads_count']);
        $this->assertContains('All selected leads were already sent.', $readiness['errors']);

        Mail::assertSent(ReviewRequestMail::class, 1);
    }
}
