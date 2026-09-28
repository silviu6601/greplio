<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestions\OpenAiLocationSeoGenerator;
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
        config()->set('services.greplio.location_seo_openai_max_output_tokens', 1800);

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
            $this->assertSame(1800, $request->data()['max_output_tokens']);
            $this->assertSame('low', $request->data()['reasoning']['effort']);
            $this->assertSame('json_schema', $request->data()['text']['format']['type']);
            $this->assertSame('location_seo_suggestions', $request->data()['text']['format']['name']);
            $this->assertTrue($request->data()['text']['format']['strict']);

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

    public function test_location_seo_openai_runtime_config_is_capped_for_queue_timeout(): void
    {
        config()->set('services.greplio.location_seo_openai_timeout', 60);
        config()->set('services.greplio.location_seo_openai_connect_timeout', 10);
        config()->set('services.greplio.location_seo_openai_retries', 3);
        config()->set('services.greplio.location_seo_openai_max_output_tokens', 8000);
        config()->set('services.greplio.location_seo_openai_reasoning_effort', 'high');

        $generator = app(OpenAiLocationSeoGenerator::class);

        // The queue-safe cap for the location SEO generator is 45s.
        $this->assertSame(45, $generator->timeout());
        $this->assertSame(5, $generator->connectTimeout());
        $this->assertSame(1, $generator->retries());
        $this->assertSame(8000, $generator->maxOutputTokens());
        $this->assertSame('low', $generator->reasoningEffort());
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

            $this->assertCount(3, $input['latest_posts']);
            $this->assertLessThanOrEqual(10, count($input['events']));
            $this->assertSame(5, $input['generation_request']['max_suggestions']);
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
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);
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
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);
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

    public function test_openai_extracts_from_supported_response_shapes(): void
    {
        foreach ([
            'output_text' => ['output_text' => $this->validOpenAiJson('Output text post')],
            'content_text' => ['output' => [['content' => [['type' => 'output_text', 'text' => $this->validOpenAiJson('Content text post')]]]]],
            'content_text_value' => ['output' => [['content' => [['type' => 'output_text', 'text' => ['value' => $this->validOpenAiJson('Value text post')]]]]]],
            'choices_message' => ['choices' => [['message' => ['content' => $this->validOpenAiJson('Choice message post')]]]],
        ] as $shape => $payload) {
            $tenant = $this->createTenant();
            $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Shape '.$shape]);
            LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);
            config()->set('services.greplio.location_seo_model', 'gpt-test');
            config()->set('services.greplio.openai_api_key', 'sk-test-safe');
            config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

            Http::preventStrayRequests();
            Http::fake(['https://api.openai.test/v1/responses' => Http::response($payload)]);

            app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

            $this->assertTrue(LocationSeoSuggestion::query()->where('location_id', $location->id)->where('ai_provider', 'openai_location_seo_v1')->exists(), $shape);
        }
    }

    public function test_openai_incomplete_max_output_tokens_has_safe_diagnostics(): void
    {
        $this->assertOpenAiFailurePayload(
            'openai_incomplete_max_output_tokens',
            ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => []],
        );
    }

    public function test_openai_invalid_json_has_safe_diagnostics(): void
    {
        $this->assertOpenAiFailurePayload('openai_invalid_json', ['output_text' => '{not json']);
    }

    public function test_openai_empty_response_has_safe_diagnostics(): void
    {
        $this->assertOpenAiFailurePayload('openai_empty_response', ['output' => [['content' => [['type' => 'output_text']]]]]);
    }

    public function test_openai_refusal_maps_to_safe_reason(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['output' => [['content' => [['type' => 'refusal', 'refusal' => 'no']]]]]),
        ]);

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        $this->assertSame(['openai_refusal' => 1], $result['fallback_reasons']);
        $suggestion = LocationSeoSuggestion::query()->where('location_id', $location->id)->firstOrFail();
        $this->assertSame('openai_refusal', $suggestion->metadata['ai_failure_reason']);
        $this->assertTrue($suggestion->metadata['openai_response_diagnostics']['refusal_present']);
    }

    public function test_openai_insufficient_quota_maps_to_safe_fallback_reason(): void
    {
        $this->assertOpenAiFailurePayload('openai_insufficient_quota', [
            'error' => [
                'code' => 'insufficient_quota',
                'message' => 'You exceeded your current quota.',
            ],
        ], 429);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function assertOpenAiFailurePayload(string $reason, array $payload, int $status = 200): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake(['https://api.openai.test/v1/responses' => Http::response($payload, $status)]);

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);
        $suggestion = LocationSeoSuggestion::query()->where('location_id', $location->id)->firstOrFail();

        $this->assertSame([$reason => 1], $result['fallback_reasons']);
        $this->assertSame($reason, $suggestion->metadata['ai_failure_reason']);
        $this->assertArrayHasKey('openai_response_diagnostics', $suggestion->metadata);
        $this->assertStringNotContainsString('{not json', json_encode($suggestion->metadata));
    }

    private function validOpenAiJson(string $title): string
    {
        return json_encode([
            'suggestions' => [[
                'type' => 'google_post',
                'priority' => 'medium',
                'title' => $title,
                'summary' => 'Create a practical local update.',
                'suggested_post_title' => $title,
                'suggested_post_text' => $title.' ready-to-copy post text.',
                'suggested_post_short_text' => $title.' short text.',
                'suggested_article_text' => null,
                'suggested_photo_brief' => 'Use a real business photo.',
                'suggested_alt_text' => null,
                'suggested_keywords' => ['local business'],
                'suggested_hashtags' => [],
                'suggested_cta' => 'Contact us',
                'suggested_timing' => 'This week',
                'suggested_posting_date' => null,
                'suggested_posting_time' => null,
                'reason' => 'Grounded in post cadence.',
                'evidence' => [['source' => 'post_cadence', 'detail' => 'No recent post.']],
                'seo_score' => 80,
                'seo_notes' => ['Local and factual.'],
                'compliance_warnings' => ['Confirm before publishing.'],
                'source_event_title' => null,
                'source_event_date' => null,
                'source_domain' => null,
            ]],
        ]);
    }
}
