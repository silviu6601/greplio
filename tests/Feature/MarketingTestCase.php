<?php

namespace Tests\Feature;

use App\Constants\MarketingPostStatus;
use App\Models\MarketingGenerationRun;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use Database\Seeders\MarketingDefaultsSeeder;
use Illuminate\Support\Facades\Http;

/**
 * Shared Greplio marketing test base.
 *
 * No real provider call is ever made: AI providers and bundle.social are
 * always faked at the HTTP layer, exactly like the existing Greplio AI tests.
 */
abstract class MarketingTestCase extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(MarketingDefaultsSeeder::class);
        $this->configureMarketingAiProviders();
        $this->configureBundleSocial();

        /*
         * The marketing tables are global (platform-owned) and the shared
         * test database is not refreshed between test methods, so daily cost
         * guard counters start from a clean slate for every marketing test.
         */
        MarketingGenerationRun::query()->delete();
    }

    protected function configureMarketingAiProviders(): void
    {
        config()->set('services.greplio.ai_manager.tasks', array_merge(
            (array) config('services.greplio.ai_manager.tasks'),
            [],
        ));

        config()->set('services.greplio.ai_manager.providers.deepseek', array_merge(
            (array) config('services.greplio.ai_manager.providers.deepseek'),
            [
                'api_key' => 'test-deepseek-key',
                'base_url' => 'https://deepseek.test',
                'protocol' => 'responses',
                'model' => 'deepseek-v4-flash',
            ],
        ));

        config()->set('services.greplio.ai_manager.providers.openai', array_merge(
            (array) config('services.greplio.ai_manager.providers.openai'),
            [
                'api_key' => 'test-openai-key',
                'base_url' => 'https://openai.test/v1',
                'protocol' => 'responses',
                'model' => 'gpt-test',
            ],
        ));

        config()->set('services.greplio.marketing.text.provider', 'deepseek');
        config()->set('services.greplio.marketing.text.model', null);
        config()->set('services.greplio.marketing.text.fallback_provider', null);
        config()->set('services.greplio.marketing.text.fallback_model', null);
        config()->set('services.greplio.openai_api_key', 'test-openai-key');
        config()->set('services.greplio.openai_base_url', 'https://openai.test/v1');
    }

    protected function configureBundleSocial(): void
    {
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
        config()->set('services.bundle_social.marketing_team_id', 'team_greplio');
        config()->set('services.bundle_social.marketing_webhook_secret', 'test-webhook-secret');
    }

    /**
     * Fake a DeepSeek Responses API reply carrying structured JSON.
     *
     * @param  array<string, mixed>  $structured
     */
    protected function fakeDeepSeekStructured(array $structured): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_marketing_1',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => (string) json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]],
                ]],
                'usage' => ['input_tokens' => 100, 'output_tokens' => 200],
            ]),
        ]);
    }

    /**
     * Fake a raw model answer (used for invalid-JSON / truncation coverage).
     */
    protected function fakeDeepSeekRaw(string $text): void
    {
        Http::fake([
            'https://deepseek.test/responses' => Http::response([
                'id' => 'resp_marketing_raw',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => $text]],
                ]],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function socialPayload(array $overrides = []): array
    {
        return array_merge([
            'internal_title' => 'Six customers, one recurring problem',
            'pillar' => 'review_intelligence',
            'content_type' => 'educational',
            'hook' => 'A one-star review is obvious. The pattern across six reviews is not.',
            'core_message' => 'Review monitoring turns individual complaints into operational intelligence for multi-location teams.',
            'cta' => 'See how Greplio works',
            'cta_url' => 'https://greplio.com',
            'hashtags' => ['#GoogleReviews', '#ReputationManagement'],
            'image_concept' => 'Operations team reviewing customer feedback across locations',
            'image_alt_text' => 'Operations team reviewing customer feedback',
            'variants' => [
                [
                    'platform' => 'LINKEDIN',
                    'text' => 'A one-star review is obvious. The signal that matters is the same complaint appearing across several locations.',
                    'title' => '',
                    'description' => '',
                    'first_comment' => '',
                ],
                [
                    'platform' => 'FACEBOOK',
                    'text' => 'Spotting the same complaint across locations is where review monitoring becomes operational.',
                    'title' => '',
                    'description' => '',
                    'first_comment' => '',
                ],
            ],
        ], $overrides);
    }

    protected function marketingPost(array $attributes = []): MarketingPost
    {
        return MarketingPost::query()->create(array_merge([
            'internal_title' => 'Test marketing post',
            'status' => MarketingPostStatus::DRAFT->value,
            'source' => 'manual',
            'target_platforms' => ['LINKEDIN'],
        ], $attributes));
    }

    protected function marketingSettings(): MarketingSetting
    {
        return MarketingSetting::current();
    }
}
