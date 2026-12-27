<?php

namespace Tests\Feature;

use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataForSeoSpendingPauseTest extends TestCase
{
    public function test_no_chargeable_request_leaves_while_spending_is_paused(): void
    {
        config([
            'services.dataforseo.login' => 'test',
            'services.dataforseo.password' => 'test',
            'services.dataforseo.spending_paused' => true,
        ]);
        Http::fake(['*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => []]]])]);
        $client = app(DataForSeoClient::class);
        $search = ['keyword' => 'plumber', 'location_name' => 'x', 'language' => 'en', 'depth' => 20, 'coordinates' => [40.0, -74.0]];

        foreach ([
            fn () => $client->googleMapsLiveAdvancedBatch([$search]),
            fn () => $client->businessInfoLive('x', 'y'),
            fn () => $client->googleMapsLiveAdvanced('plumber', 'x', 'en', 20, [40.0, -74.0]),
            fn () => $client->googleReviewsLive('New York', 'place', null),
        ] as $call) {
            try {
                $call();
                $this->fail('A chargeable call was allowed while paused.');
            } catch (ProfileOptimizationException $e) {
                $this->assertStringContainsString('paused', $e->getMessage());
            }
        }

        Http::assertNotSent(fn ($request): bool => $request->method() === 'POST');
    }
}
