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
}
