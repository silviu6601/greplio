<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestions\LocationSeoAiGeneratorInterface;
use App\Services\Greplio\LocationSeoSuggestionService;

class LocationSeoExpertSuggestionServiceTest extends FeatureTest
{
    public function test_ai_enabled_uses_mocked_openai_provider_with_safe_normalized_input_only(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Safe Dental', 'google_maps_url' => 'https://maps.example/?cid=123']);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'categories' => ['Dental clinic']]);
        LocationGrowthPlan::factory()->create(['location_id' => $location->id, 'planned_offers' => ['Whitening consultation']]);
        $capturedInput = null;

        $this->app->bind(LocationSeoAiGeneratorInterface::class, function () use (&$capturedInput) {
            return new class($capturedInput) implements LocationSeoAiGeneratorInterface
            {
                public function __construct(private mixed &$capturedInput) {}

                public function generate(array $input): array
                {
                    $this->capturedInput = $input;

                    return [[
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
                    ]];
                }
            };
        });

        app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        $inputJson = json_encode($capturedInput);
        $this->assertStringNotContainsString('raw_payload', $inputJson);
        $this->assertStringNotContainsString('profile_url', $inputJson);
        $this->assertStringNotContainsString('profile_image_url', $inputJson);
        $this->assertStringNotContainsString('api_key', strtolower($inputJson));
        $this->assertStringNotContainsString('google_maps_url', $inputJson);
        $suggestion = LocationSeoSuggestion::query()->where('location_id', $location->id)->firstOrFail();
        $this->assertSame('openai', $suggestion->ai_provider);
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

    public function test_ai_failure_falls_back_to_rule_based(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45]);

        $this->app->bind(LocationSeoAiGeneratorInterface::class, fn () => new class implements LocationSeoAiGeneratorInterface
        {
            public function generate(array $input): array
            {
                throw new \RuntimeException('no network');
            }
        });

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        $this->assertSame('rule_based', $result['provider']);
        $this->assertTrue(LocationSeoSuggestion::query()->where('ai_provider', 'rule_based')->exists());
    }
}
