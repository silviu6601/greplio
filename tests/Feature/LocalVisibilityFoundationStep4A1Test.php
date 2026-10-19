<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Jobs\Greplio\EvaluateLocalVisibilityActionJob;
use App\Jobs\Greplio\RunLocalVisibilitySnapshotForLocationJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\LocalVisibility\LocalVisibilityActionBridgeService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityEvidenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerAnalysisService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use App\Services\TenantPermissionService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Step 4A.1 — Local Visibility + Competitor Discovery Foundation.
 *
 * Covers the product foundation guards and behaviors that the page and scan
 * tests build on: feature gate, weekly bounded dispatch, per-location job
 * uniqueness/isolation, stable competitor identity (same-name collisions
 * never merge when place ids differ), empty/inactive/missing-coordinate
 * safety, and credentials-missing behavior. DataForSEO is mocked; zero paid
 * calls in tests.
 */
class LocalVisibilityFoundationStep4A1Test extends FeatureTest
{
    private const MAPS_ENDPOINT = 'https://api.dataforseo.test/v3/serp/google/maps/live/advanced';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('services.greplio.local_visibility.enabled', false);
        config()->set('services.greplio.local_visibility.tenant_allowlist', []);
        config()->set('services.greplio.local_visibility.max_terms_per_location', 5);
        config()->set('services.greplio.local_visibility.maps_live_depth', 100);
        config()->set('services.greplio.local_visibility.maps_live_zoom', '14z');
        config()->set('services.greplio.local_visibility.search_this_area', true);
        config()->set('services.greplio.local_visibility.search_places', false);
        config()->set('services.greplio.local_visibility.language_name', 'English');
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_empty_tenant_summary_is_safe(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);

        $summary = app(LocalVisibilitySummaryService::class)->summary($tenant, $user);

