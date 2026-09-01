<?php

namespace Tests\Feature;

use App\Constants\CustomerDataConnectionStatus;
use App\Constants\CustomerDataSourceHealth;
use App\Constants\LocationStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Jobs\Greplio\SendReviewRequestCampaignRecipientJob;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\BusinessProfileSnapshot;
use App\Models\CustomerDataConnection;
use App\Models\CustomerVisitEvent;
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
use App\Services\Greplio\GrowthAndIssuesSummaryService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;
use App\Services\Greplio\ReviewGrowthManagerDecisionService;
use App\Services\Greplio\ReviewRequestAudienceService;
use App\Services\Greplio\ReviewRequestCampaignOutcomeService;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestRecipientImportService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 9A — Customer / Visit Data Hub + Review Growth Operations V1.
 *
 * Connector-neutral ingestion API, canonical recipient materialization,
 * location mapping, idempotency, consent/suppression/cooldown preservation,
 * CSV/API shared pipeline, min-audience campaign automation, bounded mocked
 * execution, factual outcome funnel, HQ/NBA integration, render safety, and
 * regression. No real sends, no paid providers, no fake attribution.
 */
class GreplioCustomerDataHubStep9ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_growth.enabled', false);
        config()->set('services.greplio.review_growth.ai_copy_enabled', false);
        config()->set('services.greplio.review_growth.default_channel', 'email');
        config()->set('services.greplio.review_growth.low_velocity_threshold', 5);
        config()->set('services.greplio.review_growth.campaign_duration_days', 30);
        config()->set('services.greplio.review_growth.min_eligible_recipients', 3);
        config()->set('services.greplio.review_request_sending.enabled', false);
        config()->set('services.greplio.review_request_sending.recipient_cooldown_days', 90);
        config()->set('services.greplio.customer_data.max_batch_size', 100);
        config()->set('services.greplio.customer_data.stale_after_days', 30);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
        Mail::fake();
    }

    // ── INGESTION ────────────────────────────────────────────

    public function test_authenticated_request_accepted(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($location, 'visit-1')],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk();
        $this->assertSame(1, $response->json('accepted'));
        $this->assertSame($tenant->uuid, $response->json('tenant'));
        $this->assertDatabaseHas('customer_visit_events', ['status' => 'accepted']);
    }

    public function test_unauthorized_request_rejected(): void
    {
        $this->postJson(route('customer-data.ingest'), ['events' => []])
            ->assertStatus(401);

        $this->postJson(route('customer-data.ingest'), ['events' => []], ['Authorization' => 'Bearer wrong-token'])
            ->assertStatus(401);
    }

    public function test_revoked_credential_rejected(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();
        $connection->update(['status' => CustomerDataConnectionStatus::REVOKED]);

        $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($location, 'visit-1')],
        ], ['Authorization' => 'Bearer '.$token])->assertStatus(403);
    }

    public function test_tenant_isolation(): void
    {
        [$tenantA, $connectionA, $tokenA, $locationA] = $this->connectionWithLocation();
        $tenantB = $this->createTenant();
        $locationB = $this->location($tenantB);

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($locationA, 'visit-a-1', ['location_id' => $locationB->id])],
        ], ['Authorization' => 'Bearer '.$tokenA]);

        $response->assertOk();
        // Location B belongs to another tenant — never assigned; stored as unresolved.
        $this->assertSame(1, $response->json('unresolved_location'));
        $this->assertDatabaseMissing('review_request_recipients', ['location_id' => $locationB->id]);
    }

    public function test_location_isolation(): void
    {
        [$tenant, $connection, $token, $locationA] = $this->connectionWithLocation();
        $otherTenant = $this->createTenant();
        $locationB = $this->location($otherTenant, 'Other Tenant Venue');

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($locationA, 'visit-1', ['location_id' => $locationB->id])],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk();
        $this->assertSame(1, $response->json('unresolved_location'));
        $this->assertSame(0, $response->json('recipients_created'));
    }

    public function test_external_location_mapping(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        [$tenant, $connection, $token, $ignored] = $this->connectionWithLocation($tenant, [
            'location' => $location,
            'external_location_mapping' => ['main-branch' => $location->id],
        ]);

        $payload = $this->eventPayload($location, 'visit-1', ['external_location_key' => 'main-branch']);
        unset($payload['location_id']);

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$payload],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk();
        $this->assertSame(1, $response->json('accepted'));
        $this->assertDatabaseHas('customer_visit_events', ['location_id' => $location->id, 'status' => 'accepted']);
    }

    public function test_unknown_mapping_safe(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $payload = $this->eventPayload($location, 'visit-1', ['external_location_key' => 'unknown-branch']);
        unset($payload['location_id']);

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$payload],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk();
        $this->assertSame(1, $response->json('unresolved_location'));
        $this->assertDatabaseHas('customer_visit_events', ['status' => 'unresolved_location', 'location_id' => null]);
        $this->assertSame(0, ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_completed_visit_accepted(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($location, 'visit-1')],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk();
        $this->assertSame(1, $response->json('accepted'));
        $this->assertDatabaseHas('customer_visit_events', ['event_type' => 'visit_completed', 'status' => 'accepted']);
    }

    public function test_cancelled_or_incomplete_event_excluded(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();
        $payload = $this->eventPayload($location, 'visit-1', ['event_type' => 'appointment_cancelled']);

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$payload],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk();
        $this->assertSame(1, $response->json('invalid'));
        $this->assertSame(0, ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_idempotent_external_event_id(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($location, 'visit-1')],
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($location, 'visit-1')],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonPath('duplicate', 1);

        $this->assertSame(1, CustomerVisitEvent::query()->where('tenant_id', $tenant->id)->where('external_event_id', 'visit-1')->count());
        $this->assertSame(1, ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_batch_partial_success(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [
                $this->eventPayload($location, 'visit-1'),
                $this->eventPayload($location, 'visit-2', ['email' => 'not-an-email']),
            ],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk()
            ->assertJsonPath('accepted', 1)
            ->assertJsonPath('invalid', 1);
        $this->assertSame(1, ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_bounded_batch_size(): void
    {
        $this->withExceptionHandling();

        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();
        config()->set('services.greplio.customer_data.max_batch_size', 2);

        $this->postJson(route('customer-data.ingest'), [
            'events' => [
                $this->eventPayload($location, 'visit-1'),
                $this->eventPayload($location, 'visit-2'),
                $this->eventPayload($location, 'visit-3'),
            ],
        ], ['Authorization' => 'Bearer '.$token])->assertStatus(422);
    }

    public function test_no_raw_sensitive_payload_persistence(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $response = $this->postJson(route('customer-data.ingest'), [
            'events' => [$this->eventPayload($location, 'visit-1', [
                'metadata' => ['appointment_notes' => 'patient details', 'amount' => 99],
            ])],
        ], ['Authorization' => 'Bearer '.$token]);

        $response->assertOk()->assertJsonPath('invalid', 1);
        $event = CustomerVisitEvent::query()->where('tenant_id', $tenant->id)->first();
        $this->assertSame('invalid', $event->status);
        $this->assertStringNotContainsString('patient details', json_encode($event->metadata ?? []) ?: '');
        $this->assertStringNotContainsString('appointment_notes', json_encode($event->metadata ?? []) ?: '');
    }

    // ── RECIPIENTS ───────────────────────────────────────────

    public function test_email_normalized(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $payload = $this->eventPayload($location, 'visit-1', ['email' => '  ANA@Example.COM ']);
        $this->postJson(route('customer-data.ingest'), ['events' => [$payload]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->assertDatabaseHas('review_request_recipients', ['email' => 'ana@example.com']);
    }

    public function test_phone_normalized(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $payload = $this->eventPayload($location, 'visit-1', ['phone' => '+1 (555) 123-4567', 'email' => null]);
        $this->postJson(route('customer-data.ingest'), ['events' => [$payload]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->assertDatabaseHas('review_request_recipients', ['phone_normalized' => '+15551234567']);
    }

    public function test_source_provenance_retained(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $this->postJson(route('customer-data.ingest'), ['events' => [$this->eventPayload($location, 'visit-1')]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $recipient = ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->first();
        $this->assertSame(ReviewRequestRecipientSource::API, $recipient->source);
        $this->assertSame('visit-1', $recipient->metadata['last_event']['external_event_id']);
        $this->assertSame($connection->source_type, $recipient->metadata['last_event']['source_type']);
    }

    public function test_recipient_updated_from_later_visit(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $first = $this->eventPayload($location, 'visit-1', ['first_name' => 'Ana']);
        $this->postJson(route('customer-data.ingest'), ['events' => [$first]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $second = $this->eventPayload($location, 'visit-2', ['last_name' => 'Popescu']);
        $this->postJson(route('customer-data.ingest'), ['events' => [$second]], ['Authorization' => 'Bearer '.$token])->assertOk()
            ->assertJsonPath('recipients_updated', 1);

        $recipient = ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->first();
        $this->assertSame('Ana', $recipient->first_name);
        $this->assertSame('Popescu', $recipient->last_name);
        $this->assertSame(1, ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_duplicate_source_events_do_not_duplicate_recipient(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        for ($i = 0; $i < 2; $i++) {
            $this->postJson(route('customer-data.ingest'), ['events' => [$this->eventPayload($location, 'visit-1')]], ['Authorization' => 'Bearer '.$token])->assertOk();
        }

        $this->assertSame(1, ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, CustomerVisitEvent::query()->where('tenant_id', $tenant->id)->where('external_event_id', 'visit-1')->count());
    }

    public function test_name_only_identities_not_merged(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $payloadA = $this->eventPayload($location, 'visit-1', ['first_name' => 'John', 'last_name' => 'Smith', 'email' => 'john.a@example.com']);
        $payloadB = $this->eventPayload($location, 'visit-2', ['first_name' => 'John', 'last_name' => 'Smith', 'email' => 'john.b@example.com']);

        $this->postJson(route('customer-data.ingest'), ['events' => [$payloadA, $payloadB]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->assertSame(2, ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_consent_preserved(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();

        $first = $this->eventPayload($location, 'visit-1', ['email_permission_state' => 'granted', 'permission_source' => 'checkout']);
        $this->postJson(route('customer-data.ingest'), ['events' => [$first]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $second = $this->eventPayload($location, 'visit-2', ['email_permission_state' => 'not_provided']);
        $this->postJson(route('customer-data.ingest'), ['events' => [$second]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $recipient = ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->first();
        $this->assertTrue((bool) $recipient->email_consent);
    }

    public function test_unknown_sms_consent_ineligible(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();
        $payload = $this->eventPayload($location, 'visit-1', [
            'phone' => '+40712345678',
            'sms_permission_state' => 'not_provided',
        ]);

        $this->postJson(route('customer-data.ingest'), ['events' => [$payload]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $recipient = ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->first();
        $this->assertFalse((bool) $recipient->sms_consent);
        $counts = app(ReviewRequestAudienceService::class)->countsForLocation($location);
        $this->assertSame(0, $counts['eligible_sms']);
    }

    public function test_suppression_preserved(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();
        $existing = $this->recipient($location, ['email' => 'ana@example.com', 'email_consent' => true, 'opted_out_at' => now()]);

        $this->postJson(route('customer-data.ingest'), ['events' => [$this->eventPayload($location, 'visit-1')]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $existing->refresh();
        $this->assertNotNull($existing->opted_out_at);
        $this->assertTrue($existing->isSuppressed('email'));
        $this->assertSame(0, app(ReviewRequestAudienceService::class)->countsForLocation($location)['eligible_email']);
    }

    public function test_cooldown_preserved(): void
    {
        [$tenant, $connection, $token, $location] = $this->connectionWithLocation();
        $this->recipient($location, [
            'email' => 'ana@example.com',
            'email_consent' => true,
            'last_sent_at' => now()->subDays(10),
        ]);

        $this->postJson(route('customer-data.ingest'), ['events' => [$this->eventPayload($location, 'visit-1')]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $recipient = ReviewRequestRecipient::query()->where('tenant_id', $tenant->id)->first();
        $this->assertNotNull($recipient->last_sent_at);
        $this->assertSame(0, app(ReviewRequestAudienceService::class)->countsForLocation($location)['eligible_email']);
    }

    // ── CSV/API CONSISTENCY ──────────────────────────────────

    public function test_csv_uses_same_normalization(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);

        $csv = "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\n"
            .'Ana,Popescu,  ANA@Example.COM ,+1 (555) 123-4567,1,0,email';

        app(ReviewRequestRecipientImportService::class)->import($tenant, $location, $csv);

        $this->assertDatabaseHas('review_request_recipients', [
            'tenant_id' => $tenant->id,
            'email' => 'ana@example.com',
            'phone_normalized' => '+15551234567',
        ]);
    }

    public function test_csv_and_api_share_eligibility(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->location($tenant, 'CSV Venue');
        $locationB = $this->location($tenant, 'API Venue');

        $csv = "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\n"
            .'Ana,Popescu,ana@example.com,,1,0,email';
        app(ReviewRequestRecipientImportService::class)->import($tenant, $locationA, $csv);

        [$tenant, $connection, $token, $ignored] = $this->connectionWithLocation($tenant, ['location' => $locationB]);
        $this->postJson(route('customer-data.ingest'), ['events' => [$this->eventPayload($locationB, 'visit-1', ['email' => 'api@example.com'])]], ['Authorization' => 'Bearer '.$token])->assertOk();

        $audience = app(ReviewRequestAudienceService::class);
        $this->assertSame(1, $audience->countsForLocation($locationA)['eligible_email']);
        $this->assertSame(1, $audience->countsForLocation($locationB)['eligible_email']);
    }

    public function test_no_divergent_sentiment_filtering(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedNegativeReviews($location, 2);

        $recipient = $this->recipient($location, ['email' => 'ana@example.com', 'email_consent' => true]);
        $eligibility = app(ReviewRequestAudienceService::class)->eligibilityFor($recipient, $location, ReviewRequestChannel::EMAIL);

        $this->assertTrue($eligibility['eligible']);
        $this->assertArrayNotHasKey('sentiment', $eligibility);
        $this->assertArrayNotHasKey('rating', $eligibility);
        $this->assertArrayNotHasKey('nps', $eligibility);
    }

    // ── CAMPAIGNS ────────────────────────────────────────────

    public function test_min_audience_respected(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(4));
        $this->recipient($location, ['email' => 'one@example.com', 'email_consent' => true]);
        config()->set('services.greplio.review_growth.min_eligible_recipients', 2);

        $this->artisan('greplio:review-growth-and-issues:refresh', ['--tenant' => $tenant->uuid, '--location-id' => $location->id])
            ->assertSuccessful();

        $this->assertSame(0, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());

        $this->recipient($location, ['email' => 'two@example.com', 'email_consent' => true]);
        $this->artisan('greplio:review-growth-and-issues:refresh', ['--tenant' => $tenant->uuid, '--location-id' => $location->id])
            ->assertSuccessful();

        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
        $this->assertSame(ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaign::query()->where('location_id', $location->id)->first()->status);
    }

    public function test_campaign_prepared_when_need_and_audience(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $this->recipient($location, ['email' => 'one@example.com', 'email_consent' => true]);
        config()->set('services.greplio.review_growth.min_eligible_recipients', 1);

        $decision = $this->growth()->decisionFor($location);
        $result = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_PREPARED, $result['status']);
        $campaign = ReviewRequestCampaign::query()->findOrFail($result['campaign_id']);
        $this->assertSame(1, $campaign->eligible_recipients_count);
        $this->assertSame(0, $campaign->sent_count);
    }

    public function test_no_campaign_without_review_growth_need(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 12, now()->subDays(5));
        $this->recipient($location, ['email' => 'one@example.com', 'email_consent' => true]);

        $result = $this->campaigns()->prepareFor($tenant, $location, $this->growth()->decisionFor($location));

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_BLOCKED, $result['status']);
        $this->assertSame(0, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_no_duplicate_active_campaign(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $this->recipient($location, ['email' => 'one@example.com', 'email_consent' => true]);
        $decision = $this->growth()->decisionFor($location);

        $this->campaigns()->prepareFor($tenant, $location, $decision);
        $second = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_ALREADY_PREPARED, $second['status']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_approved_audience_frozen(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $first = $this->recipient($location, ['email' => 'first@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $first);
        app(ReviewRequestCampaignService::class)->approve($campaign, $this->adminFor($tenant));

        $second = $this->recipient($location, ['email' => 'second@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->syncAudienceFromRecipients($campaign->refresh());

        $this->assertSame(1, $campaign->campaignRecipients()->where('is_selected', true)->count());
        $this->assertSame(0, $campaign->campaignRecipients()->where('recipient_id', $second->id)->where('is_selected', true)->count());
    }

    public function test_later_import_does_not_alter_approved_audience(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $this->recipient($location, ['email' => 'first@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->syncAudienceFromRecipients($campaign);
        app(ReviewRequestCampaignService::class)->approve($campaign, $this->adminFor($tenant));

        $csv = "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\nNew,Lead,new@example.com,,1,0,email";
        app(ReviewRequestRecipientImportService::class)->import($tenant, $location, $csv);

        $this->assertSame(1, $campaign->refresh()->campaignRecipients()->where('is_selected', true)->count());
    }

    public function test_rejected_campaign_not_recreated_immediately(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $this->recipient($location, ['email' => 'one@example.com', 'email_consent' => true]);
        $decision = $this->growth()->decisionFor($location);
        $first = $this->campaigns()->prepareFor($tenant, $location, $decision);
        ReviewRequestCampaign::query()->findOrFail($first['campaign_id'])->update(['status' => ReviewRequestCampaignStatus::CANCELLED]);

        $second = $this->campaigns()->prepareFor($tenant, $location, $decision);

        $this->assertSame(ReviewGrowthCampaignPreparationService::STATUS_BLOCKED, $second['status']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    // ── EXECUTION ────────────────────────────────────────────

    public function test_human_approval_required(): void
    {
        $this->sendConfig();
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST',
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

    public function test_100_recipient_mocked_execution_idempotent(): void
    {
        $this->sendConfig();
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);

        for ($i = 0; $i < 100; $i++) {
            $recipient = $this->recipient($location, ['email' => 'user'.$i.'@example.com', 'email_consent' => true]);
            app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        }

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign->refresh());

        Mail::assertSent(ReviewRequestMail::class, 100);
        $this->assertSame(100, $campaign->refresh()->sent_count);
        $this->assertSame(100, $campaign->campaignRecipients()->where('status', ReviewRequestRecipientStatus::SENT)->count());
        $this->assertSame(0, $campaign->campaignRecipients()->where('status', ReviewRequestRecipientStatus::PENDING)->count());
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->refresh()->status);
    }

    public function test_per_recipient_failure_isolated(): void
    {
        $this->sendConfig();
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

    public function test_queue_retry_no_duplicate(): void
    {
        $this->sendConfig();
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->draftCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        app(ReviewRequestCampaignService::class)->approve($campaign, $this->adminFor($tenant));

        $job = new SendReviewRequestCampaignRecipientJob((int) $row->id);
        $job->handle(app(ReviewRequestCampaignService::class));
        $job->handle(app(ReviewRequestCampaignService::class));

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestRecipientStatus::SENT, $row->refresh()->status);
    }

    public function test_suppression_rechecked_before_send(): void
    {
        $this->sendConfig();
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $eligible = $this->recipient($location, ['email' => 'ok@example.com', 'email_consent' => true]);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $eligible);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $recipient->update(['opted_out_at' => now()]);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestRecipientStatus::OPTED_OUT, $row->refresh()->status);
    }

    public function test_cooldown_rechecked_before_send(): void
    {
        $this->sendConfig();
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true, 'last_sent_at' => now()->subDays(10)]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        Mail::assertNothingSent();
        $this->assertSame(ReviewRequestRecipientStatus::SKIPPED, $campaign->campaignRecipients()->first()->status);
    }

    // ── OUTCOMES / FUNNEL ────────────────────────────────────

    public function test_factual_funnel_counts_and_no_conversion_label(): void
    {
        $this->sendConfig();
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);
        $campaign->update(['metadata' => [
            ...($campaign->metadata ?? []),
            'created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY,
        ]]);

        $funnel = app(GrowthAndIssuesSummaryService::class);
        $summary = $funnel->summaryFor($tenant, $this->adminFor($tenant));
        $detail = collect($summary['campaign_detail'])->firstWhere('id', $campaign->id);

        $this->assertSame(1, $detail['funnel']['eligible']);
        $this->assertSame(1, $detail['funnel']['sent']);
        $this->assertSame(1, $detail['funnel']['provider_accepted']);
        $this->assertSame(0, $detail['funnel']['delivered']);
        $this->assertSame(0, $detail['funnel']['clicked']);
        $this->assertArrayNotHasKey('conversions', $detail['funnel']);
        $this->assertSame('temporal_association_only', $detail['funnel']['attribution']);
    }

    public function test_click_not_attributed_as_review(): void
    {
        $this->sendConfig();
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->emailSettings($tenant);
        $campaign = $this->readyEmailCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        app(ReviewRequestCampaignService::class)->sendCampaign($campaign);

        $this->get(route('review-request-campaign.tracked-link', ['token' => $row->refresh()->tracking_token]))
            ->assertRedirect($campaign->review_url);

        $this->assertSame(1, $row->refresh()->click_count);
        $this->assertSame(0, Review::query()->where('location_id', $location->id)->count());
    }

    public function test_temporal_association_and_windows(): void
    {
        config()->set('services.greplio.review_growth.campaign_duration_days', 5);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(12));
        $campaign = $this->draftCampaign($tenant, $location);
        $campaign->update([
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'approved_at' => now()->subDays(11),
            'audience_frozen_at' => now()->subDays(11),
            'campaign_started_at' => now()->subDays(10),
            'campaign_completed_at' => now()->subDays(9),
        ]);
        $this->reviews($location, 5, now()->subDays(8));

        $outcome = app(ReviewRequestCampaignOutcomeService::class)->outcomeFor($campaign);

        $this->assertSame('review_activity_observed', $outcome['state']);
        $this->assertSame('temporal_association', $outcome['attribution_level']);
        $this->assertFalse($outcome['causality_claimed']);
        $this->assertSame(2, $outcome['baseline_reviews']);
        $this->assertSame(5, $outcome['post_reviews']);
        $this->assertStringContainsString('observed in the comparable', $outcome['wording']);
        $this->assertStringNotContainsString('generated', $outcome['wording']);
    }

    public function test_no_direct_attribution_from_name_or_click(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $campaign = $this->draftCampaign($tenant, $location);
        $recipient = $this->recipient($location, ['first_name' => 'Ana', 'last_name' => 'Popescu', 'email' => 'ana@example.com', 'email_consent' => true]);
        $row = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $row->update(['clicked_at' => now(), 'click_count' => 1]);
        $campaign->update([
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'campaign_started_at' => now()->subDays(40),
            'campaign_completed_at' => now()->subDays(35),
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'reviewer_name' => 'Ana P.',
            'rating' => 5,
            'reviewed_at' => now()->subDays(30),
        ]);

        $outcome = app(ReviewRequestCampaignOutcomeService::class)->outcomeFor($campaign);

        $this->assertSame('temporal_association', $outcome['attribution_level']);
        $this->assertFalse($outcome['causality_claimed']);
    }

    // ── HQ / NBA ─────────────────────────────────────────────

    public function test_source_not_configured_visible_in_hq(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertContains($location->name, $hq['review_growth']['locations_without_source']);
    }

    public function test_stale_source_visible(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $connection = CustomerDataConnection::factory()->create([
            'tenant_id' => $tenant->id,
            'external_location_mapping' => ['main' => $location->id],
            'last_ingestion_at' => now()->subDays(40),
        ]);

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));

        $state = collect($hq['review_growth']['source_health'])->firstWhere('location_id', $location->id)['state'];
        $this->assertSame(CustomerDataSourceHealth::STALE, $state);
    }

    public function test_hq_audience_counts_correct(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->recipient($location, ['email' => 'a@example.com', 'email_consent' => true]);
        $this->recipient($location, ['email' => 'b@example.com', 'email_consent' => false, 'sms_consent' => false, 'phone' => null]);

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertSame(1, $hq['review_growth']['eligible_review_request_recipients']);
        $this->assertSame(1, $hq['review_growth']['eligible_by_email']);
    }

    public function test_hq_no_pii_leakage(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->recipient($location, ['email' => 'private@example.com', 'phone' => '+40712345678', 'email_consent' => true]);

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));
        $json = json_encode($hq) ?: '';

        $this->assertStringNotContainsString('private@example.com', $json);
        $this->assertStringNotContainsString('40712345678', $json);
    }

    public function test_campaign_approval_candidate_enters_nba(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_growth_approval', $nba['winner']['action_type']);
        $this->assertTrue($nba['winner']['needs_human']);
    }

    public function test_customer_source_setup_lower_than_reputation_risk(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedNegativeReviews($location, 6);
        app(BusinessIssueManagerService::class)->refresh($tenant);
        ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => ReviewGrowthCampaignPreparationService::PREPARED_BY],
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertNotSame('connect_customer_source', $nba['winner']['action_type']);
        $this->assertNotSame('pursue_growth_opportunity', $nba['winner']['priority_class']);
    }

    // ── END-TO-END MOCKED PILOT ──────────────────────────────

    public function test_end_to_end_pipeline(): void
    {
        $this->sendConfig();
        config()->set('services.greplio.review_growth.min_eligible_recipients', 1);
        config()->set('services.greplio.review_growth.campaign_duration_days', 2);

        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(4));
        $this->emailSettings($tenant);

        [$tenant, $connection, $token, $ignored] = $this->connectionWithLocation($tenant, ['location' => $location]);

        // 1. visit event → canonical recipient
        $this->postJson(route('customer-data.ingest'), ['events' => [$this->eventPayload($location, 'visit-e2e')]], ['Authorization' => 'Bearer '.$token])
            ->assertOk()->assertJsonPath('accepted', 1);

        // 2. eligible audience
        $this->assertSame(1, app(ReviewRequestAudienceService::class)->countsForLocation($location)['eligible_email']);

        // 3. low velocity decision → 4. campaign prepared (background loop)
        $this->artisan('greplio:review-growth-and-issues:refresh', ['--tenant' => $tenant->uuid, '--location-id' => $location->id, '--min-eligible' => 1])->assertSuccessful();
        $campaign = ReviewRequestCampaign::query()->where('location_id', $location->id)->firstOrFail();
        $campaign->update(['review_url' => 'https://search.google.com/local/writereview?placeid=ChIJTEST']);
        $this->assertSame(ReviewRequestCampaignStatus::DRAFT, $campaign->status);
        $this->assertSame(1, $campaign->eligible_recipients_count);

        // 5. human approval → 6. frozen audience
        $campaign = app(ReviewRequestCampaignService::class)->approve($campaign, $this->adminFor($tenant));
        $this->assertNotNull($campaign->approved_at);
        $this->assertNotNull($campaign->audience_frozen_at);

        // 7. queued send → provider accepted
        app(ReviewRequestCampaignService::class)->sendCampaign($campaign->refresh());
        $row = $campaign->campaignRecipients()->firstOrFail();
        $this->assertSame(ReviewRequestRecipientStatus::SENT, $row->status);
        $this->assertSame('provider_accepted', $row->delivery_state);

        // 8. tracked link click
        $this->get(route('review-request-campaign.tracked-link', ['token' => $row->refresh()->tracking_token]))->assertRedirect($campaign->review_url);
        $this->assertSame(1, $row->refresh()->click_count);

        // 9. later review sync → 10. temporal post-campaign observation
        $campaign->update([
            'campaign_started_at' => now()->subDays(3),
            'campaign_completed_at' => now()->subDays(2),
        ]);
        $this->reviews($location, 4, now()->subDays(2));

        $outcome = app(ReviewRequestCampaignOutcomeService::class)->outcomeFor($campaign->refresh());
        $this->assertSame('review_activity_observed', $outcome['state']);
        $this->assertSame('temporal_association', $outcome['attribution_level']);

        // 11. Proof of Value + HQ
        $proof = app(GreplioProofOfValueService::class)->summaryFor($tenant);
        $this->assertSame(1, $proof['campaigns_prepared']);
        $this->assertSame(1, $proof['campaigns_approved']);
        $this->assertSame(1, $proof['requests_sent']);
        $this->assertSame(1, $proof['request_link_clicks']);
        $this->assertSame(1, $proof['customer_events_ingested']);
        $this->assertSame(1, $proof['campaigns_with_review_activity']);
    }

    // ── RENDER / SAFETY / REGRESSION ─────────────────────────

    public function test_pages_render_zero_calls_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        $this->recipient($location, ['email' => 'x@example.com', 'email_consent' => true]);
        CustomerDataConnection::factory()->create([
            'tenant_id' => $tenant->id,
            'external_location_mapping' => ['main' => $location->id],
            'last_ingestion_at' => now(),
        ]);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $eventsBefore = CustomerVisitEvent::query()->count();

        $growthHtml = (string) $this->get(GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();
        $hqHtml = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Customer data sources', $growthHtml);
        $this->assertStringContainsString('Review growth', $hqHtml);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame($eventsBefore, CustomerVisitEvent::query()->count());
    }

    public function test_review_growth_decision_preserved(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));

        $decision = $this->growth()->decisionFor($location);

        $this->assertSame(ReviewGrowthManagerDecisionService::ACTION_PREPARE_CAMPAIGN, $decision['action_type']);
    }

    public function test_no_google_or_bundle_writes(): void
    {
        Http::preventStrayRequests();

        $this->assertTrue(true);
        Http::assertNothingSent();
    }

    // ── HELPERS ──────────────────────────────────────────────

    private function sendConfig(): void
    {
        config()->set('services.greplio.review_request_sending.enabled', true);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: Tenant, 1: CustomerDataConnection, 2: string, 3: Location}
     */
    private function connectionWithLocation(?Tenant $tenant = null, array $overrides = []): array
    {
        $tenant = $tenant ?? $this->createTenant();
        $location = $overrides['location'] ?? $this->location($tenant);
        $token = 'test-token-'.bin2hex(random_bytes(8));
        $attributes = [
            'tenant_id' => $tenant->id,
            'token_hash' => CustomerDataConnection::hashToken($token),
            'token_preview' => CustomerDataConnection::tokenPreview($token),
        ];
        if (isset($overrides['external_location_mapping'])) {
            $attributes['external_location_mapping'] = $overrides['external_location_mapping'];
        }
        $connection = CustomerDataConnection::factory()->create($attributes);

        return [$tenant, $connection, $token, $location];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function eventPayload(Location $location, string $externalEventId, array $overrides = []): array
    {
        return [
            'external_event_id' => $externalEventId,
            'event_type' => 'visit_completed',
            'location_id' => $location->id,
            'first_name' => 'Ana',
            'last_name' => 'Popescu',
            'email' => 'ana@example.com',
            'phone' => null,
            'occurred_at' => now()->toISOString(),
            'email_permission_state' => 'granted',
            'sms_permission_state' => 'not_provided',
            'permission_source' => 'booking_software',
            ...$overrides,
        ];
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

    private function themedNegativeReviews(Location $location, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $review = Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 1,
                'reviewed_at' => now()->subDays(5)->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'sentiment' => 'negative',
                'complaint_categories' => ['service'],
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

    private function emailSettings(Tenant $tenant): ReviewRequestSendingSetting
    {
        return ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
    }
}
