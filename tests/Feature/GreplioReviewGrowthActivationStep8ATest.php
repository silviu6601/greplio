<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Jobs\Greplio\SendReviewRequestCampaignJob;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\GreplioWeeklyExecutiveReportBuilder;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;
use App\Services\Greplio\ReviewRequestAudienceService;
use App\Services\Greplio\ReviewRequestCampaignOutcomeService;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestRecipientImportService;
use App\Services\Greplio\ReviewRequestTrackedLinkService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 8A — Customer Audience + Compliant Review Growth Activation V1.
 *
 * Canonical audience eligibility (no sentiment/rating), permission +
 * suppression + cooldown, import attestation, human approval, send gate,
 * tracked click links, delivery states, post-campaign review observation,
 * proof/HQ/NBA integration. No real sends, no paid providers, no fake
 * attribution.
 */
class GreplioReviewGrowthActivationStep8ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_growth.enabled', false);
        config()->set('services.greplio.review_growth.ai_copy_enabled', false);
        config()->set('services.greplio.review_growth.default_channel', 'email');
        config()->set('services.greplio.review_growth.low_velocity_threshold', 5);
        config()->set('services.greplio.review_growth.campaign_duration_days', 30);
        config()->set('services.greplio.review_request_sending.enabled', false);
        config()->set('services.greplio.review_request_sending.recipient_cooldown_days', 90);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_existing_recipients_discovered_with_valid_email_eligibility(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['email' => 'customer@example.com', 'email_consent' => true]);

        $counts = app(ReviewRequestAudienceService::class)->countsForLocation($location);

        $this->assertSame(1, $counts['total']);
        $this->assertSame(1, $counts['valid_email']);
        $this->assertSame(1, $counts['eligible_email']);
        $this->assertTrue(app(ReviewRequestAudienceService::class)->eligibleFor($recipient, $location, ReviewRequestChannel::EMAIL));
    }

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = $this->location($tenantA);
        $locationB = $this->location($tenantB);
        $this->recipient($locationA, ['email' => 'a@example.com', 'email_consent' => true]);
        $this->recipient($locationB, ['email' => 'b@example.com', 'email_consent' => true]);

        $portfolio = app(ReviewRequestAudienceService::class)->portfolioCounts($tenantA, [(int) $locationA->id]);

        $this->assertSame(1, $portfolio['total']);
        $this->assertSame(1, $portfolio['eligible_email']);
    }

    public function test_location_isolation(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->location($tenant);
        $locationB = $this->location($tenant);
        $this->recipient($locationA, ['email' => 'a@example.com', 'email_consent' => true]);
        $this->recipient($locationB, ['email' => 'b@example.com', 'email_consent' => true]);

        $counts = app(ReviewRequestAudienceService::class)->countsForLocation($locationA);

        $this->assertSame(1, $counts['total']);
        $this->assertSame('a@example.com', $locationA->reviewRequestRecipients()->first()?->email);
    }

    public function test_inactive_location_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Closed Venue');
        $location->update(['status' => LocationStatus::INACTIVE]);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);

        $eligibility = app(ReviewRequestAudienceService::class)->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL);

        $this->assertFalse($eligibility['eligible']);
        $this->assertContains('inactive_location', $eligibility['exclusion_reasons']);
    }

    public function test_invalid_email_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['email' => 'not-an-email', 'email_consent' => true]);

        $eligibility = app(ReviewRequestAudienceService::class)->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL);

        $this->assertFalse($eligibility['eligible']);
        $this->assertContains('invalid_email', $eligibility['exclusion_reasons']);
    }

    public function test_phone_normalized_and_e164_required(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['phone' => '+40712345678', 'sms_consent' => true]);

        $this->assertSame('+40712345678', $recipient->phone_normalized);
        $this->assertTrue(app(ReviewRequestAudienceService::class)->eligibleFor($recipient, $location, ReviewRequestChannel::SMS));
    }

    public function test_phone_without_sms_permission_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['phone' => '+40712345678', 'sms_consent' => false]);

        $eligibility = app(ReviewRequestAudienceService::class)->eligibilityFor($recipient, $location, ReviewRequestChannel::SMS);

        $this->assertFalse($eligibility['eligible']);
        $this->assertContains('missing_sms_permission', $eligibility['exclusion_reasons']);
    }

    public function test_sms_permission_accepted_when_canonical_evidence_exists(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, [
            'phone' => '+40712345678',
            'sms_consent' => true,
            'consent_source' => 'sms_opt_in_form',
            'consented_at' => now()->subDays(10),
        ]);

        $this->assertTrue(app(ReviewRequestAudienceService::class)->eligibleFor($recipient, $location, ReviewRequestChannel::SMS));
    }

    public function test_suppressed_recipient_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $recipient->update(['opted_out_at' => now(), 'opt_out_reason' => 'customer_request']);

        $eligibility = app(ReviewRequestAudienceService::class)->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL);

        $this->assertFalse($eligibility['eligible']);
        $this->assertContains('suppressed', $eligibility['exclusion_reasons']);
    }

    public function test_channel_suppression_respected(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true, 'sms_consent' => true]);
        $recipient->update(['sms_opted_out_at' => now()]);

        $this->assertTrue(app(ReviewRequestAudienceService::class)->eligibleFor($recipient, $location, ReviewRequestChannel::EMAIL));
        $this->assertFalse(app(ReviewRequestAudienceService::class)->eligibleFor($recipient, $location, ReviewRequestChannel::SMS));
    }

    public function test_cooldown_recipient_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true, 'last_sent_at' => now()->subDays(10)]);

        $eligibility = app(ReviewRequestAudienceService::class)->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL);

        $this->assertFalse($eligibility['eligible']);
        $this->assertContains('cooldown', $eligibility['exclusion_reasons']);
    }

    public function test_cooldown_recipient_never_sent_in_send_path(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true, 'last_sent_at' => now()->subDays(10)]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertNothingSent();
        $row = $campaign->campaignRecipients()->first();
        $this->assertSame(ReviewRequestRecipientStatus::SKIPPED, $row->status);
        $this->assertStringContainsString('cooldown', (string) $row->skip_reason);
    }

    public function test_duplicate_contact_not_double_attached(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);

        $service = app(ReviewRequestCampaignService::class);
        $service->attachRecipient($campaign, $recipient);
        $service->attachRecipient($campaign, $recipient);

        $this->assertSame(1, $campaign->campaignRecipients()->count());
    }

    public function test_same_name_alone_does_not_merge_contacts(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->recipient($location, ['first_name' => 'John', 'last_name' => 'Doe', 'email' => 'john.a@example.com', 'email_consent' => true]);
        $this->recipient($location, ['first_name' => 'John', 'last_name' => 'Doe', 'email' => 'john.b@example.com', 'email_consent' => true]);

        $this->assertSame(2, $location->reviewRequestRecipients()->count());
        $this->assertSame(2, app(ReviewRequestAudienceService::class)->countsForLocation($location)['total']);
    }

    public function test_negative_customer_remains_eligible_under_neutral_rules(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'reviewed_at' => now()->subDays(3),
        ]);
        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'sentiment' => 'negative',
            'complaint_categories' => ['staff_communication'],
            'analyzed_at' => now(),
        ]);
        $recipient = $this->recipient($location, ['email' => 'unhappy@example.com', 'email_consent' => true]);

        $this->assertTrue(app(ReviewRequestAudienceService::class)->eligibleFor($recipient, $location, ReviewRequestChannel::EMAIL));
    }

    public function test_no_rating_used_for_eligibility(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);

        $eligibility = app(ReviewRequestAudienceService::class)->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL);

        $this->assertArrayNotHasKey('rating', $eligibility);
        $this->assertArrayNotHasKey('sentiment', $eligibility);
        $this->assertArrayNotHasKey('satisfaction', $eligibility);
        $this->assertArrayNotHasKey('star', $eligibility);
    }

    public function test_audience_counts_truthful(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->recipient($location, ['email' => 'a@example.com', 'email_consent' => true, 'phone' => null, 'sms_consent' => false]);
        $this->recipient($location, ['email' => 'b@example.com', 'email_consent' => false, 'phone' => null, 'sms_consent' => false]);
        $this->recipient($location, ['email' => null, 'email_consent' => false, 'phone' => '+40712345678', 'sms_consent' => false]);
        $this->recipient($location, ['email' => 'd@example.com', 'email_consent' => true, 'phone' => null, 'sms_consent' => false, 'opted_out_at' => now()]);

        $counts = app(ReviewRequestAudienceService::class)->countsForLocation($location);

        $this->assertSame(4, $counts['total']);
        $this->assertSame(3, $counts['valid_email']);
        $this->assertSame(1, $counts['valid_phone']);
        $this->assertSame(1, $counts['eligible_email']);
        $this->assertSame(0, $counts['eligible_sms']);
        $this->assertSame(1, $counts['eligible_any']);
        $this->assertSame(1, $counts['suppressed']);
        $this->assertSame(2, $counts['missing_email_permission']);
        $this->assertSame(4, $counts['missing_sms_permission']);
    }

    public function test_valid_csv_import_with_attestation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);

        $csv = "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note\n"
            .'Ana,Popescu,ana@example.com,,1,0,email,website,2026-08-01,opt-in form';

        $summary = app(ReviewRequestRecipientImportService::class)
            ->import($tenant, $location, $csv, source: ReviewRequestRecipientSource::CSV, attestation: [
                'attested_by_user_id' => $user->id,
                'attested_at' => now()->toISOString(),
                'communication_basis' => 'business_customer_relationship',
                'attestation' => 'I confirm I have a legitimate right to contact these customers for honest feedback.',
            ]);

        $this->assertSame(1, $summary['imported_rows']);
        $this->assertSame(0, $summary['invalid_rows']);
        $recipient = $location->reviewRequestRecipients()->first();
        $this->assertSame('ana@example.com', $recipient->email);
        $this->assertSame((int) $user->id, (int) data_get($recipient->metadata, 'import_attestation.attested_by_user_id'));
    }

    public function test_invalid_rows_reported_without_silent_discard(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);

        $csv = "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\n"
            ."Valid,One,valid@example.com,,1,0,email\n"
            ."Bad,Two,not-an-email,,1,0,email\n"
            .",,,,,,\n";

        $summary = app(ReviewRequestRecipientImportService::class)->import($tenant, $location, $csv);

        $this->assertSame(2, $summary['total_rows']);
        $this->assertSame(1, $summary['imported_rows']);
        $this->assertSame(1, $summary['invalid_rows']);
        $this->assertCount(1, $summary['row_errors']);
    }

    public function test_import_attestation_required_by_http_controller(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);

        $response = $this->withExceptionHandling()->post(route('dashboard.review-request-campaigns.import-leads', [$tenant->uuid, $campaign->id]), [
            'csv_content' => "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\nX,Y,x@example.com,,1,0,email",
        ]);

        $response->assertSessionHasErrors('attestation');
        $this->assertSame(0, $location->reviewRequestRecipients()->count());
    }

    public function test_import_attestation_accepted_by_http_controller(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);

        $response = $this->post(route('dashboard.review-request-campaigns.import-leads', [$tenant->uuid, $campaign->id]), [
            'csv_content' => "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\nX,Y,x@example.com,,1,0,email",
            'attestation' => '1',
        ]);

        $response->assertSessionHasNoErrors();
        $this->assertSame(1, $location->reviewRequestRecipients()->count());
        $this->assertSame(1, $campaign->refresh()->campaignRecipients()->count());
    }

    public function test_review_growth_decision_remains_authority(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);

        $result = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_PREPARED, $result['status']);
        $this->assertFalse($result['sent']);
        $this->assertSame(0, ReviewRequestCampaign::query()->findOrFail($result['campaign_id'])->sent_count);
    }

    public function test_campaign_prepared_only_when_needed(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 12, now()->subDays(5));

        $decision = $this->growth()->decisionFor($location);
        $result = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_BLOCKED, $result['status']);
        $this->assertSame('not_eligible_for_campaign', $result['reason']);
    }

    public function test_existing_campaign_suppresses_duplicate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);

        $this->campaigns()->prepareFor($tenant, $location, $decision);
        $second = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_ALREADY_PREPARED, $second['status']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_rejected_campaign_not_recreated_immediately(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);
        $first = $this->campaigns()->prepareFor($tenant, $location, $decision);
        ReviewRequestCampaign::query()->findOrFail($first['campaign_id'])->update(['status' => ReviewRequestCampaignStatus::CANCELLED]);

        $second = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_BLOCKED, $second['status']);
        $this->assertSame('recent_cancelled_campaign', $second['reason']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_campaign_audience_frozen_after_approval(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $campaign = app(ReviewRequestCampaignService::class)->approve($campaign, $this->adminFor($tenant));

        $this->assertNotNull($campaign->approved_at);
        $this->assertNotNull($campaign->audience_frozen_at);
        $this->assertSame(ReviewRequestCampaignStatus::READY, $campaign->status);

        $newRecipient = $this->recipient($location, ['email' => 'new@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->syncAudienceFromRecipients($campaign->refresh());

        $this->assertSame(1, $campaign->campaignRecipients()->where('is_selected', true)->count());
        $this->assertSame(0, $campaign->campaignRecipients()->where('recipient_id', $newRecipient->id)->where('is_selected', true)->count());
    }

    public function test_neutral_copy_validation_blocks_gated_wording(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $location->update(['google_maps_url' => 'https://maps.google.com/?cid=1234567890123456789']);
        $service = app(ReviewRequestCampaignService::class);

        foreach ([
            'Please leave us a 5-star review: {{Review Link}}',
            'If you were happy, leave us a positive review: {{Review Link}}',
            'Leave a great review and get a discount: {{Review Link}}',
            'Tell us privately if unhappy, review on Google if happy: {{Review Link}}',
            'If you were satisfied, please leave us a great review: {{Review Link}}',
        ] as $body) {
            try {
                $service->createCampaign($tenant, $this->adminFor($tenant), [
                    'name' => 'Bad',
                    'location_id' => $location->id,
                    'channel' => ReviewRequestChannel::EMAIL,
                    'message_body' => $body,
                    'subject' => 'Review us',
                ]);
                $this->fail('Expected unsafe wording to be rejected.');
            } catch (\InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_neutral_copy_accepted(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $location->update(['google_maps_url' => 'https://maps.google.com/?cid=1234567890123456789']);

        $campaign = app(ReviewRequestCampaignService::class)->createCampaign($tenant, $this->adminFor($tenant), [
            'name' => 'Honest feedback',
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'message_body' => 'Thank you for visiting {{Location Name}}. We would appreciate your honest feedback: {{Review Link}}',
            'subject' => 'We value your feedback',
        ]);

        $this->assertSame(ReviewRequestCampaignStatus::DRAFT, $campaign->status);
    }

    public function test_send_requires_approval(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::DRAFT,
        ]);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Only ready campaigns can be sent.');

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);
    }

    public function test_send_gate_required(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('disabled');

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);
    }

    public function test_suppressed_recipient_never_sent(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $eligible = $this->recipient($location, ['email' => 'ok@example.com', 'email_consent' => true]);
        $suppressed = $this->recipient($location, ['email' => 'out@example.com', 'email_consent' => true, 'opted_out_at' => now()]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $eligible);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $suppressed);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestRecipientStatus::SENT, $campaign->campaignRecipients()->where('recipient_id', $eligible->id)->first()->status);
        $this->assertSame(ReviewRequestRecipientStatus::OPTED_OUT, $campaign->campaignRecipients()->where('recipient_id', $suppressed->id)->first()->status);
    }

    public function test_email_send_queued_once_and_marks_provider_accepted(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $row = $campaign->campaignRecipients()->first();
        $this->assertSame(ReviewRequestRecipientStatus::SENT, $row->status);
        $this->assertSame('provider_accepted', $row->delivery_state);
        $this->assertNotSame('delivered', $row->delivery_state);
        $this->assertNotNull($row->tracking_token);
        $this->assertStringContainsString('/r/t/', (string) $row->personalized_body);
    }

    public function test_double_send_does_not_resend(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $service = app(ReviewRequestCampaignService::class);
        $service->sendCampaign($campaign);
        $service->sendCampaign($campaign->refresh());

        Mail::assertSent(ReviewRequestMail::class, 1);
    }

    public function test_worker_retry_does_not_duplicate_send(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $job = new SendReviewRequestCampaignJob((int) $campaign->id);
        $job->handle(app(ReviewRequestCampaignService::class));
        $job->handle(app(ReviewRequestCampaignService::class));

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(1, $campaign->refresh()->sent_count);
    }

    public function test_per_recipient_failure_isolated(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $good = $this->recipient($location, ['email' => 'good@example.com', 'email_consent' => true]);
        $bad = $this->recipient($location, ['email' => 'bad@example.com', 'email_consent' => false]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $good);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $bad);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(1, $campaign->refresh()->sent_count);
        $this->assertSame(1, $campaign->skipped_count);
    }

    public function test_sms_requires_permission_and_records_provider_id(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SMSTEP8A'], 201),
        ]);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->smsSettings($tenant);
        $campaign = $this->readySmsCampaign($tenant, $location);
        $consented = $this->recipient($location, ['phone' => '+40712345678', 'sms_consent' => true]);
        $noConsent = $this->recipient($location, ['phone' => '+40712345679', 'sms_consent' => false]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $consented);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $noConsent);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        $sentRow = $campaign->campaignRecipients()->where('recipient_id', $consented->id)->first();
        $this->assertSame(ReviewRequestRecipientStatus::SENT, $sentRow->status);
        $this->assertSame('SMSTEP8A', $sentRow->provider_message_id);
        $this->assertSame('provider_accepted', $sentRow->delivery_state);
        $this->assertSame(ReviewRequestRecipientStatus::SKIPPED, $campaign->campaignRecipients()->where('recipient_id', $noConsent->id)->first()->status);
    }

    public function test_sms_stop_state_respected(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SMSTOP'], 201),
        ]);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->smsSettings($tenant);
        $campaign = $this->readySmsCampaign($tenant, $location);
        $consented = $this->recipient($location, ['phone' => '+40712345678', 'sms_consent' => true]);
        $stopped = $this->recipient($location, ['phone' => '+40712345679', 'sms_consent' => true, 'sms_opted_out_at' => now()]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $consented);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $stopped);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        $this->assertSame(ReviewRequestRecipientStatus::SENT, $campaign->campaignRecipients()->where('recipient_id', $consented->id)->first()->status);
        $this->assertSame(ReviewRequestRecipientStatus::OPTED_OUT, $campaign->campaignRecipients()->where('recipient_id', $stopped->id)->first()->status);
    }

    public function test_tracked_link_opaque_and_no_pii(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'pii@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $url = app(ReviewRequestTrackedLinkService::class)->trackedUrl($row->refresh());
        $token = (string) $row->refresh()->tracking_token;

        $this->assertNotNull($url);
        $this->assertSame(40, strlen($token));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]+$/', $token);
        $this->assertStringNotContainsString('pii@example.com', $token);
        /*
         * The token is Str::random(40): opaque, never a derived/encoded
         * identifier. A random string can coincidentally contain a short
         * numeric id, so assert the token is not built from the id (whole
         * value, prefix or suffix) instead of a coincidental substring.
         */
        foreach ([$campaign->id, $location->id] as $id) {
            $this->assertNotSame((string) $id, $token);
            $this->assertStringStartsNotWith((string) $id, $token);
            $this->assertStringEndsNotWith((string) $id, $token);
        }
    }

    public function test_click_recorded_and_redirects_to_canonical_review_url(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $campaign->update(['review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST']);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $token = app(ReviewRequestTrackedLinkService::class)->ensureToken($row->refresh());

        $response = $this->get(route('review-request-campaign.tracked-link', ['token' => $token]));

        $response->assertRedirect('https://search.google.com/local/writereview?placeid=ChIJTEST');
        $this->assertSame(1, $row->refresh()->click_count);
        $this->assertNotNull($row->refresh()->clicked_at);
        $this->assertSame(0, Review::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->count());
    }

    public function test_click_does_not_mean_review_submitted(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $token = app(ReviewRequestTrackedLinkService::class)->ensureToken($row->refresh());

        $this->get(route('review-request-campaign.tracked-link', ['token' => $token]));

        $this->assertSame(0, Review::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->count());
    }

    public function test_invalid_tracking_token_safe(): void
    {
        $response = $this->get(route('review-request-campaign.tracked-link', ['token' => 'invalid-token']));

        $response->assertNotFound();
    }

    public function test_scheduled_send_outside_quiet_hours_rolls_to_next_allowed_time(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        config()->set('services.greplio.review_request_sending.quiet_hours_start', '09:00');
        config()->set('services.greplio.review_request_sending.quiet_hours_end', '19:00');
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $localScheduled = \Illuminate\Support\Carbon::now('Europe/Bucharest')->subDay()->setTime(22, 0, 0);
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => $localScheduled->copy()->utc(),
            'scheduled_timezone' => 'Europe/Bucharest',
        ]);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->artisan('greplio:send-scheduled-review-request-campaigns')->assertExitCode(0);

        $this->assertSame(ReviewRequestCampaignStatus::SCHEDULED, $campaign->refresh()->status);
        $expectedNextAllowed = $localScheduled->copy()->addDay()->setTime(9, 0, 0)->format('Y-m-d H:i:s');
        $this->assertSame($expectedNextAllowed, $campaign->refresh()->scheduledAtInTimezone()?->format('Y-m-d H:i:s'));
        Mail::assertNothingSent();
    }

    public function test_provider_accepted_not_delivered_for_email(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        $this->assertSame('provider_accepted', $campaign->campaignRecipients()->first()->delivery_state);
        $this->assertSame(0, $campaign->campaignRecipients()->where('delivery_state', 'delivered')->count());
    }

    public function test_outcome_baseline_and_post_windows_temporal_association(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $start = now()->subDays(40);
        $campaign->update([
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'campaign_started_at' => $start,
            'campaign_completed_at' => $start->copy()->addDay(),
        ]);
        $this->reviews($location, 2, $start->copy()->subDays(20));
        $this->reviews($location, 5, $start->copy()->addDays(5));

        $outcome = app(ReviewRequestCampaignOutcomeService::class)->outcomeFor($campaign->refresh());

        $this->assertSame(ReviewRequestCampaignOutcomeService::STATE_REVIEW_ACTIVITY_OBSERVED, $outcome['state']);
        $this->assertSame(2, $outcome['baseline_reviews']);
        $this->assertSame(5, $outcome['post_reviews']);
        $this->assertSame('temporal_association', $outcome['attribution_level']);
        $this->assertFalse($outcome['causality_claimed']);
        $this->assertStringContainsString('observed', (string) $outcome['wording']);
        $this->assertStringNotContainsString('generated', (string) $outcome['wording']);
    }

    public function test_outcome_awaiting_review_data_when_window_open(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $campaign->update([
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'campaign_started_at' => now()->subDays(10),
            'campaign_completed_at' => now()->subDays(9),
        ]);
        $this->reviews($location, 1, now()->subDays(20));

        $outcome = app(ReviewRequestCampaignOutcomeService::class)->outcomeFor($campaign->refresh());

        $this->assertSame(ReviewRequestCampaignOutcomeService::STATE_AWAITING_REVIEW_DATA, $outcome['state']);
    }

    public function test_outcome_insufficient_data_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $campaign->update([
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'campaign_started_at' => now()->subDays(40),
            'campaign_completed_at' => now()->subDays(39),
        ]);

        $outcome = app(ReviewRequestCampaignOutcomeService::class)->outcomeFor($campaign->refresh());

        $this->assertSame(ReviewRequestCampaignOutcomeService::STATE_INSUFFICIENT_DATA, $outcome['state']);
    }

    public function test_no_direct_attribution_from_name_or_click(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['first_name' => 'Jane', 'last_name' => 'Smith', 'email' => 'jane@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        app(ReviewRequestTrackedLinkService::class)->ensureToken($row->refresh());
        $campaign->update(['campaign_started_at' => now()->subDays(5)]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'reviewer_name' => 'Jane Smith',
            'reviewed_at' => now()->subDays(1),
        ]);

        $outcome = app(ReviewRequestCampaignOutcomeService::class)->outcomeFor($campaign->refresh());

        $this->assertSame('temporal_association', $outcome['attribution_level']);
        $this->assertFalse($outcome['causality_claimed']);
    }

    public function test_proof_of_value_campaign_lifecycle_factual(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $campaign->update(['approved_at' => now(), 'approved_by_user_id' => $this->adminFor($tenant)->id]);

        $proof = app(GreplioProofOfValueService::class)->summaryFor($tenant);

        $this->assertSame(1, $proof['campaigns_prepared']);
        $this->assertSame(1, $proof['campaigns_approved']);
        $this->assertSame(1, $proof['requests_queued']);
        $this->assertSame(0, $proof['requests_sent']);
        $this->assertFalse($proof['requests_delivered_provable']);
        $this->assertTrue($proof['no_attribution_available']);
    }

    public function test_hq_review_growth_counts_correct(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);
        $this->campaigns()->prepareFor($tenant, $location, $decision);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $campaign = ReviewRequestCampaign::query()->where('location_id', $location->id)->firstOrFail();
        $campaign->update(['review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST']);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $row = $campaign->campaignRecipients()->first();
        $token = app(ReviewRequestTrackedLinkService::class)->ensureToken($row->refresh());
        app(ReviewRequestTrackedLinkService::class)->recordClick($token);
        $this->assertSame(1, $row->refresh()->click_count);
        $this->assertNotNull($row->refresh()->clicked_at);

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertSame(1, $hq['review_growth']['campaigns_awaiting_approval']);
        $this->assertSame(1, $hq['review_growth']['eligible_review_request_recipients']);
        $this->assertSame(1, $hq['review_growth']['link_clicks_30d']);
        $this->assertSame(0, $hq['review_growth']['requests_sent_30d']);
        $this->assertFalse($hq['review_growth']['attribution_available']);
        $this->assertSame([], $hq['review_growth']['locations_with_low_review_velocity']);
    }

    public function test_weekly_report_includes_review_growth_facts(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);
        $this->campaigns()->prepareFor($tenant, $location, $decision);
        $user = $this->adminFor($tenant);

        $result = app(GreplioWeeklyExecutiveReportBuilder::class)->build($tenant, $user);

        $this->assertSame(1, $result['report']->metrics['review_growth']['campaigns_awaiting_approval']);
        $this->assertStringContainsString('Review growth:', (string) $result['report']->summary_text);
        $this->assertNotNull($result['preview_url']);
    }

    public function test_campaign_awaiting_approval_enters_nba_with_target(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_growth_approval', $nba['winner']['action_type']);
        $this->assertSame((int) $campaign->id, (int) $nba['winner']['target_resource_id']);
        $this->assertTrue($nba['winner']['needs_human']);
    }

    public function test_scheduled_approved_campaign_is_greplio_handled(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'approved_at' => now(),
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertNotSame('review_growth_approval', $nba['winner']['action_type'] ?? null);
    }

    public function test_growth_does_not_outrank_reputation_risk(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'cleanliness', 6, now()->subDays(5));
        $this->themedReviews($location, 'cleanliness', 3, now()->subDays(40));
        app(BusinessIssueManagerService::class)->refresh($tenant);
        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertNotSame('review_growth_approval', $nba['winner']['action_type']);
    }

    public function test_growth_page_renders_audience_and_campaigns_zero_calls(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $decision = $this->growth()->decisionFor($location);
        $this->campaigns()->prepareFor($tenant, $location, $decision);
        $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = (string) $this->get(GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Eligible audience', $html);
        $this->assertStringContainsString('Awaiting approval', $html);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_hq_page_renders_zero_calls_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Review growth', $html);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    private function growth(): ReviewGrowthManagerDecisionService
    {
        return app(ReviewGrowthManagerDecisionService::class);
    }

    private function campaigns(): ReviewGrowthCampaignPreparationService
    {
        return app(ReviewGrowthCampaignPreparationService::class);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, ?string $name = null): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Test Venue',
            'city' => 'Testville',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }

    private function profile(Location $location): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 120,
            'primary_category' => 'Bar',
            'synced_at' => now(),
        ]);
    }

    private function reviews(Location $location, int $count, Carbon $reviewedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 4,
                'reviewed_at' => $reviewedAt->copy()->addMinutes($i),
            ]);
        }
    }

    private function themedReviews(Location $location, string $theme, int $count, Carbon $reviewedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            $review = Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 2,
                'reviewed_at' => $reviewedAt->copy()->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'sentiment' => 'negative',
                'complaint_categories' => [$theme],
                'analyzed_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recipient(Location $location, array $attributes = []): ReviewRequestRecipient
    {
        return ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
            ...$attributes,
        ]);
    }

    private function draftCampaign(Tenant $tenant, Location $location): ReviewRequestCampaign
    {
        return ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST',
        ]);
    }

    private function readyEmailCampaign(Tenant $tenant, Location $location): ReviewRequestCampaign
    {
        return ReviewRequestCampaign::factory()->ready()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST',
        ]);
    }

    private function readySmsCampaign(Tenant $tenant, Location $location): ReviewRequestCampaign
    {
        return ReviewRequestCampaign::factory()->ready()->sms()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST',
        ]);
    }

    private function emailSettings(Tenant $tenant): ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
    }

    private function smsSettings(Tenant $tenant): ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::factory()->readyForSms()->create([
            'tenant_id' => $tenant->id,
        ]);
    }
}
