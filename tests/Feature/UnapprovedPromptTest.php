<?php

namespace Tests\Feature;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\GrowthReport\KeywordDiscovery;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
use Database\Seeders\AiBrainSeeder;
use Mockery\MockInterface;

/** Production must never fall back to a draft prompt. */
class UnapprovedPromptTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AiBrainSeeder::class);
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['profile_audit.development_tier' => 'production']);
        $this->mock(AiProviderRouter::class, fn (MockInterface $router) => $router->shouldNotReceive('run'));
    }

    public function test_production_runs_no_keyword_discovery_without_an_approved_version(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        app(PromptRegistryService::class)->createDraft($feature, KeywordDiscovery::KEY, ['system_template' => 'draft', 'variables' => ['evidence']]);

        $this->assertSame([], app(KeywordDiscovery::class)->propose(['category' => 'Plumber'], 'uuid'));
    }

    public function test_production_refuses_a_draft_and_runs_nothing(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $result = app(ProfileAssessmentAi::class)->run('website', ['website.text' => 'We repair drains.']);
        $this->assertSame('not_run', $result['status']);

        $this->expectException(AiBrainException::class);
        app(PromptRegistryService::class)->runnable($feature, 'anything', fn () => throw new \RuntimeException('The draft must not be built.'));
    }
}
