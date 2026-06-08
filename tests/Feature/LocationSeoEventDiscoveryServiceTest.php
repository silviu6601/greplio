<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityService;
use App\Services\Greplio\LocationSeoEvents\DataForSeoLocalEventDiscoveryProvider;
use App\Services\Greplio\LocationSeoEvents\LocalEventDiscoveryProviderInterface;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Facades\Http;

class LocationSeoEventDiscoveryServiceTest extends FeatureTest
{
    public function test_event_opportunities_are_normalized_deduplicated_and_seasonal_opportunities_are_created(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Austin', 'state' => 'TX', 'country' => 'US']);

        $this->app->bind(LocalEventDiscoveryProviderInterface::class, fn () => new class implements LocalEventDiscoveryProviderInterface
        {
            public function discover(Location $location, array $options = []): array
            {
                return [[
                    'source_type' => 'local_event_search',
                    'title' => 'Austin Food Festival',
                    'summary' => 'Public event listing.',
                    'event_date' => now()->addDays(10)->toDateString(),
                    'source_url' => 'https://events.example/austin-food',
                    'source_domain' => 'events.example',
                    'relevance_score' => 90,
                    'confidence_score' => 80,
                    'discovered_at' => now(),
                ]];
            }
        });

        config()->set('services.greplio.location_seo_seasonal_calendar_enabled', true);

        $service = app(LocationSeoEventOpportunityService::class);
        $first = $service->discoverForLocation($location);
        $second = $service->discoverForLocation($location);

        $this->assertSame(1, $first['events_discovered']);
        $this->assertSame(1, $second['events_discovered']);
        $this->assertSame(1, LocationSeoEventOpportunity::query()->where('location_id', $location->id)->where('source_type', 'local_event_search')->count());
        $this->assertGreaterThanOrEqual(1, $first['seasonal_opportunities_created']);
        $this->assertGreaterThanOrEqual(1, $second['seasonal_duplicates_skipped']);
        $this->assertSame('events.example', LocationSeoEventOpportunity::query()->where('location_id', $location->id)->where('source_type', 'local_event_search')->value('source_domain'));
    }

    public function test_seasonal_opportunities_are_created_when_dataforseo_is_pending(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Austin', 'state' => 'TX', 'country' => 'US']);

        $this->app->bind(LocalEventDiscoveryProviderInterface::class, fn () => new class implements LocalEventDiscoveryProviderInterface
        {
            public function discover(Location $location, array $options = []): array
            {
                throw new ReviewProviderNotReadyException('event-task-123');
            }
        });

        $result = app(LocationSeoEventOpportunityService::class)->discoverForLocation($location);

        $this->assertTrue($result['provider_pending']);
        $this->assertSame(1, $result['local_event_search_skipped_or_failed']);
        $this->assertGreaterThanOrEqual(1, $result['seasonal_opportunities_created']);
        $this->assertTrue(LocationSeoEventOpportunity::query()->where('location_id', $location->id)->where('source_type', 'seasonal_calendar')->exists());
    }

    public function test_event_discovery_dry_run_writes_nothing(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $before = LocationSeoEventOpportunity::query()->count();

        $this->app->bind(LocalEventDiscoveryProviderInterface::class, fn () => new class implements LocalEventDiscoveryProviderInterface
        {
            public function discover(Location $location, array $options = []): array
            {
                return [[
                    'source_type' => 'local_event_search',
                    'title' => 'Dry Run Event',
                    'source_url' => 'https://events.example/dry',
                    'source_domain' => 'events.example',
                    'confidence_score' => 80,
                ]];
            }
        });

        app(LocationSeoEventOpportunityService::class)->discoverForLocation($location, ['dry_run' => true]);

        $this->assertSame($before, LocationSeoEventOpportunity::query()->count());
    }

    public function test_dataforseo_event_search_provider_normalizes_safe_sources(): void
    {
        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        Http::preventStrayRequests();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Austin']);

        Http::fake([
            'https://api.dataforseo.test/v3/serp/google/organic/task_get/regular/event-task-1' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'result' => [[
                        'items' => [[
                            'title' => 'Austin Market 2026-06-20',
                            'description' => 'Things to do in Austin event listing.',
                            'url' => 'https://calendar.example/austin-market',
                        ]],
                    ]],
                ]],
            ]),
        ]);

        $events = app(DataForSeoLocalEventDiscoveryProvider::class)->discover($location, ['task_id' => 'event-task-1']);

        $this->assertSame('Austin Market 2026-06-20', $events[0]['title']);
        $this->assertSame('calendar.example', $events[0]['source_domain']);
        $this->assertSame('2026-06-20', $events[0]['event_date']);
    }
}
