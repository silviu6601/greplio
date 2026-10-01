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
use App\Services\Greplio\ReviewRequestTemplateRenderer;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class ReviewRequestGdprOptOutTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_request_sending.enabled', true);
    }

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

    public function test_email_opt_out_is_delivered_by_the_email_layout_not_the_body_token(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        app(ReviewRequestTemplateRenderer::class)->snapshotCampaignRecipient($campaignRecipient);

        // The snapshotted body must never ship an unresolved opt-out token.
        $this->assertFalse(app(ReviewRequestTemplateRenderer::class)->hasUnresolvedRequiredTokens((string) $campaignRecipient->personalized_body));
        $this->assertStringNotContainsString('{{Opt Out Link}}', $campaignRecipient->personalized_body);

        // The one-click unsubscribe link is rendered by the email layout with
        // the recipient's own token, so deleting the token from the body is
        // not a GDPR regression.
        $layout = (string) file_get_contents(resource_path('views/emails/greplio/review-request.blade.php'));
        $this->assertStringContainsString("route('review-requests.opt-out'", $layout);
        $this->assertStringContainsString('unsubscribe_token', $layout);
    }

    public function test_invalid_unsubscribe_token_returns_generic_safe_page(): void
    {
        $this->get(route('review-requests.opt-out', ['token' => 'not-a-real-token']))
            ->assertOk()
            ->assertSee('You have been unsubscribed from future review requests.')
            ->assertDontSee('not-a-real-token');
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

    public function test_sms_stop_webhook_opts_out_phone_and_future_sms_send_skips_it(): void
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
            'twilio_from_number' => '+15555550199',
        ]);
        $campaign = ReviewRequestCampaign::factory()->sms()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
        ]);
        $stopped = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '+15555550123',
            'sms_consent' => true,
        ]);
        $eligible = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '+15555550124',
            'sms_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $stopped);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $eligible);

        $this->post(route('webhooks.twilio.review-requests.stop'), [
            'From' => '+1 (555) 555-0123',
            'To' => '+15555550199',
            'Body' => 'STOP',
        ])->assertOk()
            ->assertSee('You have been unsubscribed from future review requests.');

        $this->assertNotNull($stopped->refresh()->sms_opted_out_at);

        $campaign = app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Http::assertSentCount(1);
        $this->assertSame(1, $campaign->sent_count);
        $this->assertSame(1, $campaign->skipped_count);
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

    /**
     * Regression: the framework web group applies PreventRequestForgery, so
     * excluding only VerifyCsrfToken left the live STOP webhook returning
     * HTTP 419 before Twilio signature verification ever ran.
     */
    public function test_stop_webhook_route_is_not_behind_the_framework_csrf_middleware(): void
    {
        $router = app('router');

        $route = collect($router->getRoutes())->first(
            static fn ($route): bool => $route->uri() === 'webhooks/twilio/review-requests/stop',
        );

        $this->assertNotNull($route);
        $this->assertContains(PreventRequestForgery::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(PreventRequestForgery::class, $router->gatherRouteMiddleware($route));
    }
}