        $this->assertFalse($summary['measured']);
        $this->assertSame(0, $summary['tracked_searches']);
        $this->assertSame([], $summary['rows']);
        $this->assertSame([], $summary['competitors']);
        $this->assertNull($summary['average_observed_position']);
        Http::assertNothingSent();
    }

    public function test_inactive_locations_excluded_from_summary(): void
    {
        $tenant = $this->createTenant();
        $active = $this->visibilityLocation($tenant, status: LocationStatus::ACTIVE);
        $inactive = $this->visibilityLocation($tenant, 'Closed Branch', LocationStatus::INACTIVE);
        $this->term($active, 'bars jersey city');
        $this->term($inactive, 'closed branch search');

        $summary = app(LocalVisibilitySummaryService::class)->summary($tenant, $this->adminFor($tenant));

        $this->assertSame(1, $summary['tracked_searches']);
        $this->assertSame(['bars jersey city'], collect($summary['rows'])->pluck('search')->all());
        $this->assertSame(1, $summary['locations_total']);
        Http::assertNothingSent();
    }

    public function test_missing_coordinates_block_scan_without_provider_call(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $location->forceFill(['latitude' => null, 'longitude' => null])->save();
        $this->term($location, 'bars jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location);

        $this->assertSame('blocked', $result['status']);
        // Step 31B.1 — the location-truth gate runs first: a location with no
        // usable geography is an insufficient location context, and no provider
        // call is spent guessing where it is.
        $this->assertSame('location_context_INSUFFICIENT', $result['reason']);
        $this->assertSame(0, $result['provider_requests']);
        Http::assertNothingSent();
    }

    public function test_missing_provider_credentials_fail_safely_as_provider_error(): void
    {
        config()->set('services.dataforseo.login', null);
        config()->set('services.dataforseo.password', null);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'bars jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location);

        $this->assertSame(1, $result['failed']);
        $this->assertSame(0, $result['provider_requests']);
        $snapshot = LocationVisibilitySnapshot::query()
            ->where('location_id', $location->id)
            ->latest('searched_at')
            ->firstOrFail();
        $this->assertSame(LocationVisibilitySnapshot::STATUS_PROVIDER_ERROR, $snapshot->status);
        $this->assertFalse($snapshot->target_found);
        $this->assertNull($snapshot->target_position);
        Http::assertNothingSent();
    }

    public function test_same_business_name_with_different_place_ids_never_merges(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $termA = $this->term($location, 'bars jersey city');
        $termB = $this->term($location, 'lounge bar jersey city');

        $snapshotA = $this->snapshot($termA, found: true, position: 1);
        $snapshotB = $this->snapshot($termB, found: true, position: 1);

        foreach ([$snapshotA, $snapshotB] as $snapshot) {
            $this->createResult($snapshot, 1, (string) $location->name, 'target-place-id', isTarget: true);
            $this->createResult($snapshot, 2, 'Alpha Bar', 'place-alpha');
            // Same name "Beta Lounge" but a DIFFERENT stable place id per
            // observation — these must stay separate (each single-occurrence
            // and therefore not a candidate), never merged by name.
            $this->createResult($snapshot, 3, 'Beta Lounge', $snapshot->id === $snapshotA->id ? 'place-beta-1' : 'place-beta-2');
            // Name-only rows (no stable id) merge by normalized name as the
            // documented fallback.
            $this->createResult($snapshot, 4, 'Gamma Tavern');
        }

        $terms = collect([$termA, $termB]);
        $candidates = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, $terms);

        $this->assertSame(['Alpha Bar', 'Gamma Tavern'], $candidates->pluck('business_name')->values()->all());
        $this->assertSame(2, $candidates->count());
        $this->assertTrue($candidates->pluck('business_name')->doesntContain('Beta Lounge'));
    }

    public function test_competitor_recurrence_requires_two_observed_pairs(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $termA = $this->term($location, 'bars jersey city');
        $termB = $this->term($location, 'lounge bar jersey city');

        $snapshotA = $this->snapshot($termA, found: true, position: 1);
        $snapshotB = $this->snapshot($termB, found: true, position: 1);

        $this->createResult($snapshotA, 1, (string) $location->name, 'target-place-id', isTarget: true);
        $this->createResult($snapshotA, 2, 'Recurring Rival', 'place-recurring');
        $this->createResult($snapshotA, 3, 'One Off', 'place-one-off');
        $this->createResult($snapshotB, 1, (string) $location->name, 'target-place-id', isTarget: true);
        $this->createResult($snapshotB, 2, 'Recurring Rival', 'place-recurring');

        $candidates = app(LocalVisibilityEvidenceService::class)->competitorCandidates($location, collect([$termA, $termB]));

        $this->assertSame(['Recurring Rival'], $candidates->pluck('business_name')->values()->all());
        $this->assertSame(2, $candidates->first()['active_query_origin_pairs_seen']);
        $this->assertTrue($candidates->pluck('business_name')->doesntContain('One Off'));
    }

    public function test_feature_gate_disabled_weekly_command_dispatches_nothing(): void
    {
        config()->set('services.greplio.local_visibility.enabled', false);
        Queue::fake();

        $tenant = $this->createTenant();
        $this->visibilityLocation($tenant);

        $this->artisan('greplio:local-visibility:weekly')
            ->expectsOutputToContain('DISABLED')
            ->assertExitCode(0);

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_feature_gate_enabled_weekly_command_dispatches_bounded_location_jobs(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        Queue::fake();

        $tenant = $this->createTenant();
        config()->set('services.greplio.local_visibility.tenant_allowlist', [$tenant->uuid]);
        $eligible = $this->visibilityLocation($tenant, 'Eligible Spot');
        $noCoordinates = $this->visibilityLocation($tenant, 'No Coordinates');
        $noCoordinates->forceFill(['latitude' => null, 'longitude' => null])->save();
        $this->visibilityLocation($tenant, 'Closed Spot', LocationStatus::INACTIVE);

        $otherTenant = $this->createTenant();
        $this->visibilityLocation($otherTenant, 'Other Tenant Spot');

        $this->artisan('greplio:local-visibility:weekly')->assertExitCode(0);

        Queue::assertPushed(RunLocalVisibilitySnapshotForLocationJob::class, 1);
        Queue::assertPushed(fn (RunLocalVisibilitySnapshotForLocationJob $job): bool => $job->tenantId === (int) $tenant->id && $job->locationId === (int) $eligible->id);
        Queue::assertNotPushed(fn (RunLocalVisibilitySnapshotForLocationJob $job): bool => $job->tenantId === (int) $otherTenant->id);
        Http::assertNothingSent();
    }

    public function test_tenant_allowlist_limits_weekly_dispatch(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        config()->set('services.greplio.local_visibility.tenant_allowlist', ['not-a-real-tenant']);
        Queue::fake();

        $tenant = $this->createTenant();
        $this->visibilityLocation($tenant);

        $this->artisan('greplio:local-visibility:weekly')->assertExitCode(0);

        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_job_is_unique_and_tenant_location_scoped(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);

        $job = new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id);
        $other = new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id + 100);

        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame($job->uniqueId(), (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->uniqueId());
        $this->assertNotSame($job->uniqueId(), $other->uniqueId());
        $this->assertStringContainsString((string) $tenant->id, $job->uniqueId());
        $this->assertStringContainsString((string) $location->id, $job->uniqueId());
    }

    public function test_snapshot_job_hands_off_to_the_unique_action_pipeline(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        Http::fake([
            self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
                $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId()),
            ])),
        ]);
        Queue::fake();

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->profileSnapshot($location);

        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );

        Queue::assertPushed(fn (EvaluateLocalVisibilityActionJob $job): bool => $job->tenantId === (int) $tenant->id
            && $job->locationId === (int) $location->id);
    }

    public function test_a_pending_pipeline_run_suppresses_the_duplicate_dispatch(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        Http::fake([
            self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
                $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId()),
            ])),
        ]);
        Queue::fake();

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->profileSnapshot($location);

        /* Simulate an in-flight pipeline evaluation: the unique lock is held. */
        $pipeline = new EvaluateLocalVisibilityActionJob((int) $tenant->id, (int) $location->id);
        $lock = new UniqueLock(app(Cache::class));
        $this->assertTrue($lock->acquire($pipeline));

        try {
            (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->handle(
                app(LocalVisibilityScanService::class),
                app(LocalVisibilityMarketReferenceService::class),
                app(LocalVisibilityManagerDecisionService::class),
                app(LocalVisibilityManagerAnalysisService::class),
                app(LocalVisibilityActionBridgeService::class),
            );

            Queue::assertNotPushed(EvaluateLocalVisibilityActionJob::class);
        } finally {
            $lock->release($pipeline);
        }
    }

    public function test_job_gate_disabled_does_nothing(): void
    {
        config()->set('services.greplio.local_visibility.enabled', false);
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->profileSnapshot($location);

        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );

        $this->assertSame(0, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
        Http::assertNothingSent();
    }

    public function test_job_runs_bounded_scan_and_persists_evidence(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        Http::fake([
            self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
                $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId()),
            ])),
        ]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->profileSnapshot($location);

        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $location->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );

        $snapshots = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->get();
        $this->assertNotEmpty($snapshots);
        $this->assertLessThanOrEqual(10, $snapshots->count());
        $this->assertTrue($snapshots->every(fn (LocationVisibilitySnapshot $snapshot): bool => $snapshot->status === LocationVisibilitySnapshot::STATUS_SUCCESS));
        $this->assertGreaterThanOrEqual(1, LocationVisibilityResult::query()->whereIn('snapshot_id', $snapshots->pluck('id'))->count());
    }

    public function test_one_failing_location_does_not_fail_tenant(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        $tenant = $this->createTenant();
        $good = $this->visibilityLocation($tenant, 'Good Spot');
        $bad = $this->visibilityLocation($tenant, 'Bad Spot');
        $goodTerm = $this->term($good, 'bars jersey city');
        $badTerm = $this->term($bad, 'lounge bar jersey city');

        Http::fake([
            self::MAPS_ENDPOINT => function ($request) use ($goodTerm, $badTerm) {
                $keyword = (string) data_get($request->data(), '0.keyword');
                if ($keyword === $goodTerm->term) {
                    return Http::response($this->mapsResponse([$this->mapsItem(1, 'Good Spot', $this->placeId())]));
                }
                if ($keyword === $badTerm->term) {
                    return Http::response('provider exploded', 500);
                }

                throw new \LogicException('Unexpected keyword in test: '.$keyword);
            },
        ]);

        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $good->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );
        (new RunLocalVisibilitySnapshotForLocationJob((int) $tenant->id, (int) $bad->id))->handle(
            app(LocalVisibilityScanService::class),
            app(LocalVisibilityMarketReferenceService::class),
            app(LocalVisibilityManagerDecisionService::class),
            app(LocalVisibilityManagerAnalysisService::class),
            app(LocalVisibilityActionBridgeService::class),
        );

        $goodSnapshot = LocationVisibilitySnapshot::query()->where('location_id', $good->id)->first();
        $badSnapshot = LocationVisibilitySnapshot::query()->where('location_id', $bad->id)->first();

        $this->assertNotNull($goodSnapshot);
        $this->assertSame(LocationVisibilitySnapshot::STATUS_SUCCESS, $goodSnapshot->status);
        $this->assertNotNull($badSnapshot);
        $this->assertSame(LocationVisibilitySnapshot::STATUS_PROVIDER_ERROR, $badSnapshot->status);
        $this->assertFalse($badSnapshot->target_found);
        $this->assertNull($badSnapshot->target_position);
    }

    public function test_scan_makes_no_google_or_bundle_http_writes(): void
    {
        Http::fake([
            self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
                $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId()),
            ])),
        ]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'bars jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), '/v3/serp/google/maps/live/advanced'));
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function visibilityLocation(Tenant $tenant, ?string $name = null, string $status = LocationStatus::ACTIVE): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Rooftop At Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'status' => $status,
            'address_line_1' => '1 Exchange Place',
            'formatted_address' => '1 Exchange Place, Jersey City, NJ',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => $this->placeId(),
            'feature_id' => '0x1:0xtarget',
            'last_verified_at' => now(),
        ]);

        return $location;
    }

    private function placeId(): string
    {
        return 'ChIJS41uHKlQwokRw7d-cj2eWew';
    }

    private function profileSnapshot(Location $location): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 3625,
            'primary_category' => 'Lounge bar',
            'additional_categories' => ['Restaurant'],
            'address' => $location->formatted_address,
            'synced_at' => now(),
        ]);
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

    private function snapshot(
        LocationVisibilityTerm $term,
        bool $found,
        ?int $position,
        string $origin = 'near_premises',
    ): LocationVisibilitySnapshot {
        $originType = $origin === 'market_reference' ? 'location_name' : 'location_coordinate';
        $originLabel = $origin === 'market_reference'
            ? 'market_reference:location_name:Jersey City,New Jersey,United States'
            : 'near_premises:location_coordinate:40.7157003,-74.0337627,14z';

        return LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $term->tenant_id,
            'location_id' => $term->location_id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHours(1),
            'search_origin_latitude' => $origin === 'near_premises' ? 40.7157003 : null,
            'search_origin_longitude' => $origin === 'near_premises' ? -74.0337627 : null,
            'search_origin_label' => $originLabel,
            'target_found' => $found,
            'target_position' => $position,
            'result_count' => 1,
            'metadata' => [
                'origin_role' => $origin,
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
    ): LocationVisibilityResult {
        return LocationVisibilityResult::factory()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'place_id' => $placeId,
            'rating_value' => 4.5,
            'votes_count' => 100,
            'is_target' => $isTarget,
            'metadata' => ['metric_source' => 'provider_reported_google_maps_result'],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function mapsResponse(array $items): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [[
                'id' => 'task-uuid',
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'cost' => 0.002,
                'result_count' => count($items),
                'result' => [[
                    'keyword' => 'bars jersey city',
                    'type' => 'maps',
                    'check_url' => 'https://google.com/maps/search/test',
                    'datetime' => '2026-08-31 12:00:00 +00:00',
                    'se_results_count' => count($items),
                    'items_count' => count($items),
                    'items' => $items,
                ]],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapsItem(int $position, string $title, ?string $placeId = null): array
    {
        return [
            'type' => 'maps_search',
            'rank_group' => $position,
            'rank_absolute' => $position,
            'title' => $title,
            'place_id' => $placeId,
            'feature_id' => $placeId !== null ? '0x1:0x'.strtolower((string) $placeId) : null,
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
            'rating' => ['value' => 4.2, 'votes_count' => 3625, 'rating_max' => 5],
            'address' => '1 Exchange Place, Jersey City, NJ',
        ];
    }
}
