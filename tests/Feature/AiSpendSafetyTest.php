<?php

namespace Tests\Feature;

use App\Jobs\RunAiResearchJob;
use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\ResearchService;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

class AiSpendSafetyTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.ai_brain.providers.deepseek.api_key', 'test-key');
        Cache::forget('ai-provider-out-of-credit:deepseek');
    }

    public function test_exhausted_credit_is_not_retried_and_not_counted_as_spend(): void
    {
        $this->seed(AiBrainSeeder::class);
        Http::fake(['*' => Http::response(['error' => ['message' => 'Insufficient Balance']], 402)]);
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();

        foreach (range(1, 2) as $attempt) {
            $reservation = app(BudgetGuard::class)->reserveOperation($feature, 'research', 'deepseek', 'deepseek-flash', 100);
            try {
                app(AiProviderRouter::class)->run('deepseek', 'deepseek-flash', ['prompt' => 'x']);
                $this->fail('Expected a failure.');
            } catch (AiBrainException $exception) {
                $this->assertSame('insufficient_credit', $exception->category);
                app(BudgetGuard::class)->settleFailure($reservation, $exception);
            }
            $this->assertSame('rejected_not_billed', $reservation->refresh()->cost_basis);
            $this->assertSame(0.0, (float) $reservation->estimated_cost_usd);
        }

        Http::assertSentCount(1);
    }

    public function test_a_module_over_its_limit_does_not_stop_the_modules_after_it(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        AiBrainFeature::query()->update(['next_research_at' => now()->addWeek(), 'research_cost_total' => 0, 'research_status' => 'idle']);
        [$blocked, $healthy] = AiBrainFeature::query()->where('research_enabled', true)->orderBy('sort')->take(2)->get()->all();
        $blocked->forceFill(['next_research_at' => null, 'research_cost_limit' => 0.5, 'research_cost_total' => 1])->save();
        $healthy->forceFill(['next_research_at' => null])->save();

        $this->assertSame(0, Artisan::call('ai-brain:dispatch-research'));

        Queue::assertPushed(RunAiResearchJob::class, 1);
        $this->assertSame(1, $healthy->researchRuns()->where('status', 'queued')->count());
    }

    public function test_scheduled_research_on_unchanged_sources_makes_no_second_ai_call(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $this->mock(ControlledWebsiteCollector::class, fn (MockInterface $mock) => $mock->shouldReceive('readPage')
            ->andReturn(['title' => 'Approved page', 'text' => 'Reply to reviews politely.']));
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $feature->researchRuns()->delete();
        $feature->forceFill(['research_cost_total' => 0, 'research_status' => 'idle'])->save();
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
            provider: 'deepseek',
            model: 'deepseek-flash',
            protocol: 'chat_completions',
            content: '{}',
            structured: [
                'summary' => 'Nothing new.',
                'no_change' => true,
                'findings' => [['finding' => 'Reply politely.', 'source_id' => 's1', 'source_url' => (string) collect((array) $feature->approved_sources)->map(fn ($source) => is_array($source) ? $source['url'] : $source)->first()]],
                'proposed_knowledge' => [],
            ],
            inputTokens: 100,
            outputTokens: 50,
            estimatedCost: 0.001,
        )));
        $service = app(ResearchService::class);

        $first = $service->execute($service->request($feature, 'scheduled'));
        $second = $service->execute($service->request($feature->refresh(), 'scheduled'));

        $this->assertSame('completed', $first->status);
        $this->assertSame('completed', $second->status);
        $this->assertSame('reused_unchanged_sources', $second->cost_basis);
        $this->assertSame($first->id, $second->findings['reused_run_id']);
    }
}
