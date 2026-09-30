<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\MarketingGenerationStatus;
use App\Constants\MarketingPostStatus;
use App\Models\MarketingContentPillar;
use App\Models\MarketingGenerationRun;
use App\Models\MarketingPostVariant;
use App\Services\Greplio\Marketing\MarketingSocialContentGenerator;
use Database\Seeders\MarketingDefaultsSeeder;
use Illuminate\Support\Facades\Http;

class MarketingSocialGenerationTest extends MarketingTestCase
{
    public function test_structured_social_generation_persists_core_content_and_platform_variants(): void
    {
        $this->fakeDeepSeekStructured($this->socialPayload());

        $post = $this->marketingPost(['target_platforms' => ['LINKEDIN', 'FACEBOOK']]);

        $result = app(MarketingSocialContentGenerator::class)->generate($post);

        $this->assertTrue($result['ok'], (string) $result['error']);

        $post->refresh();
        $this->assertSame(MarketingPostStatus::READY->value, $post->status);
        $this->assertSame('review_intelligence', $post->pillar?->key);
        $this->assertSame('https://greplio.com', $post->cta_url);
        $this->assertSame(['#GoogleReviews', '#ReputationManagement'], $post->hashtags);
        $this->assertSame('deepseek', $post->generation_provider);
        $this->assertSame('deepseek-v4-flash', $post->generation_model);

        $this->assertSame(2, MarketingPostVariant::query()->where('marketing_post_id', $post->getKey())->count());
        $this->assertDatabaseHas('marketing_post_variants', [
            'marketing_post_id' => $post->getKey(),
            'platform' => 'LINKEDIN',
            'status' => 'ready',
        ]);
        $this->assertDatabaseHas('marketing_generation_runs', [
            'task' => GreplioAiTask::MARKETING_SOCIAL,
            'status' => MarketingGenerationStatus::SUCCEEDED->value,
            'provider' => 'deepseek',
        ]);
    }

    public function test_invalid_json_fails_truthfully_without_creating_variants(): void
    {
        $this->fakeDeepSeekRaw('I am sorry, I cannot produce that.');

        $post = $this->marketingPost();
        $result = app(MarketingSocialContentGenerator::class)->generate($post);

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_schema', $result['error']);
        $this->assertSame(MarketingPostStatus::NEEDS_ATTENTION->value, $post->refresh()->status);
        $this->assertSame(0, $post->variants()->count());
    }

    public function test_prose_wrapped_output_fails_truthfully_instead_of_publishing_garbage(): void
    {
        $payload = $this->socialPayload();
        $this->fakeDeepSeekRaw("Here is the result:\n".json_encode($payload)."\nThanks.");

        $post = $this->marketingPost();
        $result = app(MarketingSocialContentGenerator::class)->generate($post);

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_schema', $result['error']);
        $this->assertSame(MarketingPostStatus::NEEDS_ATTENTION->value, $post->refresh()->status);
    }

    public function test_single_envelope_response_is_normalized(): void
    {
        $payload = $this->socialPayload(['internal_title' => 'Envelope normalization across locations']);
        $this->fakeDeepSeekRaw((string) json_encode(['greplio_marketing_social' => $payload]));

        $post = $this->marketingPost();
        $result = app(MarketingSocialContentGenerator::class)->generate($post);

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame('Envelope normalization across locations', $post->refresh()->internal_title);
    }

    public function test_provider_fallback_is_used_when_the_primary_provider_fails(): void
    {
        config()->set('services.greplio.marketing.text.fallback_provider', 'openai');

        Http::fake([
            'https://deepseek.test/responses' => Http::response(['error' => ['message' => 'boom']], 500),
            'https://openai.test/v1/responses' => Http::response([
                'id' => 'resp_openai_1',
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => (string) json_encode($this->socialPayload([
                            'internal_title' => 'Fallback provider keeps the queue moving',
                        ])),
                    ]],
                ]],
                'usage' => ['input_tokens' => 5, 'output_tokens' => 5],
            ]),
        ]);

        $post = $this->marketingPost();
        $result = app(MarketingSocialContentGenerator::class)->generate($post);

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame('openai', $post->refresh()->generation_provider);
        $this->assertDatabaseHas('marketing_generation_runs', [
            'task' => GreplioAiTask::MARKETING_SOCIAL,
            'provider' => 'deepseek',
            'status' => MarketingGenerationStatus::FAILED->value,
        ]);
    }

    public function test_daily_ai_limit_is_enforced(): void
    {
        config()->set('services.greplio.marketing.daily_limits.social', 2);

        MarketingGenerationRun::query()->create([
            'task' => GreplioAiTask::MARKETING_SOCIAL,
            'status' => MarketingGenerationStatus::SUCCEEDED->value,
        ]);
        MarketingGenerationRun::query()->create([
            'task' => GreplioAiTask::MARKETING_SOCIAL,
            'status' => MarketingGenerationStatus::SUCCEEDED->value,
        ]);

        $this->fakeDeepSeekStructured($this->socialPayload());

        $post = $this->marketingPost();
        $result = app(MarketingSocialContentGenerator::class)->generate($post);

        $this->assertFalse($result['ok']);
        $this->assertSame('daily_limit_reached', $result['error']);
        Http::assertNothingSent();
    }

    public function test_marketing_tasks_are_registered_on_the_shared_router(): void
    {
        foreach (GreplioAiTask::marketing() as $task) {
            $this->assertContains($task, GreplioAiTask::supported());
        }

        $this->assertSame(
            (int) config('services.greplio.ai_manager.tasks.marketing_blog.max_output_tokens'),
            max(1, (int) config('services.greplio.ai_manager.tasks.marketing_blog.max_output_tokens')),
        );
    }

    public function test_seeded_defaults_are_idempotent(): void
    {
        $before = MarketingContentPillar::query()->count();

        $this->seed(MarketingDefaultsSeeder::class);

        $this->assertSame($before, MarketingContentPillar::query()->count());
    }
}
