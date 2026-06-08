<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestionService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class LocationSeoExpertSuggestionServiceTest extends FeatureTest
{
    public function test_ai_enabled_uses_mocked_openai_provider_with_safe_normalized_input_only(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Safe Dental', 'google_maps_url' => 'https://maps.example/?cid=123']);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'categories' => ['Dental clinic']]);
        LocationGrowthPlan::factory()->create(['location_id' => $location->id, 'planned_offers' => ['Whitening consultation']]);
        config()->set('services.greplio.location_seo_ai_enabled', true);
        config()->set('services.greplio.location_seo_provider', 'openai');
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        config()->set('services.greplio.location_seo_openai_timeout', 60);
        config()->set('services.greplio.location_seo_openai_connect_timeout', 10);
        config()->set('services.greplio.location_seo_openai_retries', 1);
        config()->set('services.greplio.location_seo_openai_max_output_tokens', 2500);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => json_encode([
                    'suggestions' => [[
                        'type' => 'google_post',
                        'priority' => 'medium',
                        'title' => 'Educational dental care post',
                        'summary' => 'Share conservative care tips.',
                        'suggested_post_title' => 'Dental care tips for West Lazaro',
                        'suggested_post_text' => 'AI says guaranteed cure with api key.',
                        'suggested_post_short_text' => 'Safe Dental shares dental care tips for local patients.',
                        'suggested_article_text' => 'Dental care tips for West Lazaro patients.',
                        'suggested_photo_brief' => 'Use a real office or care team photo.',
                        'suggested_alt_text' => 'Safe Dental clinic team in West Lazaro.',
                        'suggested_cta' => 'Call Safe Dental',
                        'suggested_local_keywords' => ['Dental clinic West Lazaro', 'Safe Dental'],
                        'suggested_hashtags' => ['#WestLazaroDental', '#DentalCare'],
                        'suggested_posting_date' => now()->addDay()->toDateString(),
                        'suggested_posting_time' => '09:00',
                        'seo_score' => 88,
                        'seo_notes' => ['Uses local dental terms naturally.'],
                        'compliance_warnings' => ['Avoided treatment guarantees.'],
                        'evidence' => [['source' => 'business_profile', 'detail' => 'Dental clinic']],
                    ]],
                ]),
            ]),
        ]);

        app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        $inputJson = null;
        Http::assertSent(function ($request) use (&$inputJson): bool {
            $inputJson = json_encode($request->data()['input'][1]['content'] ?? '');
            $this->assertSame(2500, $request->data()['max_output_tokens']);
            $this->assertSame('low', $request->data()['reasoning']['effort']);

            return true;
        });
        $this->assertStringNotContainsString('raw_payload', $inputJson);
        $this->assertStringNotContainsString('profile_url', $inputJson);
        $this->assertStringNotContainsString('profile_image_url', $inputJson);
        $this->assertStringNotContainsString('api_key', strtolower($inputJson));
        $this->assertStringNotContainsString('google_maps_url', $inputJson);
        $suggestion = LocationSeoSuggestion::query()->where('location_id', $location->id)->firstOrFail();
        $this->assertSame('openai_location_seo_v1', $suggestion->ai_provider);
        $this->assertFalse($suggestion->metadata['fallback_used']);
        $this->assertSame('Dental care tips for West Lazaro', $suggestion->suggested_post_title);
        $this->assertNotEmpty($suggestion->suggested_post_short_text);
        $this->assertNotEmpty($suggestion->suggested_article_text);
        $this->assertNotEmpty($suggestion->suggested_photo_brief);
        $this->assertSame('Call Safe Dental', $suggestion->suggested_cta);
        $this->assertContains('Dental clinic West Lazaro', $suggestion->suggested_local_keywords);
        $this->assertContains('#WestLazaroDental', $suggestion->suggested_hashtags);
        $this->assertSame(88, $suggestion->seo_score);
        $this->assertContains('Avoided treatment guarantees.', $suggestion->compliance_warnings);
        $this->assertStringNotContainsString('AI says', $suggestion->suggested_post_text);
        $this->assertStringNotContainsString('api key', strtolower($suggestion->suggested_post_text));
        $this->assertStringContainsString(LocationSeoSuggestionService::DISCLAIMER, $suggestion->metadata['disclaimer']);
    }

    public function test_ai_input_is_compacted_and_capped(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Compact Cafe']);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'categories' => ['Cafe']]);

        for ($i = 0; $i < 8; $i++) {
            LocationBusinessPost::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'post_text' => str_repeat('Post '.$i.' ', 80)]);
            LocationSeoEventOpportunity::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'source_type' => $i % 2 === 0 ? 'seasonal_calendar' : 'local_event_search',
                'title' => 'Event '.$i,
                'source_url' => $i % 2 === 0 ? null : 'https://events.example/'.$i,
                'source_domain' => $i % 2 === 0 ? null : 'events.example',
                'event_date' => now()->addDays($i + 1),
            ]);
        }

        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => json_encode([
                    'suggestions' => [[
                        'type' => 'google_post',
                        'priority' => 'medium',
                        'title' => 'Compact post',
                        'summary' => 'Compact summary.',
                    ]],
                ]),
            ]),
        ]);

        app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        Http::assertSent(function ($request): bool {
            $input = json_decode($request->data()['input'][1]['content'], true);

            $this->assertCount(5, $input['latest_posts']);
            $this->assertLessThanOrEqual(10, count($input['events']));
            $this->assertSame(6, $input['generation_request']['max_suggestions']);
            $this->assertArrayHasKey('additional_events_count', $input['input_caps']);
            $this->assertStringNotContainsString('raw_payload', json_encode($input));
            $this->assertStringNotContainsString('profile_image_url', json_encode($input));
            $this->assertStringNotContainsString('sk-test-safe', json_encode($input));

            return true;
        });
    }

    public function test_ai_failure_falls_back_to_rule_based(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45]);
        config()->set('services.greplio.location_seo_ai_enabled', true);
        config()->set('services.greplio.location_seo_provider', 'openai');
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['error' => ['message' => 'no network']], 500),
        ]);

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        $this->assertSame('rule_based_fallback', $result['provider']);
        $suggestion = LocationSeoSuggestion::query()->where('location_id', $location->id)->firstOrFail();
        $this->assertSame('rule_based_fallback', $suggestion->ai_provider);
        $this->assertTrue($suggestion->metadata['ai_attempted']);
        $this->assertTrue($suggestion->metadata['ai_failed']);
        $this->assertTrue($suggestion->metadata['fallback_used']);
        $this->assertSame('openai', $suggestion->metadata['ai_provider']);
        $this->assertSame('gpt-test', $suggestion->ai_model);
    }

    public function test_openai_timeout_maps_to_safe_fallback_reason(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45]);
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        config()->set('services.greplio.location_seo_openai_retries', 0);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds with 0 bytes received for https://api.openai.test/v1/responses'),
        ]);

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        $this->assertSame(['openai_timeout' => 1], $result['fallback_reasons']);
        $suggestion = LocationSeoSuggestion::query()->where('location_id', $location->id)->firstOrFail();
        $this->assertSame('openai_timeout', $suggestion->metadata['ai_failure_reason']);
        $this->assertStringNotContainsString('cURL', json_encode($suggestion->metadata));
        $this->assertStringNotContainsString('api.openai.test', json_encode($suggestion->metadata));
    }
}
