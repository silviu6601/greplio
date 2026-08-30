<?php

namespace Tests\Feature;

use App\Dto\LocalVisibilitySearchData;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Order;
use App\Models\Review;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\LocalVisibility\DataForSeoLocalVisibilityProvider;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Step 4A — Local Visibility & Competitor Evidence Foundation.
 *
 * Proves: normalized provider evidence, no raw DataForSEO shape in domain
 * code, tenant/location isolation, grounded term provenance, deterministic
 * search origin, target matching (place-id first, never name-only),
 * not-found semantics, append-only history, safe provider failures, no AI,
 * no Google writes, no recurring scheduler, and no regressions to Content
 * Manager / Reviews / Profile Health / Dashboard / billing. DataForSEO is
 * mocked; no paid provider calls in tests.
 */
class LocalVisibilityStep4ATest extends FeatureTest
{
    private const MAPS_ENDPOINT = 'https://api.dataforseo.test/v3/serp/google/maps/live/advanced';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('services.greplio.local_visibility.max_terms_per_location', 3);
        config()->set('services.greplio.local_visibility.maps_live_depth', 100);
        config()->set('services.greplio.local_visibility.maps_live_zoom', '17z');
        config()->set('services.greplio.local_visibility.search_this_area', true);
        config()->set('services.greplio.local_visibility.search_places', false);
        config()->set('services.greplio.local_visibility.language_name', 'English');
        // Location::factory() would otherwise dispatch the auto-setup sync
        // job, which is unrelated to Step 4A and would hit DataForSEO.
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_provider_response_normalized_into_domain_objects(): void
    {
        Http::fake([
            self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
                $this->mapsItem(1, 'First Result', 'place-1', rating: ['value' => 4.8, 'votes_count' => 321, 'rating_max' => 5]),
                $this->mapsItem(2, 'Second Result', 'place-2'),
            ])),
        ]);

        $provider = app(DataForSeoLocalVisibilityProvider::class);
        $search = $provider->search('rooftop bar jersey city', 40.7157003, -74.0337627);

        $this->assertInstanceOf(LocalVisibilitySearchData::class, $search);
        $this->assertSame('dataforseo', $search->provider);
        $this->assertSame(40.7157003, $search->originLatitude);
        $this->assertSame(2, count($search->results));
        $this->assertSame(1, $search->results[0]->position);
        $this->assertSame('First Result', $search->results[0]->businessName);
        $this->assertSame('place-1', $search->results[0]->placeId);
        $this->assertSame(4.8, $search->results[0]->ratingValue);
        $this->assertSame(321, $search->results[0]->votesCount);
        $this->assertSame(5, $search->results[0]->ratingMax);
        $this->assertSame('local_search_result', $search->results[0]->resultType);
        $this->assertSame('task-uuid', $search->taskId);
        $this->assertSame('https://google.com/maps/search/rooftop+bar', $search->checkUrl);
    }

    public function test_business_domain_does_not_depend_on_raw_dataforseo_shape(): void
    {
        Http::fake([
            self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
                $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId(), featureId: '0x1:0x2'),
            ])),
        ]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $snapshot = $this->profileSnapshot($location);
        $term = $this->term($location, 'rooftop bar jersey city', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY, $snapshot->id);

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['provider_requests']);
        $this->assertSame(1, $result['target_found_count']);
        $snapshotRow = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertNotNull($snapshotRow);
        // Raw provider response keys never reach persistence.
        $this->assertArrayNotHasKey('items', $snapshotRow->metadata ?? []);
        $this->assertArrayNotHasKey('status_code', $snapshotRow->metadata ?? []);
        $stored = LocationVisibilityResult::query()->where('snapshot_id', $snapshotRow->id)->get();
        $this->assertCount(1, $stored);
        $this->assertSame('Rooftop At Exchange Place', $stored->first()->business_name);
        $this->assertSame('0x1:0x2', $stored->first()->feature_id);
    }

    public function test_tenant_isolation(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other Business')]))]);

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = $this->visibilityLocation($tenantA);
        $this->term($locationA, 'term a');
        $locationB = $this->visibilityLocation($tenantB);
        $this->term($locationB, 'term b');

        app(LocalVisibilityScanService::class)->scan($tenantA, $locationA, [], 3);

        $this->assertSame(1, LocationVisibilitySnapshot::query()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(0, LocationVisibilitySnapshot::query()->where('tenant_id', $tenantB->id)->count());
        $this->assertSame(1, LocationVisibilityResult::query()->whereHas('snapshot', fn ($query) => $query->where('tenant_id', $tenantA->id))->count());
        $this->assertSame(0, LocationVisibilityResult::query()->whereHas('snapshot', fn ($query) => $query->where('tenant_id', $tenantB->id))->count());
    }

    public function test_location_isolation(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other Business')]))]);

        $tenant = $this->createTenant();
        $locationA = $this->visibilityLocation($tenant);
        $this->term($locationA, 'term a');
        $locationB = $this->visibilityLocation($tenant, 'Second Location');

        app(LocalVisibilityScanService::class)->scan($tenant, $locationA, [], 3);

        $this->assertSame(1, LocationVisibilitySnapshot::query()->where('location_id', $locationA->id)->count());
        $this->assertSame(0, LocationVisibilitySnapshot::query()->where('location_id', $locationB->id)->count());
        $this->assertSame(0, LocationVisibilityResult::query()->whereHas('snapshot', fn ($query) => $query->where('location_id', $locationB->id))->count());
    }

    public function test_tracked_term_provenance_required(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $snapshot = $this->profileSnapshot($location);

        $derived = app(LocationVisibilityTermService::class)->deriveTerms($location);

        $this->assertNotEmpty($derived);
        foreach ($derived as $row) {
            $this->assertNotSame('', $row['source_type']);
            $this->assertStringContainsString('Derived from', $row['provenance']);
        }
        $this->assertLessThanOrEqual(3, count($derived));
        $this->assertSame((int) $snapshot->id, $derived[0]['source_id']);
    }

    public function test_unsupported_term_rejected(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        // A grounded snapshot exists, but only unsupported generic overrides
        // were supplied — the scan must not invent work.
        $this->profileSnapshot($location);

        Http::fake();

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, ['near me', 'best nearby'], 3);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('no_tracked_terms', $result['reason']);
        $this->assertSame(0, $result['provider_requests']);
        Http::assertNothingSent();
    }

    public function test_deterministic_search_origin_uses_location_coordinates(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other Business')]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant, coordinates: ['latitude' => 40.7157003, 'longitude' => -74.0337627]);
        $this->term($location, 'rooftop bar jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== self::MAPS_ENDPOINT) {
                return false;
            }
            $coordinate = $request->data()[0]['location_coordinate'] ?? '';

            return str_starts_with($coordinate, '40.7157003,-74.0337627,17z');
        });

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertSame('40.7157003', (string) $snapshot->search_origin_latitude);
        $this->assertSame('-74.0337627', (string) $snapshot->search_origin_longitude);
        $this->assertStringStartsWith('near_premises:location_coordinate:40.7157003,-74.0337627', (string) $snapshot->search_origin_label);
        $this->assertSame('near_premises', $snapshot->metadata['origin_role'] ?? null);
        $this->assertSame('location_coordinate', $snapshot->metadata['origin_type'] ?? null);
    }

    public function test_exact_place_id_match_preferred(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Competitor A', 'place-other-1'),
            $this->mapsItem(2, 'Competitor B', 'place-other-2'),
            $this->mapsItem(3, 'Rooftop At Exchange Place', $this->placeId()),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['target_found_count']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertTrue((bool) $snapshot->target_found);
        $this->assertSame(3, (int) $snapshot->target_position);
        $this->assertSame('exact_place_id', $snapshot->metadata['match_method'] ?? null);
        $target = LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->where('is_target', true)->first();
        $this->assertNotNull($target);
        $this->assertSame(3, (int) $target->position);
    }

    public function test_fallback_matching_never_uses_business_name_alone(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            // Same name, completely different address/street — must NOT match.
            $this->mapsItem(1, 'Rooftop At Exchange Place', 'place-other', address: '999 Harbor Blvd, Hoboken, NJ'),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant, address: '1 Exchange Place, Jersey City, NJ');
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(0, $result['target_found_count']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertFalse((bool) $snapshot->target_found);
        $this->assertNull($snapshot->target_position);
        $this->assertSame(0, LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->where('is_target', true)->count());
    }

    public function test_fallback_match_with_name_and_address_evidence(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Rooftop At Exchange Place', 'place-other', address: '1 Exchange Place, Jersey City, NJ'),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant, address: '1 Exchange Place, Jersey City, NJ');
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['target_found_count']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertTrue((bool) $snapshot->target_found);
        $this->assertSame(1, (int) $snapshot->target_position);
        $this->assertSame('name_and_address_or_coordinates', $snapshot->metadata['match_method'] ?? null);
    }

    public function test_not_found_stored_explicitly_without_fabricated_position(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Competitor A', 'place-other-1'),
            $this->mapsItem(2, 'Competitor B', 'place-other-2'),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['target_not_found_count']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertFalse((bool) $snapshot->target_found);
        $this->assertNull($snapshot->target_position);
        $this->assertSame(2, (int) $snapshot->result_count);
    }

    public function test_local_result_positions_and_identifiers_retained(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Competitor A', 'place-a', featureId: '0x1:0xa', rating: ['value' => 4.7, 'votes_count' => 812, 'rating_max' => 5]),
            $this->mapsItem(2, 'Competitor B', 'place-b', featureId: '0x1:0xb', rating: ['value' => 4.3, 'votes_count' => 327, 'rating_max' => 5]),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $rows = LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->orderBy('position')->get();
        $this->assertCount(2, $rows);
        $this->assertSame([1, 2], $rows->pluck('position')->all());
        $this->assertSame(['place-a', 'place-b'], $rows->pluck('place_id')->all());
        $this->assertSame(['0x1:0xa', '0x1:0xb'], $rows->pluck('feature_id')->all());
        $this->assertSame(4.7, (float) $rows[0]->rating_value);
        $this->assertSame(812, (int) $rows[0]->votes_count);
    }

    public function test_ratings_and_review_counts_are_nullable_safe(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'No Rating Business', 'place-x', address: '5 Main St, Testville'),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $row = LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->first();
        $this->assertNull($row->rating_value);
        $this->assertNull($row->votes_count);
        $this->assertNull($row->rating_max);
        $this->assertNull($row->latitude);
        $this->assertNull($row->longitude);
    }

    public function test_own_rating_truth_remains_canonical_profile_data(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Competitor A', 'place-other', rating: ['value' => 4.9, 'votes_count' => 9000, 'rating_max' => 5]),
            $this->mapsItem(2, 'Rooftop At Exchange Place', $this->placeId(), rating: ['value' => 4.2, 'votes_count' => 3625, 'rating_max' => 5]),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $profile = $this->profileSnapshot($location, ['rating' => 4.2, 'review_count' => 3625]);
        $this->term($location, 'rooftop bar jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $profile->refresh();
        $this->assertSame(4.2, (float) $profile->rating);
        $this->assertSame(3625, (int) $profile->review_count);
        $this->assertSame(1, BusinessProfileSnapshot::query()->where('location_id', $location->id)->count());

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $target = LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->where('is_target', true)->first();
        $this->assertSame(4.2, (float) $target->rating_value);
    }

    public function test_competitor_metric_source_explicit(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Competitor A', 'place-other', rating: ['value' => 4.8, 'votes_count' => 812, 'rating_max' => 5]),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $row = LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->first();
        $this->assertSame('provider_reported_google_maps_result', $row->metadata['metric_source'] ?? null);
    }

    public function test_snapshot_history_is_append_only(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other Business')]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');
        $service = app(LocalVisibilityScanService::class);

        $service->scan($tenant, $location, [], 3);
        $service->scan($tenant, $location, [], 3);

        $this->assertSame(2, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
        $this->assertSame(2, LocationVisibilityResult::query()->whereHas('snapshot', fn ($query) => $query->where('location_id', $location->id))->count());
        $snapshots = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->orderBy('id')->get();
        $this->assertNotSame((int) $snapshots[0]->id, (int) $snapshots[1]->id);
    }

    public function test_no_ai_calls_and_no_google_writes_during_visibility_scan(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other Business')]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(0, $result['text_ai_calls']);
        $this->assertSame(0, $result['image_ai_calls']);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::MAPS_ENDPOINT);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'openai') || str_contains($request->url(), 'deepseek'));
    }

    public function test_scoped_command_refuses_unsafe_global_run(): void
    {
        Http::fake();

        $this->artisan('greplio:local-visibility:scan')
            ->expectsOutputToContain('Refusing to run without explicit tenant scope')
            ->assertExitCode(1);

        $tenant = $this->createTenant();
        $this->artisan('greplio:local-visibility:scan', ['--tenant-id' => $tenant->id])
            ->expectsOutputToContain('A single explicit location is required')
            ->assertExitCode(1);

        Http::assertNothingSent();
    }

    public function test_provider_error_is_safe(): void
    {
        $response = $this->mapsResponse([]);
        data_set($response, 'tasks.0.status_code', 40401);
        data_set($response, 'tasks.0.status_message', 'Task failed.');
        Http::fake([self::MAPS_ENDPOINT => Http::response($response)]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['failed']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertSame('provider_error', $snapshot->status);
        $this->assertSame('provider_error', $snapshot->error_class);
        $this->assertStringNotContainsString('dataforseo-login', (string) $snapshot->error_summary);
        $this->assertSame(0, LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->count());
    }

    public function test_provider_timeout_is_safe(): void
    {
        Http::fake([self::MAPS_ENDPOINT => fn () => throw new ConnectionException('Connection timed out.')]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['failed']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertSame(LocationVisibilitySnapshot::STATUS_TIMEOUT, $snapshot->status);
        $this->assertSame('The visibility provider did not respond in time.', $snapshot->error_summary);
    }

    public function test_malformed_result_is_safe(): void
    {
        $response = $this->mapsResponse([]);
        data_set($response, 'tasks.0.result.0.items', 'not-an-array');
        Http::fake([self::MAPS_ENDPOINT => Http::response($response)]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['failed']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertSame(LocationVisibilitySnapshot::STATUS_MALFORMED, $snapshot->status);
        $this->assertStringContainsString('invalid result items shape', (string) $snapshot->error_summary);
    }

    public function test_empty_result_is_safe(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame(1, $result['terms_checked']);
        $this->assertSame(0, $result['target_found_count']);
        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $this->assertSame(LocationVisibilitySnapshot::STATUS_EMPTY, $snapshot->status);
        $this->assertFalse((bool) $snapshot->target_found);
        $this->assertNull($snapshot->target_position);
        $this->assertSame(0, (int) $snapshot->result_count);
    }

    public function test_inactive_location_excluded_without_provider_call(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant, status: 'inactive');
        $this->term($location, 'rooftop bar jersey city');

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('location_not_active', $result['reason']);
        $this->assertSame(0, $result['provider_requests']);
        $this->assertSame(0, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
        Http::assertNothingSent();
    }

    public function test_scan_without_grounded_categories_is_zero_work(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame('blocked', $result['status']);
        $this->assertSame('no_tracked_terms', $result['reason']);
        $this->assertSame(0, $result['provider_requests']);
        Http::assertNothingSent();
    }

    public function test_dry_run_makes_zero_provider_requests(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $snapshot = $this->profileSnapshot($location);
        $this->term($location, 'rooftop bar jersey city', LocationVisibilityTerm::SOURCE_GREPLIO_PRIMARY_CATEGORY, $snapshot->id);

        $result = app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3, dryRun: true);

        $this->assertSame(1, $result['terms_checked']);
        $this->assertSame(0, $result['provider_requests']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, LocationVisibilitySnapshot::query()->where('location_id', $location->id)->count());
        Http::assertNothingSent();
    }

    public function test_no_recurring_scheduler_registered_for_local_visibility(): void
    {
        $scheduleSource = file_get_contents(base_path('routes/console.php'));
        $this->assertStringNotContainsString('greplio:local-visibility:scan', $scheduleSource);
    }

    public function test_manual_work_and_content_manager_unchanged(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other Business')]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->profileSnapshot($location);
        $this->term($location, 'rooftop bar jersey city');

        $decisionBefore = app(GoogleContentManagerDecisionService::class)->needsContent($location);
        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);
        $decisionAfter = app(GoogleContentManagerDecisionService::class)->needsContent($location);

        $this->assertSame($decisionBefore['state'], $decisionAfter['state']);
        $this->assertSame($decisionBefore['content_needed'], $decisionAfter['content_needed']);
        $this->assertSame(0, LocationSeoSuggestion::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_reviews_and_profile_health_and_billing_unchanged(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([$this->mapsItem(1, 'Other Business')]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $profile = $this->profileSnapshot($location);
        $this->term($location, 'rooftop bar jersey city');

        $reviewCountBefore = Review::query()->where('tenant_id', $tenant->id)->count();
        $billingBefore = [
            Subscription::query()->count(),
            Order::query()->count(),
            Transaction::query()->count(),
        ];

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $this->assertSame($reviewCountBefore, Review::query()->where('tenant_id', $tenant->id)->count());
        $profile->refresh();
        $this->assertSame(4.2, (float) $profile->rating);
        $this->assertSame($billingBefore, [
            Subscription::query()->count(),
            Order::query()->count(),
            Transaction::query()->count(),
        ]);
    }

    public function test_command_scan_runs_and_reports_zero_ai_calls(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Rooftop At Exchange Place', $this->placeId()),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        $this->artisan('greplio:local-visibility:scan', [
            '--tenant-id' => $tenant->id,
            '--location-id' => $location->id,
        ])
            ->expectsOutputToContain('TEXT_AI_CALLS: 0 · IMAGE_AI_CALLS: 0')
            ->assertExitCode(0);
    }

    public function test_paid_results_are_excluded_from_local_evidence(): void
    {
        Http::fake([self::MAPS_ENDPOINT => Http::response($this->mapsResponse([
            $this->mapsItem(1, 'Sponsored Result', 'place-paid', type: 'maps_paid_item'),
            $this->mapsItem(2, 'Rooftop At Exchange Place', $this->placeId()),
        ]))]);

        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->term($location, 'rooftop bar jersey city');

        app(LocalVisibilityScanService::class)->scan($tenant, $location, [], 3);

        $snapshot = LocationVisibilitySnapshot::query()->where('location_id', $location->id)->first();
        $rows = LocationVisibilityResult::query()->where('snapshot_id', $snapshot->id)->orderBy('position')->get();
        // Paid/maps_paid_item rows are excluded from local evidence and can
        // never claim the target; only organic local results are stored.
        $this->assertCount(1, $rows);
        $this->assertSame('local_search_result', $rows[0]->result_type);
        $this->assertSame(2, (int) $rows[0]->position);
        $this->assertTrue((bool) $rows[0]->is_target);
    }

    private function visibilityLocation(Tenant $tenant, ?string $name = null, string $status = 'active', string|array $address = [], array $coordinates = []): Location
    {
        $addressLine = is_array($address) ? ($address['address_line_1'] ?? '1 Exchange Place') : $address;
        $location = Location::factory()->create(array_filter([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Rooftop At Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'status' => $status,
            'address_line_1' => $addressLine,
            'formatted_address' => is_array($address) && isset($address['formatted_address'])
                ? $address['formatted_address']
                : $addressLine.', Jersey City, NJ',
            'latitude' => $coordinates['latitude'] ?? 40.7157003,
            'longitude' => $coordinates['longitude'] ?? -74.0337627,
        ], fn (mixed $value): bool => $value !== null));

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

    private function profileSnapshot(Location $location, array $overrides = []): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create(array_merge([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 3625,
            'primary_category' => 'Lounge bar',
            'additional_categories' => ['Restaurant'],
            'address' => $location->formatted_address,
            'synced_at' => now(),
        ], $overrides));
    }

    private function term(Location $location, string $term, string $sourceType = LocationVisibilityTerm::SOURCE_EXPLICIT, ?int $sourceId = null, bool $active = true): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'is_active' => $active,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function mapsResponse(array $items): array
    {
        return [
            'version' => '0.1.0',
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'time' => '0.07 sec.',
            'cost' => 0.05,
            'tasks_count' => 1,
            'tasks_error' => 0,
            'tasks' => [[
                'id' => 'task-uuid',
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'time' => '0.07 sec.',
                'cost' => 0.05,
                'result_count' => count($items),
                'result' => [[
                    'keyword' => 'rooftop bar jersey city',
                    'type' => 'maps',
                    'se_domain' => 'google.com',
                    'location_code' => 2840,
                    'language_code' => 'en',
                    'check_url' => 'https://google.com/maps/search/rooftop+bar',
                    'datetime' => '2026-08-30 12:00:00 +00:00',
                    'se_results_count' => count($items),
                    'items_count' => count($items),
                    'items' => $items,
                ]],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $rating
     * @return array<string, mixed>
     */
    private function mapsItem(
        int $position,
        string $title,
        ?string $placeId = null,
        ?string $featureId = null,
        ?string $address = null,
        ?array $rating = null,
        string $type = 'maps_search',
    ): array {
        $item = [
            'type' => $type,
            'rank_group' => $position,
            'rank_absolute' => $position,
            'title' => $title,
            'place_id' => $placeId,
            'feature_id' => $featureId,
            'address' => $address,
            'category' => 'Lounge bar',
        ];

        if ($rating !== null) {
            $item['rating'] = $rating;
        }

        return array_filter($item, fn (mixed $value): bool => $value !== null);
    }
}
