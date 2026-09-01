<?php

namespace Tests\Feature;

use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReputationSource;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\SetupGoLive;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\ReputationSourceLocation;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\ReputationSources\GreplioMultiSourceReputationService;
use App\Services\Greplio\ReputationSources\MultiSourceReviewSyncService;
use App\Services\Greplio\ReviewProviders\ReviewSourceRegistry;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 14A — Multi-Source Reputation Intelligence V1.
 *
 * Canonical provider abstraction + capabilities, source-location mapping,
 * idempotent background sync, normalization, source metrics without blended
 * ratings, cross-source issue evidence, HQ/proof/trust integration, reviews
 * source filter, portfolio cycle integration, and render safety. Google
 * behavior preserved; external sources read/intelligence first. Provider
 * calls mocked; no live writes.
 */
class GreplioMultiSourceReputationStep14ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.reputation_sources.yelp.enabled', true);
        config()->set('services.greplio.reputation_sources.yelp.api_key', 'test-yelp-key');
        config()->set('services.greplio.reputation_sources.fake.enabled', true);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
        Mail::fake();
    }

    // ── PROVIDER ABSTRACTION ────────────────────────────────

    public function test_google_behavior_preserved_and_capabilities_explicit(): void
    {
        $registry = app(ReviewSourceRegistry::class);

        $this->assertSame(ReputationSource::GOOGLE, $registry->sourceFor('dataforseo'));
        $this->assertContains('can_reply', $registry->capabilitiesFor('dataforseo'));
        $this->assertContains('can_report_review', $registry->capabilitiesFor('dataforseo'));

        $yelpCapabilities = $registry->capabilitiesFor('yelp');
        $this->assertContains('can_read_reviews', $yelpCapabilities);
        $this->assertNotContains('can_reply', $yelpCapabilities);
        $this->assertNotContains('can_publish_content', $yelpCapabilities);
    }

    public function test_read_only_provider_supported_without_write(): void
    {
        $provider = app(ReviewSourceRegistry::class)->providerFor('yelp');
        $this->assertFalse($provider->supportsReplyPublishing());
    }

    public function test_unsupported_provider_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(ReviewSourceRegistry::class)->providerFor('facebook');
    }

    // ── LOCATION MAPPING ────────────────────────────────────

    public function test_valid_mapping_and_tenant_isolation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'fake',
            'external_location_id' => 'fake-business-1',
            'status' => 'matched',
        ]);

        $this->assertDatabaseHas('reputation_source_locations', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'fake',
            'status' => 'matched',
        ]);

        $other = $this->createTenant();
        $this->assertSame(0, ReputationSourceLocation::query()->where('tenant_id', $other->id)->count());
    }

    public function test_ambiguous_mapping_needs_confirmation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'yelp',
            'external_location_id' => 'ambiguous-business',
            'status' => 'needs_confirmation',
        ]);

        $result = app(MultiSourceReviewSyncService::class)->syncForLocation($tenant, $location, 'yelp');
        $this->assertSame('not_configured', $result['status']);
        $this->assertSame(0, Review::query()->where('tenant_id', $tenant->id)->count());
    }

    // ── SYNC ────────────────────────────────────────────────

    public function test_fake_source_sync_normalizes_and_is_idempotent(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'fake',
            'external_location_id' => 'fake-business-1',
            'status' => 'matched',
        ]);
        $service = app(MultiSourceReviewSyncService::class);

        $first = $service->syncForLocation($tenant, $location, 'fake');
        $second = $service->syncForLocation($tenant, $location, 'fake');

        $this->assertSame('completed', $first['status']);
        $this->assertGreaterThanOrEqual(2, $first['created']);
        $this->assertSame(0, $second['created']);
        $this->assertGreaterThanOrEqual(2, $second['updated']);
        $review = Review::query()->where('tenant_id', $tenant->id)->first();
        $this->assertSame('fake', $review->source);
        $this->assertSame('fake-business-1', $review->source_location_id);
        $this->assertNotNull($review->first_seen_at);
        $this->assertNotNull($review->last_seen_at);
        $this->assertNull($review->source_removed_at);
    }

    public function test_yelp_sync_mocked_http_and_metrics(): void
    {
        Http::fake([
            'api.yelp.com/v3/businesses/yelp-1/reviews*' => Http::response([
                'reviews' => [[
                    'id' => 'yelp-review-1',
                    'url' => 'https://www.yelp.com/biz/yelp-1',
                    'text' => 'Waited too long for service.',
                    'rating' => 2,
                    'time_created' => now()->subDays(2)->toIso8601String(),
                    'user' => ['name' => 'Jordan L.'],
                ]],
            ], 200),
            'api.yelp.com/v3/businesses/yelp-1*' => Http::response(['rating' => 3.7, 'review_count' => 42], 200),
        ]);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'yelp',
            'external_location_id' => 'yelp-1',
            'external_url' => 'https://www.yelp.com/biz/yelp-1',
            'status' => 'matched',
        ]);

        $result = app(MultiSourceReviewSyncService::class)->syncForLocation($tenant, $location, 'yelp');

        $this->assertSame('completed', $result['status']);
        $this->assertSame(1, $result['created']);
        $review = Review::query()->where('tenant_id', $tenant->id)->where('source', 'yelp')->firstOrFail();
        $this->assertSame('yelp-review-1', $review->external_review_id);
        $this->assertSame(2, $review->rating);
        $this->assertSame('Waited too long for service.', $review->review_text);
        $this->assertSame('yelp', $review->source);

        $metrics = app(GreplioMultiSourceReputationService::class)->locationReputation($tenant, $location);
        $yelpRow = collect($metrics['sources'])->firstWhere('source', 'yelp');
        $this->assertSame(1, $yelpRow['total_reviews']);
        $this->assertSame(2.0, $yelpRow['rating']);
    }

    public function test_yelp_auth_failure_bounded_and_google_continues(): void
    {
        Http::fake([
            'api.yelp.com/*' => Http::response([], 401),
        ]);
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'yelp',
            'external_location_id' => 'yelp-1',
            'status' => 'matched',
        ]);

        $result = app(MultiSourceReviewSyncService::class)->syncForLocation($tenant, $location, 'yelp');

        $this->assertSame('failed', $result['status']);
        $mapping = ReputationSourceLocation::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('auth_failure', $mapping->last_error_code);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::SOURCE_CONNECTION_FAILED]);
        // Google reviews unaffected (no google reviews created by this call).
        $this->assertSame(0, Review::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_sync_retry_no_duplicate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'fake',
            'external_location_id' => 'fake-business-1',
            'status' => 'matched',
        ]);
        $service = app(MultiSourceReviewSyncService::class);
        $service->syncForLocation($tenant, $location, 'fake');
        $service->syncForLocation($tenant, $location, 'fake');
        $service->syncForLocation($tenant, $location, 'fake');

        $this->assertSame(2, Review::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(2, Review::query()->where('tenant_id', $tenant->id)->distinct('external_review_id')->count('external_review_id'));
    }

    // ── CROSS-SOURCE ISSUES ─────────────────────────────────

    public function test_same_normalized_issue_across_sources_dedupes_and_updates(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        // Google evidence (dataforseo provider, source google)
        for ($i = 0; $i < 2; $i++) {
            $googleReview = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'provider_slug' => 'dataforseo',
                'source' => 'google',
                'reviewed_at' => now()->subDays(4)->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $googleReview->id,
                'sentiment' => 'negative',
                'complaint_categories' => ['wait_time'],
                'analyzed_at' => now(),
            ]);
        }
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->where('issue_type', 'wait_time')->firstOrFail();
        $this->assertSame('single_source', $issue->metadata['cross_source_status']);

        // External evidence (fake source) — same theme, same location.
        for ($i = 0; $i < 2; $i++) {
            $externalReview = Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'provider_slug' => 'fake',
                'source' => 'fake',
                'reviewed_at' => now()->subDays(2)->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $externalReview->id,
                'sentiment' => 'negative',
                'complaint_categories' => ['wait_time'],
                'analyzed_at' => now(),
            ]);
        }
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $issue->refresh();
        $this->assertSame(1, BusinessIssue::query()->where('tenant_id', $tenant->id)->where('issue_type', 'wait_time')->count());
        $this->assertSame('multi_source_confirmed', $issue->metadata['cross_source_status']);
        $this->assertArrayHasKey('google', $issue->evidence_sources);
        $this->assertArrayHasKey('fake', $issue->evidence_sources);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::MULTI_SOURCE_ISSUE_OBSERVED]);
    }

    public function test_serious_single_source_issue_still_works(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'fake',
            'source' => 'fake',
            'reviewed_at' => now()->subDays(2),
        ]);
        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'sentiment' => 'negative',
            'complaint_categories' => ['discrimination'],
            'analyzed_at' => now(),
        ]);

        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $this->assertSame(1, BusinessIssue::query()->where('tenant_id', $tenant->id)->where('issue_type', 'discrimination')->count());
    }

    // ── METRICS / DIVERGENCE ────────────────────────────────

    public function test_no_blended_rating_and_missing_metrics_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);

        $reputation = app(GreplioMultiSourceReputationService::class)->locationReputation($tenant, $location);

        $this->assertTrue($reputation['no_blended_rating']);
        $this->assertSame(0, $reputation['sources_configured']);
        $this->assertSame('google', $reputation['sources'][0]['source']);
    }

    public function test_source_divergence_detected(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.5,
            'review_count' => 120,
            'synced_at' => now(),
        ]);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'yelp',
            'external_location_id' => 'yelp-1',
            'status' => 'active',
            'last_success_at' => now(),
        ]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'source' => 'yelp', 'provider_slug' => 'yelp', 'rating' => 3, 'reviewed_at' => now()->subDays(2)]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'source' => 'yelp', 'provider_slug' => 'yelp', 'rating' => 4, 'reviewed_at' => now()->subDays(3)]);

        $reputation = app(GreplioMultiSourceReputationService::class)->locationReputation($tenant, $location);

        $this->assertNotEmpty($reputation['source_divergence']);
        $this->assertSame('Reputation differs materially across sources.', $reputation['source_divergence'][0]['wording']);
        $this->assertSame(4.5, $reputation['source_divergence'][0]['google_rating']);
        $this->assertSame(3.5, $reputation['source_divergence'][0]['source_rating']);
    }

    // ── HQ / PROOF / TRUST / RENDER ─────────────────────────

    public function test_hq_multi_source_and_proof_factual(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'fake',
            'external_location_id' => 'fake-business-1',
            'status' => 'matched',
        ]);
        app(MultiSourceReviewSyncService::class)->syncForLocation($tenant, $location, 'fake');

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));
        $this->assertArrayHasKey('multi_source', $hq);
        $this->assertGreaterThanOrEqual(1, $hq['multi_source']['sources_connected']);
        $this->assertTrue($hq['multi_source']['no_blended_rating']);

        $proof = app(GreplioProofOfValueService::class)->summaryFor($tenant);
        $this->assertGreaterThanOrEqual(1, $proof['external_reviews_observed']);
        $this->assertTrue($proof['no_external_causation_claim']);
    }

    public function test_no_trust_event_per_fetched_review(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationSourceLocation::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'fake',
            'external_location_id' => 'fake-business-1',
            'status' => 'matched',
        ]);
        app(MultiSourceReviewSyncService::class)->syncForLocation($tenant, $location, 'fake');

        $syncEvents = GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('resource_type', 'reputation_source_location')->count();
        $this->assertLessThanOrEqual(2, $syncEvents);
    }

    public function test_pages_render_zero_calls_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();
        $setupHtml = (string) $this->get(SetupGoLive::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Reputation across sources', $html);
        $this->assertStringContainsString('External review sources', $setupHtml);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    // ── HELPERS ─────────────────────────────────────────────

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
}
