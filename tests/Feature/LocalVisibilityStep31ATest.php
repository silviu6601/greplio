<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Http\Controllers\Greplio\LocalVisibilityArchiveDownloadController;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\LocalVisibility\LocalVisibilityIntelligenceEngine;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMetricsService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

/**
 * Step 31A — deterministic measurement truth + shadow Local Visibility
 * intelligence. No provider or AI call happens outside the mocked router.
 */
class LocalVisibilityStep31ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_data_state_is_deterministic_and_never_invented(): void
    {
        [$tenant] = $this->actor();
        $metrics = app(LocalVisibilityMetricsService::class);

        $neverMeasured = $this->location($tenant, 'Never Measured');
        $this->assertSame(LocalVisibilityMetricsService::DATA_NOT_MEASURED, $metrics->forLocation($neverMeasured)['data_state']);
        $this->assertSame(LocalVisibilityMetricsService::VISIBILITY_NOT_ENOUGH_DATA, $metrics->visibilityState($metrics->forLocation($neverMeasured)));

        $thin = $this->location($tenant, 'Thin Sample');
        $term = $this->term($thin);
        /* One successful observation is not enough to describe a pattern. */
        $this->snapshot($thin, $term, ['target_found' => true, 'target_position' => 3]);
        $thinMetrics = $metrics->forLocation($thin);
        $this->assertSame(LocalVisibilityMetricsService::DATA_INSUFFICIENT, $thinMetrics['data_state']);
        $this->assertSame(1, $thinMetrics['observations_count']);
        $this->assertNull($thinMetrics['searches'][0]['average_position']);

        $strong = $this->location($tenant, 'Strong Location');
        $strongTerm = $this->term($strong);
        foreach ([1, 2, 1, 4] as $position) {
            $this->snapshot($strong, $strongTerm, ['target_found' => true, 'target_position' => $position, 'searched_at' => now()->subDays(2)]);
        }
        $strongMetrics = $metrics->forLocation($strong);
        $this->assertSame(LocalVisibilityMetricsService::DATA_FRESH, $strongMetrics['data_state']);
        $this->assertSame(LocalVisibilityMetricsService::VISIBILITY_STRONG, $metrics->visibilityState($strongMetrics));
        $this->assertSame(4, $strongMetrics['observations_count']);
        $this->assertSame(3, $strongMetrics['top_3_observations']);
        $this->assertSame(2.0, $strongMetrics['searches'][0]['average_position']);

        /* Old data with enough observations is NEEDS_REFRESH, not invented. */
        LocationVisibilityTerm::query()->whereKey($strongTerm->id)->update(['created_at' => now()->subMonth()]);
        LocationVisibilitySnapshot::query()->where('location_id', $strong->id)
            ->update(['searched_at' => now()->subDays(30)]);
        $staleMetrics = $metrics->forLocation($strong);
        $this->assertSame(LocalVisibilityMetricsService::DATA_STALE, $staleMetrics['data_state']);
        $this->assertSame(LocalVisibilityMetricsService::VISIBILITY_NEEDS_REFRESH, $metrics->visibilityState($staleMetrics));
    }

    public function test_competitors_are_bounded_to_recurring_observed_businesses(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $term = $this->term($location);

        foreach (range(1, 3) as $index) {
            $snapshot = $this->snapshot($location, $term, ['target_found' => true, 'target_position' => 5]);

            LocationVisibilityResult::query()->create([
                'snapshot_id' => $snapshot->id,
                'position' => 1,
                'business_name' => 'Recurring Competitor',
                'rating_value' => 4.5,
                'votes_count' => 900,
            ]);
            LocationVisibilityResult::query()->create([
                'snapshot_id' => $snapshot->id,
                'position' => 2,
                'business_name' => (string) $location->name,
            ]);
        }

        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);

        $this->assertCount(1, $metrics['competitors']);
        $this->assertSame('Recurring Competitor', $metrics['competitors'][0]['name']);
        $this->assertSame(3, $metrics['competitors'][0]['occurrences']);
        $this->assertSame(4.5, $metrics['competitors'][0]['rating']);
        $this->assertSame(900, $metrics['competitors'][0]['review_count']);
    }

    public function test_insufficient_locations_never_pay_for_an_invented_analysis(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Thin Sample');
        $this->term($location);
        $this->snapshot($location, null, ['target_found' => true, 'target_position' => 2]);

        $calls = 0;
        $this->mockRouter(null, $calls);

        $result = app(LocalVisibilityIntelligenceEngine::class)->analyze($location);

        $this->assertSame(LocalVisibilityIntelligenceEngine::STATUS_OK, $result['status']);
        $this->assertSame('Not enough measured data yet', $result['payload']['headline']);
        $this->assertSame([], $result['payload']['what_i_found']);
        $this->assertSame(LocalVisibilityIntelligenceEngine::ACTION_REFRESH_MEASUREMENTS, $result['payload']['recommended_next_step']['action_type']);
        $this->assertSame(0, $calls);
    }

    public function test_an_unchanged_measurement_set_reuses_the_stored_analysis(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $term = $this->term($location);

        foreach ([1, 2, 1, 3] as $position) {
            $this->snapshot($location, $term, ['target_found' => true, 'target_position' => $position]);
        }

        $calls = 0;
        $this->mockRouter($this->structuredAnalysis(), $calls);

        $engine = app(LocalVisibilityIntelligenceEngine::class);
        $metrics = app(LocalVisibilityMetricsService::class)->forLocation($location);
        $fingerprint = $engine->fingerprint($metrics);

        $first = $engine->analyze($location, $metrics, true);
        $this->assertSame(1, $calls);
        $this->assertSame('Rooftop searches are strong near your business.', $first['payload']['headline']);

        $this->assertTrue($engine->storedIsCurrent($location, $fingerprint));
        $this->assertSame(1, $calls, 'Reusing a stored analysis must not call the provider again.');
    }

    public function test_a_provider_failure_keeps_the_last_good_analysis(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $term = $this->term($location);

        foreach ([1, 2, 1, 3] as $position) {
            $this->snapshot($location, $term, ['target_found' => true, 'target_position' => $position]);
        }

        $calls = 0;
        $this->mockRouter($this->structuredAnalysis(), $calls);
        $engine = app(LocalVisibilityIntelligenceEngine::class);
        $engine->analyze($location, null, true);

        $this->mockRouter(null, $calls);
        /* Re-resolve: the engine receives its router through the container. */
        $failed = app(LocalVisibilityIntelligenceEngine::class)->analyze($location, null, true);

        $this->assertSame(LocalVisibilityIntelligenceEngine::STATUS_FAILED, $failed['status']);
        $stored = $engine->storedFor($location);
        $this->assertSame('Rooftop searches are strong near your business.', $stored?->payload['headline'] ?? null);
        $this->assertNotNull($stored?->failure_reason);
    }

    public function test_the_shadow_command_writes_the_review_artifact(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $term = $this->term($location);

        foreach ([1, 2, 1, 3] as $position) {
            $this->snapshot($location, $term, ['target_found' => true, 'target_position' => $position]);
        }

        $calls = 0;
        $this->mockRouter($this->structuredAnalysis(), $calls);

        $label = 'greplio-local-visibility-step31a-test';
        $base = storage_path('app/greplio/local-visibility/'.$label);
        File::deleteDirectory($base);
        File::delete($base.'.zip');

        $this->artisan('greplio:local-visibility:step31a', [
            '--tenant-id' => $tenant->id,
            '--label' => $label,
            '--no-interaction' => true,
        ])->assertSuccessful();

        foreach ([
            'README.md',
            'MANIFEST.json',
            'SHA256SUMS',
            'current/current-system-map.md',
            'current/current-ui-data-contract.md',
            'current/current-location-coverage.json',
            'measurements/measurements-by-location.json',
            'measurements/competitor-recurrence.json',
            'measurements/history.json',
            'measurements/sampling-method-audit.md',
            'playbook/local-visibility-playbook.json',
            'playbook/source-manifest.json',
            'prompt/role.md',
            'prompt/prompt.txt',
            'prompt/output-schema.json',
            'vnext/raw-outputs.json',
            'vnext/parsed-intelligence.json',
            'vnext/all-location-report.md',
            'analysis/measurement-truth-audit.md',
            'analysis/causation-audit.md',
            'analysis/current-vs-vnext.md',
            'analysis/projected-all-location-ux-contract.md',
            'analysis/provider-cost-cadence-analysis.md',
        ] as $file) {
            $this->assertFileExists($base.'/'.$file, $file.' is missing from the artifact');
        }

        $this->assertTrue((bool) json_decode((string) File::get($base.'/secret-scan.json'), true)['passed']);
        $this->assertSame(
            LocalVisibilityIntelligenceEngine::PROMPT_VERSION,
            json_decode((string) File::get($base.'/MANIFEST.json'), true)['prompt_version'],
        );

        $sums = [];

        foreach (File::allFiles($base) as $file) {
            if ($file->getFilename() === 'SHA256SUMS') {
                continue;
            }

            $sums[] = hash_file('sha256', $file->getPathname()).'  '.str_replace($base.'/', '', $file->getPathname());
        }

        sort($sums);
        $this->assertSame(implode("\n", $sums)."\n", (string) File::get($base.'/SHA256SUMS'));
        $this->assertFileExists($base.'.zip');

        File::deleteDirectory($base);
        File::delete($base.'.zip');
    }

    public function test_the_artifact_download_route_is_restricted_to_the_tenant_admin(): void
    {
        $this->withExceptionHandling();

        $archivePath = storage_path('app/greplio/local-visibility-test/download.zip');
        File::ensureDirectoryExists(dirname($archivePath));
        File::put($archivePath, "PK\x03\x04 step31a test archive payload");

        config()->set('services.greplio.local_visibility_archive_path', $archivePath);

        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('dashboard.local-visibility-archive.download', $tenant));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');

        $otherTenant = $this->createTenant();
        $otherAdmin = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherAdmin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherAdmin)
            ->get(route('dashboard.local-visibility-archive.download', $tenant))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('dashboard.local-visibility-archive.download', $tenant))->assertRedirect();

        config()->set('services.greplio.local_visibility_archive_path', null);
        $this->assertStringContainsString(
            'local-visibility/'.LocalVisibilityArchiveDownloadController::ARCHIVE_LABEL.'.zip',
            LocalVisibilityArchiveDownloadController::archivePath(),
        );

        File::deleteDirectory(storage_path('app/greplio/local-visibility-test'));
    }

    public function test_rendering_the_production_page_makes_no_provider_or_ai_call(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $term = $this->term($location);
        $this->snapshot($location, $term, ['target_found' => true, 'target_position' => 2]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->get(LocalVisibility::getUrl(tenant: $tenant))->assertOk();

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Http::assertNothingSent();
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function structuredAnalysis(): array
    {
        return [
            'headline' => 'Rooftop searches are strong near your business.',
            'what_i_found' => [
                'You appeared in 4 of 4 observations near your business.',
                'Two of those placements were inside the top three.',
            ],
            'what_it_means' => 'People searching nearby find you early in the results.',
            'strongest_area' => 'Rooftop searches near your business.',
            'biggest_opportunity' => 'Broader-area searches were not sampled often enough to judge.',
            'competitors_to_watch' => [
                ['name' => 'Recurring Competitor', 'recurrence' => 3, 'best_observed_position' => 2, 'rating' => 4.5, 'review_count' => 900],
                ['name' => 'Second Competitor', 'recurrence' => 2, 'best_observed_position' => 4, 'rating' => 4.1, 'review_count' => 300],
                ['name' => 'Third Competitor', 'recurrence' => 2, 'best_observed_position' => 5, 'rating' => 4.0, 'review_count' => 120],
                ['name' => 'Fourth Competitor', 'recurrence' => 1, 'best_observed_position' => 9, 'rating' => 3.9, 'review_count' => 60],
            ],
            'recommended_next_step' => [
                'title' => 'Refresh measurements across your area',
                'why' => 'Broader-area searches have too few observations to describe a pattern.',
                'action_type' => 'REFRESH_MEASUREMENTS',
                'action_capability' => 'measure',
                'evidence' => ['4 observations near your business, 0 across your area.'],
            ],
            'data_warning' => null,
        ];
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ])];
    }

    private function location(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            /* The pinned coordinates and default term are Jersey City. */
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);
    }

    private function term(Location $location, string $term = 'rooftop bar jersey city'): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => 'business_profile_category',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function snapshot(Location $location, ?LocationVisibilityTerm $term, array $attributes = []): LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::query()->create($attributes + [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term?->id,
            'searched_at' => now(),
            'search_origin_latitude' => (float) $location->latitude,
            'search_origin_longitude' => (float) $location->longitude,
            'search_origin_label' => 'near_premises:location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => true,
            'target_position' => 1,
            'result_count' => 10,
            'provider_cost' => 0.002,
            'status' => 'success',
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $structured
     */
    private function mockRouter(?array $structured, ?int &$calls = null): void
    {
        $calls = 0;

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($structured, &$calls): void {
            $mock->shouldReceive('run')->andReturnUsing(function () use ($structured, &$calls): GreplioAiResult {
                $calls++;

                if ($structured === null) {
                    throw new GreplioAiException(GreplioAiException::CATEGORY_INSUFFICIENT_BALANCE, 'AI provider request failed.');
                }

                return new GreplioAiResult(
                    task: GreplioAiTask::LOCAL_VISIBILITY_INTELLIGENCE,
                    provider: 'deepseek',
                    model: 'deepseek-v4-pro',
                    protocol: 'responses',
                    content: (string) json_encode($structured),
                    structured: $structured,
                    inputTokens: 2500,
                    outputTokens: 700,
                    latencyMs: 8200.0,
                );
            });
        });
    }
}
