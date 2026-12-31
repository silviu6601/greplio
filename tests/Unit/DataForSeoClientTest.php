<?php

namespace Tests\Unit;

use App\Models\ProviderPurchase;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataForSeoClientTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.com');
        config()->set('services.dataforseo.login', 'df-login');
        config()->set('services.dataforseo.password', 'df-password');
        config()->set('services.dataforseo.timeout', 30);
        config()->set('services.dataforseo.connect_timeout', 5);
    }

    public function test_concurrent_maps_batch_uses_the_absolute_provider_base_url_and_auth(): void
    {
        Http::fake([
            'api.dataforseo.com/v3/serp/google/maps/live/advanced' => Http::response([
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'tasks' => [[
                    'id' => 'task-1',
                    'status_code' => 20000,
                    'cost' => 0.002,
                    'result' => [[
                        'keyword' => 'dentist Iasi',
                        'items' => [['title' => 'Demo Dental', 'place_id' => 'demo', 'rank_group' => 2]],
                    ]],
                ]],
            ], 200),
        ]);

        $client = app(DataForSeoClient::class);
        $results = $client->googleMapsLiveAdvancedBatch([
            ['keyword' => 'dentist Iasi', 'location_name' => 'Iasi', 'language' => 'ro', 'depth' => 20, 'coordinates' => [47.15, 27.58]],
        ]);

        $this->assertSame(200, $results[0]['raw_status'] ?? 200);
        $this->assertNull($results[0]['error']);
        $this->assertSame(0.002, $results[0]['cost_usd']);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.dataforseo.com/v3/serp/google/maps/live/advanced'
                && $request->hasHeader('Authorization')
                && str_contains((string) $request->header('Authorization')[0], 'Basic');
        });
    }

    public function test_a_no_search_results_task_is_an_empty_observation_not_a_provider_failure(): void
    {
        Http::fake([
            '*/v3/serp/google/locations' => Http::response(['status_code' => 20000, 'tasks' => [['result' => [['location_code' => 1, 'location_name' => 'Iasi,Iasi County,Romania', 'location_type' => 'City']]]]]),
            '*/task_post' => Http::response(['status_code' => 20000, 'tasks' => [['id' => 'task-1', 'cost' => 0.0015, 'status_code' => 20100]]]),
            '*/task_get/*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 40102, 'status_message' => 'No Search Results.', 'result' => null]]]),
        ]);

        $response = app(DataForSeoClient::class)->googleMyBusinessUpdatesLive('Iasi,Iasi County,Romania', 'place-1', null, 'ro');

        $this->assertSame([], $response['items']);
        $this->assertSame(0.0015, $response['cost_usd']);
    }

    public function test_an_async_maps_purchase_records_market_and_duration_metadata(): void
    {
        Http::fake([
            '*/v3/serp/google/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'result' => [['location_code' => 1011828, 'location_name' => 'Iasi,Iasi County,Romania', 'location_type' => 'City']],
                ]],
            ]),
            '*/v3/serp/google/maps/live/advanced' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.002,
                    'id' => 'maps-task-1',
                    'result' => [['title' => 'Demo Dental', 'place_id' => 'demo', 'rank_group' => 2]],
                ]],
            ], 200),
        ]);

        Context::add('provider_country', 'Romania');
        Context::add('provider_language', 'ro');
        Context::add('provider_business', 'place-1');
        app(DataForSeoClient::class)->googleMapsLiveAdvancedBatch([
            ['keyword' => 'dentist Iasi', 'location_name' => 'Iasi', 'language' => 'ro', 'depth' => 20, 'coordinates' => [47.15, 27.58]],
        ]);

        $purchase = ProviderPurchase::query()->latest('id')->firstOrFail();
        $this->assertSame('Romania', $purchase->country_code);
        $this->assertSame('ro', $purchase->language_code);
        $this->assertIsInt($purchase->duration_ms);
        $this->assertSame(1, $purchase->returned_records);
        $this->assertSame('completed', $purchase->status);
    }

    public function test_business_info_uses_a_resolved_business_location_name(): void
    {
        Http::fake([
            '*/v3/business_data/google/locations' => Http::response([
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'tasks' => [[
                    'status_code' => 20000,
                    'result' => [
                        ['location_code' => 200602, 'location_name' => 'Chicago, IL,United States'],
                        ['location_code' => 1016367, 'location_name' => 'Chicago,Illinois,United States'],
                    ],
                ]],
            ]),
            '*/v3/business_data/google/my_business_info/live' => Http::response([
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.0054,
                    'result' => [[
                        'keyword' => 'place_id:ChIJ',
                        'location_code' => 1016367,
                        'items' => [['title' => 'Demo Plumbing', 'place_id' => 'ChIJ']],
                    ]],
                ]],
            ]),
        ]);

        $response = app(DataForSeoClient::class)->businessInfoByIdentityLive('Chicago, Illinois, United States', 'ChIJ', null, 'en');

        $this->assertSame(200, $response['raw_status']);
        $this->assertSame(0.0054, $response['cost_usd']);

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request->url(), 'my_business_info/live')
            && str_contains((string) $request->body(), 'Chicago,Illinois,United States'));
    }

    public function test_keywords_for_keywords_resolves_a_city_ads_location_and_returns_ideas(): void
    {
        Http::fake([
            '*/v3/keywords_data/google_ads/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'result' => [
                        ['location_code' => 1011828, 'location_name' => 'Iasi,Iasi County,Romania', 'location_type' => 'City'],
                        ['location_code' => 2642, 'location_name' => 'Romania', 'location_type' => 'Country'],
                    ],
                ]],
            ]),
            '*/v3/keywords_data/google_ads/keywords_for_keywords/live' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.01,
                    'result' => [
                        ['keyword' => 'cabinet stomatologic', 'search_volume' => 320, 'language_code' => 'ro'],
                        ['keyword' => 'dentist iasi', 'search_volume' => 90, 'language_code' => 'ro'],
                    ],
                ]],
            ], 200),
        ]);

        $response = app(DataForSeoClient::class)->keywordsForKeywordsLive(
            ['stomatologie'],
            'Romania',
            'ro',
            'Iasi',
            'Iasi County',
        );

        $this->assertSame(200, $response['raw_status']);
        $this->assertSame(0.01, $response['cost_usd']);
        $this->assertCount(2, $response['items']);

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request->url(), 'keywords_for_keywords/live')
            && str_contains((string) $request->body(), '"location_code":1011828')
            && str_contains((string) $request->body(), '"language_code":"ro"'));
    }

    public function test_keywords_for_site_requests_the_site_with_country_scope(): void
    {
        Http::fake([
            '*/v3/keywords_data/google_ads/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'result' => [
                        ['location_code' => 2840, 'location_name' => 'United States', 'location_type' => 'Country'],
                    ],
                ]],
            ]),
            '*/v3/keywords_data/google_ads/keywords_for_site/live' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.01,
                    'result' => [['keyword' => 'emergency plumber', 'search_volume' => 1200]],
                ]],
            ], 200),
        ]);

        $response = app(DataForSeoClient::class)->keywordsForSiteLive('example.com', 'United States', 'en');

        $this->assertSame(200, $response['raw_status']);

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request->url(), 'keywords_for_site/live')
            && str_contains((string) $request->body(), '"target":"example.com"')
            && str_contains((string) $request->body(), '"target_type":"site"'));
    }

    public function test_autocomplete_resolves_its_own_location_catalogue_and_returns_suggestions(): void
    {
        Http::fake([
            '*/v3/serp/google/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'result' => [
                        ['location_code' => 1011828, 'location_name' => 'Iasi,Iasi County,Romania', 'location_type' => 'City'],
                    ],
                ]],
            ]),
            '*/v3/serp/google/autocomplete/live/advanced' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.002,
                    'result' => [[
                        'keyword' => 'stomatologie',
                        'items' => [
                            ['suggestion' => 'stomatologie iasi'],
                            ['suggestion' => 'stomatologie copii'],
                        ],
                    ]],
                ]],
            ], 200),
        ]);

        $response = app(DataForSeoClient::class)->autocompleteLive('stomatologie', 'Iasi,Iasi County,Romania', 'ro');

        $this->assertSame(200, $response['raw_status']);
        $this->assertSame(['stomatologie iasi', 'stomatologie copii'], array_column($response['items'], 'suggestion'));

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request->url(), 'autocomplete/live/advanced')
            && str_contains((string) $request->body(), '"location_code":1011828')
            && str_contains((string) $request->body(), '"client":"gws-wiz-serp"'));
    }

    public function test_a_completed_purchase_records_administrator_visible_metadata(): void
    {
        Http::fake([
            '*/v3/keywords_data/google_ads/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'result' => [
                        ['location_code' => 1011828, 'location_name' => 'Iasi,Iasi County,Romania', 'location_type' => 'City'],
                    ],
                ]],
            ]),
            '*/v3/keywords_data/google_ads/keywords_for_keywords/live' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.01,
                    'id' => 'task-42',
                    'result' => [['keyword' => 'cabinet stomatologic'], ['keyword' => 'dentist iasi']],
                ]],
            ], 200),
        ]);

        Context::add('provider_country', 'Romania');
        app(DataForSeoClient::class)->keywordsForKeywordsLive(['stomatologie'], 'Romania', 'ro', 'Iasi');

        $purchase = ProviderPurchase::query()->latest('id')->firstOrFail();
        $this->assertSame('Romania', $purchase->country_code);
        $this->assertSame('ro', $purchase->language_code);
        $this->assertSame('task-42', $purchase->task_id);
        $this->assertSame(2, $purchase->returned_records);
        $this->assertIsInt($purchase->duration_ms);
        $this->assertSame('completed', $purchase->status);
        $this->assertSame(0.01, (float) $purchase->cost_usd);
    }

    public function test_recover_task_completes_a_submitted_maps_purchase_without_rebilling(): void
    {
        $row = ProviderPurchase::query()->create([
            'provider' => 'dataforseo',
            'endpoint' => 'v3/serp/google/maps/task_post',
            'params' => ['keyword' => 'dentist'],
            'request_hash' => hash('sha256', 'recover-maps'),
            'project' => 'greplio',
            'environment' => 'dev',
            'status' => 'submitted',
            'task_id' => 'maps-task-1',
            'cost_usd' => 0.0006,
        ]);
        Http::fake([
            '*/v3/serp/google/maps/task_get/advanced/maps-task-1' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'cost' => 0.0006,
                    'result' => [['title' => 'Demo Dental', 'place_id' => 'demo']],
                ]],
            ], 200),
        ]);

        $result = app(DataForSeoClient::class)->recoverTask($row);

        $this->assertSame('completed', $result['state']);
        $this->assertSame('completed', $row->refresh()->status);
        $this->assertSame(1, $row->returned_records);
        $this->assertEqualsWithDelta(0.0006, (float) $row->cost_usd, 0.000001);
    }

    public function test_a_maps_submission_with_an_internal_error_id_is_kept_as_recoverable(): void
    {
        config([
            'services.dataforseo.maps_mode' => 'standard',
            'services.dataforseo.standard_wait_seconds' => 0,
            'services.dataforseo.standard_poll_seconds' => 0,
        ]);
        Http::fake([
            '*/v3/serp/google/maps/task_post' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'id' => 'maps-task-50000',
                    'status_code' => 50000,
                    'status_message' => 'Internal Error.',
                    'cost' => 0.0006,
                ]],
            ], 200),
            '*/v3/serp/google/maps/task_get/advanced/maps-task-50000' => Http::response([
                'status_code' => 20000,
                'tasks' => [['status_code' => 40602, 'status_message' => 'Task in queue.']],
            ], 200),
        ]);

        $results = app(DataForSeoClient::class)->googleMapsLiveAdvancedBatch([
            ['keyword' => 'dentist', 'location_name' => 'Iasi', 'language' => 'ro', 'depth' => 20, 'coordinates' => [47.15, 27.58]],
        ]);

        $this->assertSame('pending_at_provider', $results[0]['error']);
        $purchase = ProviderPurchase::query()->sole();
        $this->assertSame('submitted', $purchase->status);
        $this->assertSame('maps-task-50000', $purchase->task_id);
        $this->assertSame(50000, (int) $purchase->provider_status_code);
    }

    public function test_resolve_location_code_keeps_the_market_country_when_cities_share_a_name(): void
    {
        Http::fake([
            '*/v3/serp/google/locations' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'result' => [
                        ['location_code' => 10001, 'location_name' => 'Iasi,Iasi County,Romania', 'location_type' => 'City'],
                        ['location_code' => 10002, 'location_name' => 'Iasi,Moldova', 'location_type' => 'City'],
                    ],
                ]],
            ]),
        ]);

        $this->assertSame(10001, app(DataForSeoClient::class)->resolveLocationCode('Iasi', 'Romania'));
        $this->assertSame(10002, app(DataForSeoClient::class)->resolveLocationCode('Iasi', 'Moldova'));
    }
}
