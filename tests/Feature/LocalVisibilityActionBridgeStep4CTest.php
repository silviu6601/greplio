<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Jobs\Greplio\RunLocalVisibilitySnapshotForLocationJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerAnalysisService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 4C — Visibility Action Bridge.
 *
 * The bridge routes a deterministic visibility recommendation to the
 * EXISTING owning manager without duplicating work, without AI, without
 * provider calls, and without external writes. Content Manager remains the
 * final authority on whether a post is actually needed.
 */
class LocalVisibilityActionBridgeStep4CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.local_visibility.enabled', false);
        config()->set('services.greplio.local_visibility.ai_manager_enabled', false);
        config()->set('services.greplio.local_visibility.ai_failure_cooldown_hours', 24);
        config()->set('services.greplio.local_visibility.max_terms_per_location', 5);
        config()->set('services.greplio.local_visibility.market_references', [
            'jersey city' => 'Jersey City,New Jersey,United States',
        ]);
        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_bridge_consumes_deterministic_recommendation_type(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $decision = $this->decision($location);

        $route = $this->bridge()->routeFor($location, $decision, allowWrites: false);

        $this->assertSame($decision['recommendation_type'], $route['recommendation_type']);
        $this->assertSame(LocalVisibilityActionBridgeService::OWNER_CONTENT_MANAGER, $route['action_owner']);
    }

    public function test_ai_prose_never_controls_routing(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $decision = $this->decision($location);
        $decision['ai'] = ['summary' => 'You should buy paid ads and change your category.']; // display-only prose

        $route = $this->bridge()->routeFor($location, $decision, allowWrites: false);

        $this->assertSame(LocalVisibilityActionBridgeService::OWNER_CONTENT_MANAGER, $route['action_owner']);
        $this->assertSame(LocalVisibilityManagerDecisionService::RECOMMENDATION_CONTENT_RELEVANCE_OPPORTUNITY, $route['recommendation_type']);
        $this->assertNotSame('paid_ads', $route['action_type']);
    }

    public function test_existing_manager_draft_prevents_new_post(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $prepared = $this->managerPreparedPost($location);
        $before = LocationSeoSuggestion::query()->count();

        $route = $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_ALREADY_HANDLED, $route['action_state']);
        $this->assertSame((int) $prepared->id, $route['target_resource_id']);
        $this->assertTrue($route['already_handled']);
        $this->assertSame($before, LocationSeoSuggestion::query()->count());
    }

    public function test_existing_manual_draft_prevents_new_work(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'ready',
            'title' => 'Manual draft',
        ]);

        $route = $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_DEFERRED, $route['action_state']);
        $this->assertTrue($route['deferred']);
        $this->assertSame(0, LocationSeoSuggestion::query()->where('metadata->source', 'local_visibility')->count());
    }

    public function test_scheduled_content_prevents_new_work(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'scheduled',
            'title' => 'Scheduled post',
        ]);

        $route = $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_DEFERRED, $route['action_state']);
        $this->assertSame(0, LocationSeoSuggestion::query()->where('metadata->source', 'local_visibility')->count());
    }

    public function test_recent_confirmed_post_prevents_new_slot(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 10,
            'latest_post_at' => now()->subDays(5),
            'days_since_latest_post' => 5,
            'synced_at' => now()->addSeconds(5),
        ]);

        $route = $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_MONITOR, $route['action_state']);
        $this->assertSame(0, LocationSeoSuggestion::query()->where('metadata->source', 'local_visibility')->count());
    }

    public function test_slot_covered_never_claims_visibility_resolved(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $this->managerPreparedPost($location);

        $route = $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $this->assertStringContainsString('retained for a later eligible content cycle', $route['action_reason']);
        $this->assertStringNotContainsString('fixed', strtolower($route['action_reason']));
    }

    public function test_eligible_slot_creates_one_grounded_candidate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $decision = $this->decision($location);

        $route = $this->bridge()->routeFor($location, $decision, allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_QUEUED, $route['action_state']);
        $this->assertNotNull($route['target_resource_id']);
        $candidate = LocationSeoSuggestion::query()->findOrFail((int) $route['target_resource_id']);
        $this->assertSame('google_post', $candidate->suggestion_type);
        $this->assertSame('suggested', $candidate->status);
        $this->assertSame('local_visibility', $candidate->metadata['source']);
        $this->assertSame('local_visibility_action_bridge', $candidate->metadata['created_by']);
        $this->assertSame($route['visibility_fingerprint'], $candidate->metadata['visibility']['visibility_fingerprint']);
    }

    public function test_candidate_is_intent_not_keyword_stuffing(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $candidate = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('metadata->source', 'local_visibility')
            ->firstOrFail();
        $text = strtolower($candidate->title.' '.$candidate->summary.' '.$candidate->reason);

        $this->assertStringNotContainsString('bars jersey city', $text);
        $this->assertStringNotContainsString('seo', $text);
        $this->assertStringNotContainsString('rank', $text);
        $this->assertStringNotContainsString('the junto', $text);
        $this->assertStringNotContainsString('because', $text);
        $this->assertStringNotContainsString('will improve', $text);
    }

    public function test_equivalent_candidate_deduped_and_rerun_zero_duplicates(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $decision = $this->decision($location);

        $first = $this->bridge()->routeFor($location, $decision, allowWrites: true);
        $second = $this->bridge()->routeFor($location, $decision, allowWrites: true);

        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('metadata->source', 'local_visibility')->count());
        $this->assertSame(LocalVisibilityActionBridgeService::STATE_ALREADY_HANDLED, $second['action_state']);
        $this->assertSame($first['target_resource_id'], $second['target_resource_id']);
    }

    public function test_new_fingerprint_supersedes_old_candidate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        // Market position changes materially (#31 -> #5).
        $term = LocationVisibilityTerm::query()->where('location_id', $location->id)->where('term', 'bars jersey city')->firstOrFail();
        $snapshot = LocationVisibilitySnapshot::query()
            ->where('tracked_term_id', $term->id)
            ->where('metadata->origin_role', 'market_reference')
            ->latest('searched_at')
            ->firstOrFail();
        $snapshot->forceFill(['target_found' => true, 'target_position' => 5])->save();

        $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('metadata->source', 'local_visibility')->where('status', 'dismissed')->count());
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('metadata->source', 'local_visibility')->whereIn('status', ['suggested'])->count());
    }

    public function test_resolved_issue_supersedes_deferred_candidate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('metadata->source', 'local_visibility')->where('status', 'suggested')->count());

        // New observations: rooftop-only terms strong at both origins, no
        // weak market term -> recommendation becomes monitor.
        $weak = LocationVisibilityTerm::query()->where('location_id', $location->id)->where('term', 'bars jersey city')->firstOrFail();
        $weak->forceFill(['is_active' => false])->save();

        $this->bridge()->routeFor($location, $this->decision($location), allowWrites: true);

        $this->assertSame(0, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('metadata->source', 'local_visibility')->whereIn('status', ['suggested', 'planned', 'needs_verification'])->count());
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('metadata->source', 'local_visibility')->where('status', 'dismissed')->count());
    }

    public function test_recently_dismissed_candidate_not_recreated(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $decision = $this->decision($location);
        $fingerprint = $this->bridge()->routeFor($location, $decision, allowWrites: true)['visibility_fingerprint'];
        $candidate = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('metadata->source', 'local_visibility')
            ->firstOrFail();
        $candidate->forceFill(['status' => 'dismissed'])->save();

        $route = $this->bridge()->routeFor($location, $decision, allowWrites: true);
        $this->assertSame(LocalVisibilityActionBridgeService::STATE_DEFERRED, $route['action_state']);
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('metadata->source', 'local_visibility')->count());
        $this->assertNotSame($candidate->id, $route['target_resource_id'] ?? null);
    }

    public function test_tenant_and_location_isolation(): void
    {
        $tenantA = $this->createTenant();
        $locationA = $this->openSlotFixture($tenantA);
        $this->bridge()->routeFor($locationA, $this->decision($locationA), allowWrites: true);

        $tenantB = $this->createTenant();
        $locationB = $this->openSlotFixture($tenantB);
        $routeB = $this->bridge()->routeFor($locationB, $this->decision($locationB), allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_QUEUED, $routeB['action_state']);
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenantB->id)->where('metadata->source', 'local_visibility')->count());
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $tenantA->id)->where('metadata->source', 'local_visibility')->count());
    }

    public function test_review_growth_route_safe_and_sends_nothing(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $decision = $this->decision($location);
        $decision['recommendation_type'] = LocalVisibilityManagerDecisionService::RECOMMENDATION_REVIEW_GROWTH_OPPORTUNITY;
        $before = ReviewRequestCampaignRecipient::query()->count();

        $route = $this->bridge()->routeFor($location, $decision, allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_FUTURE_OWNER_NOT_AVAILABLE, $route['action_state']);
        $this->assertSame($before, ReviewRequestCampaignRecipient::query()->count());
        Http::assertNothingSent();
    }

    public function test_profile_route_does_not_modify_gbp(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $decision = $this->decision($location);
        $decision['recommendation_type'] = LocalVisibilityManagerDecisionService::RECOMMENDATION_PROFILE_COMPLETENESS_OPPORTUNITY;
        $before = ExternalLocationIdentity::query()->count();

        $route = $this->bridge()->routeFor($location, $decision, allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_NEEDS_HUMAN, $route['action_state']);
        $this->assertTrue($route['needs_human']);
        $this->assertSame($before, ExternalLocationIdentity::query()->count());
    }

    public function test_category_route_requires_human_review(): void
    {
        $tenant = $this->createTenant();
        $location = $this->openSlotFixture($tenant);
        $decision = $this->decision($location);
        $decision['recommendation_type'] = LocalVisibilityManagerDecisionService::RECOMMENDATION_CATEGORY_REVIEW_REQUIRED;

        $route = $this->bridge()->routeFor($location, $decision, allowWrites: true);

        $this->assertSame(LocalVisibilityActionBridgeService::STATE_NEEDS_HUMAN, $route['action_state']);
        $this->assertSame(LocalVisibilityActionBridgeService::OWNER_HUMAN, $route['action_owner']);
        $this->assertTrue($route['needs_human']);
    }

    public function test_page_render_action_state_truthful_and_zero_bridge_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $this->managerPreparedPost($location);
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $before = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->count();

        $html = (string) $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        /*
         * Step 31B/C — the portfolio page renders the canonical per-location
         * state only; internal bridge wording ("Action state", "already
         * handled") belongs to the service, never the customer page.
         */
        $this->assertStringContainsString('Rooftop At Exchange Place', $html);
        $this->assertStringNotContainsString('Action state', $html);
        $this->assertStringNotContainsString('already handled', $html);
        $this->assertSame($before, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->count());
        Http::assertNothingSent();
    }

    public function test_dashboard_remains_concise_without_duplicate_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $this->managerPreparedPost($location);
        $user = $this->adminFor($tenant);

        $brief = app(GreplioManagerBriefService::class)->briefFor($tenant, $user);

        $this->assertTrue($brief['metrics']['visibility_signal_present']);
        $this->assertNotSame('suggestions', $brief['next_opportunity']['link'] ?? null);
        $this->assertStringNotContainsString('Local visibility opportunity', $brief['next_opportunity']['text'] ?? '');
    }

    public function test_unchanged_fingerprint_background_chain_zero_ai(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        config()->set('services.greplio.local_visibility.ai_manager_enabled', true);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $decision = $this->decision($location);
        $fingerprint = app(LocalVisibilityManagerAnalysisService::class)
            ->fingerprint(app(LocalVisibilityManagerAnalysisService::class)->evidencePacket($location, $decision));
        LocalVisibilityManagerAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'decision_fingerprint' => $fingerprint,
            'status' => LocalVisibilityManagerAnalysis::STATUS_ACCEPTED,
            'generated_at' => now(),
        ]);

        Http::fake();
        $this->bridge()->routeFor($location, $decision, allowWrites: true);
        Http::assertNothingSent();
    }

    public function test_failed_fingerprint_cooldown_prevents_hammering(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        config()->set('services.greplio.local_visibility.ai_manager_enabled', true);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $decision = $this->decision($location);
        $analysis = app(LocalVisibilityManagerAnalysisService::class);
        $fingerprint = $analysis->fingerprint($analysis->evidencePacket($location, $decision));
        LocalVisibilityManagerAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'decision_fingerprint' => $fingerprint,
            'status' => LocalVisibilityManagerAnalysis::STATUS_FAILED,
            'failure_code' => 'provider_unknown',
            'generated_at' => now(),
        ]);

        Http::fake();
        $job = new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id);
        $job->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            $analysis,
            $this->bridge(),
        );
        Http::assertNotSent(fn ($request): bool => str_contains((string) $request->url(), 'deepseek'));
    }

    public function test_weekly_chain_never_calls_ai_on_unchanged_fingerprint(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        config()->set('services.greplio.local_visibility.ai_manager_enabled', true);
        $tenant = $this->createTenant();
        $location = $this->rooftopFixture($tenant);
        $decision = $this->decision($location);
        $analysis = app(LocalVisibilityManagerAnalysisService::class);
        $fingerprint = $analysis->fingerprint($analysis->evidencePacket($location, $decision));
        LocalVisibilityManagerAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'decision_fingerprint' => $fingerprint,
            'status' => LocalVisibilityManagerAnalysis::STATUS_ACCEPTED,
            'generated_at' => now(),
        ]);

        Http::fake(['https://api.dataforseo.test/v3/serp/google/maps/live/advanced' => Http::response($this->mapsResponse())]);
        $job = new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id);
        $job->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            $analysis,
            $this->bridge(),
        );

        Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), '/v3/serp/google/maps/live/advanced'));
        Http::assertNotSent(fn ($request): bool => str_contains((string) $request->url(), 'deepseek'));
    }

    private function bridge(): LocalVisibilityActionBridgeService
    {
        return app(LocalVisibilityActionBridgeService::class);
    }

    private function decision(Location $location): array
    {
        return app(LocalVisibilityManagerDecisionService::class)->decisionFor($location);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function visibilityLocation(Tenant $tenant): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop At Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'address_line_1' => '1 Exchange Place',
            'formatted_address' => '1 Exchange Place, Jersey City, NJ',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);
    }

    private function placeId(): string
    {
        return 'ChIJS41uHKlQwokRw7d-cj2eWew';
    }

    private function term(Location $location, string $term): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => LocationVisibilityTerm::SOURCE_EXPLICIT,
            'metadata' => [
                'provenance' => 'test fixture provenance',
                'intent_class' => app(LocationVisibilityTermService::class)->classifyIntent($term, $location),
            ],
        ]);
    }

    /**
     * RoofTop-like dual-origin fixture with an OPEN content slot (no SEO
     * snapshot, no drafts) so the bridge may create a candidate.
     */
    private function openSlotFixture(Tenant $tenant): Location
    {
        $location = $this->visibilityLocation($tenant);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => $this->placeId(),
            'last_verified_at' => now(),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 3627,
            'primary_category' => 'Lounge bar',
            'additional_categories' => ['Restaurant'],
            'website' => 'https://rooftopxp.com',
            'phone' => '+1551-256-7850',
            'work_hours' => ['timetable' => []],
            'description' => 'Rooftop lounge.',
            'address' => $location->formatted_address,
            'synced_at' => now(),
        ]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(60),
            'days_since_latest_post' => 60,
            'synced_at' => now(),
        ]);
        // A safe existing content candidate so Content Manager's normal
        // rules can say a post is actually needed (final authority).
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'Weekend at the rooftop',
            'generated_at' => now(),
        ]);
        $this->dualSnapshots($this->term($location, 'bars jersey city'), near: 1, market: 31, previousMarket: 29, competitors: true);
        $this->dualSnapshots($this->term($location, 'rooftop bar jersey city'), near: 1, market: 1);

        return $location;
    }

    private function rooftopFixture(Tenant $tenant): Location
    {
        return $this->openSlotFixture($tenant);
    }

    private function dualSnapshots(
        LocationVisibilityTerm $term,
        int $near,
        int $market,
        ?int $previousMarket = null,
        bool $competitors = false,
    ): void {
        if ($previousMarket !== null) {
            $previous = $this->snapshot($term, 'market_reference', found: true, position: $previousMarket, hoursAgo: 25);
            $this->createResult($previous, $previousMarket, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);
        }
        $nearSnapshot = $this->snapshot($term, 'near_premises', found: true, position: $near, hoursAgo: 2);
        $marketSnapshot = $this->snapshot($term, 'market_reference', found: true, position: $market, hoursAgo: 1);
        $this->createResult($nearSnapshot, $near, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);
        $this->createResult($marketSnapshot, $market, 'Rooftop At Exchange Place', $this->placeId(), isTarget: true);

        if ($competitors) {
            $this->createResult($marketSnapshot, 1, 'The Junto: Attic Bar', 'place-junto', rating: 4.4, votes: 242);
            $this->createResult($marketSnapshot, 2, 'Pint', 'place-pint', rating: 4.4, votes: 466);
            $this->createResult($marketSnapshot, 3, 'No 75 Cocktail Bar', 'place-no75', rating: 4.2, votes: 44);
        }
    }

    private function snapshot(
        LocationVisibilityTerm $term,
        string $originRole,
        bool $found,
        ?int $position,
        int $hoursAgo,
    ): LocationVisibilitySnapshot {
        $originType = $originRole === 'market_reference' ? 'location_name' : 'location_coordinate';
        $originLabel = $originRole === 'market_reference'
            ? 'market_reference:location_name:Jersey City,New Jersey,United States'
            : 'near_premises:location_coordinate:40.7157003,-74.0337627,14z';

        return LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $term->tenant_id,
            'location_id' => $term->location_id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHours($hoursAgo),
            'search_origin_latitude' => $originRole === 'near_premises' ? 40.7157003 : null,
            'search_origin_longitude' => $originRole === 'near_premises' ? -74.0337627 : null,
            'search_origin_label' => $originLabel,
            'target_found' => $found,
            'target_position' => $position,
            'result_count' => 1,
            'metadata' => [
                'origin_role' => $originRole,
                'origin_type' => $originType,
                'origin_label' => $originLabel,
            ],
        ]);
    }

    private function createResult(
        LocationVisibilitySnapshot $snapshot,
        int $position,
        string $name,
        ?string $placeId = null,
        bool $isTarget = false,
        ?float $rating = null,
        ?int $votes = null,
    ): LocationVisibilityResult {
        return LocationVisibilityResult::factory()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'place_id' => $placeId,
            'rating_value' => $rating,
            'votes_count' => $votes,
            'is_target' => $isTarget,
            'metadata' => ['metric_source' => 'provider_reported_google_maps_result'],
        ]);
    }

    private function managerPreparedPost(Location $location): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'title' => 'Prepared manager post',
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
            'metadata' => [
                'manager' => ['prepared_by' => 'greplio_content_manager'],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapsResponse(): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [[
                'id' => 'task-uuid',
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'cost' => 0.002,
                'result_count' => 1,
                'result' => [[
                    'keyword' => 'bars jersey city',
                    'type' => 'maps',
                    'check_url' => 'https://google.com/maps/search/test',
                    'datetime' => '2026-08-31 12:00:00 +00:00',
                    'se_results_count' => 1,
                    'items_count' => 1,
                    'items' => [[
                        'type' => 'maps_search',
                        'rank_group' => 1,
                        'rank_absolute' => 1,
                        'title' => 'Rooftop At Exchange Place',
                        'place_id' => $this->placeId(),
                        'latitude' => 40.7157003,
                        'longitude' => -74.0337627,
                        'rating' => ['value' => 4.2, 'votes_count' => 3627, 'rating_max' => 5],
                        'address' => '1 Exchange Place, Jersey City, NJ',
                    ]],
                ]],
            ]],
        ];
    }
}
