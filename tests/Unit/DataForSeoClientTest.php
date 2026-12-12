<?php

namespace Tests\Unit;

use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataForSeoClientTest extends TestCase
{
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
}
