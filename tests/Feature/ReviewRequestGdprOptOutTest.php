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
use App\Services\Greplio\ReviewRequestLeadExportService;
use App\Services\Greplio\ReviewRequestOptOutService;
use Illuminate\Support\Facades\Mail;

class ReviewRequestGdprOptOutTest extends FeatureTest
{
    public function test_consent_fields_are_stored_and_exported(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'consent_source' => 'checkout',
            'consented_at' => '2026-06-01 10:00:00',
            'consent_note' => 'Customer checked consent box.',
        ]);

        $csv = app(ReviewRequestLeadExportService::class)->forTenant($tenant);

        $this->assertSame('checkout', $recipient->refresh()->consent_source);
        $this->assertStringContainsString('consent_source', $csv);
        $this->assertStringContainsString('checkout', $csv);
        $this->assertStringContainsString('2026-06-01 10:00:00', $csv);
    }

    public function test_email_unsubscribe_route_opts_out_lead_and_sending_skips_it(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Client Reviews',
            'from_email' => 'reviews@example.com',
        ]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'unsubscribe@example.com',
            'email_consent' => true,
        ]);
        $eligible = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'eligible@example.com',
            'email_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $eligible);

        $this->get(route('review-requests.opt-out', ['token' => $recipient->unsubscribe_token]))
            ->assertOk()
            ->assertSee('You have been unsubscribed from future review requests.');

        $recipient->refresh();
        $this->assertNotNull($recipient->email_opted_out_at);
        $this->assertSame('email_unsubscribe', $recipient->opt_out_reason);

        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(1, $campaign->skipped_count);
    }

    public function test_sms_stop_service_marks_sms_opt_out(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '+15555550123',
            'sms_consent' => true,
        ]);

        $count = app(ReviewRequestOptOutService::class)->processSmsStop('+1 (555) 555-0123', $tenant->id);

        $recipient->refresh();
        $this->assertSame(1, $count);
        $this->assertNotNull($recipient->sms_opted_out_at);
        $this->assertSame('sms_stop', $recipient->opt_out_reason);
    }

    public function test_export_campaign_leads_includes_only_campaign_leads(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
        ]);
        $included = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'included@example.com',
        ]);
        ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'other@example.com',
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $included);

        $csv = app(ReviewRequestLeadExportService::class)->forCampaign($campaign);

        $this->assertStringContainsString('included@example.com', $csv);
        $this->assertStringNotContainsString('other@example.com', $csv);
        $this->assertStringContainsString('selected_for_campaign', $csv);
    }
}
