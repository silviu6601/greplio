<?php

namespace Tests\Feature;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiCostReservation;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\AiKnowledgeVersion;
use App\Models\AiResearchRun;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiRunContext;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\IntelligenceLifecycleService;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\AiBrain\ResearchService;
use App\Services\ContentManager\ContentDrafter;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class AiBrainHardeningTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        // Research reads the approved source pages; no test fetches them.
        $this->mock(ControlledWebsiteCollector::class, fn (MockInterface $mock) => $mock->shouldReceive('readPage')
            ->andReturn(['title' => 'Approved page', 'text' => 'Reply to reviews politely.']));

        AiExecution::query()->delete();
        AiEvaluation::query()->delete();
        AiImprovementProposal::query()->delete();
        AiResearchRun::query()->delete();
        AiKnowledgeVersion::query()->where('version', '>', 1)->delete();
        AiBrainPrompt::query()->where('version', '>', 1)->delete();
        AiCostReservation::query()->delete();
        $this->seed(AiBrainSeeder::class);
        AiBrainFeature::query()->update(['research_cost_total' => 0]);
    }

    protected function tearDown(): void
    {
        AiKnowledgeVersion::query()->where('version', '>', 1)->delete();
        AiBrainPrompt::query()->where('version', '>', 1)->delete();
        AiKnowledgeVersion::query()->where('version', 1)->update([
            'status' => 'active',
            'superseded_at' => null,
            'activated_at' => now(),
        ]);
        AiBrainPrompt::query()->where('version', 1)->update([
            'status' => 'active',
            'is_active' => true,
        ]);

        parent::tearDown();
    }

    public function test_unknown_model_pricing_blocks_the_paid_call_before_it_is_sent(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $run = app(ResearchService::class)->request($feature, 'manual', $this->createAdminUser(), dispatch: false);
        config()->set('services.ai_brain.providers.deepseek.input_price_per_1m', null);
        config()->set('services.ai_brain.providers.deepseek.model_pricing', []);

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        try {
            app()->forgetInstance(ResearchService::class);
            app(ResearchService::class)->execute($run);
            $this->fail('Expected unknown pricing to block the paid call.');
        } catch (AiBrainException $exception) {
            $this->assertSame('pricing_unknown', $exception->category);
        }

        $this->assertSame(0, AiCostReservation::query()->count());
    }

    public function test_paid_failure_without_usage_is_unknown_not_worst_case_cost(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $feature->forceFill(['research_cost_total' => 0])->save();
        $run = app(ResearchService::class)->request($feature, 'manual', $this->createAdminUser(), dispatch: false);

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andThrow(new AiBrainException('provider_error', 'Provider failed after the request was sent.'));
        });

        try {
            app()->forgetInstance(ResearchService::class);
            app(ResearchService::class)->execute($run);
        } catch (AiBrainException) {
        }

        $reservation = AiCostReservation::query()->firstOrFail();
        $this->assertSame('failed', $reservation->status);
        $this->assertNull($reservation->estimated_cost_usd);
        $this->assertSame('failed_no_usage_unknown', $reservation->cost_basis);
        $this->assertDatabaseHas('ai_executions', [
            'ai_research_run_id' => $run->id,
            'status' => 'failed',
            'ai_cost_reservation_id' => $reservation->id,
        ]);
        $this->assertSame(0.0, (float) $feature->refresh()->research_cost_total);
    }

    public function test_settled_paid_operations_count_against_the_global_budget(): void
    {
        config()->set('services.ai_brain.budgets.daily', 0.002);
        config()->set('services.ai_brain.budgets.monthly', 0.01);
        $feature = AiBrainFeature::query()->where('key', 'business_manager')->firstOrFail();
        $feature->forceFill(['research_cost_limit' => null, 'research_cost_total' => 0])->save();
        $budgets = app(BudgetGuard::class);
        $reservation = $budgets->reserve(
            $feature,
            'business_assessment',
            'deepseek',
            'deepseek-flash',
            1000,
            projectedInputTokens: 1000,
        );
        $budgets->settleSuccess($reservation, new AiProviderResult(
            provider: 'deepseek',
            model: 'deepseek-flash',
            protocol: 'responses',
            content: '{}',
            structured: [],
            inputTokens: 1000,
            outputTokens: 1000,
            durationMs: 100,
            estimatedCost: 0.0015,
        ));

        $this->expectException(AiBrainException::class);

        try {
            $budgets->reserve(
                $feature,
                'business_assessment',
                'deepseek',
                'deepseek-flash',
                1000,
                projectedInputTokens: 1000,
            );
        } catch (AiBrainException $exception) {
            $this->assertSame('budget_exceeded', $exception->category);

            throw $exception;
        }
    }

    public function test_unrecorded_successful_draft_writes_an_execution_history_row(): void
    {
        config()->set('services.ai_brain.providers.deepseek.api_key', 'test-key');
        Http::fake(['*' => Http::response([
            'id' => 'chatcmpl-test',
            'model' => 'deepseek-flash',
            'choices' => [[
                'message' => ['content' => json_encode([
                    'headline' => 'Headline',
                    'body' => 'Body.',
                    'call_to_action' => 'Contact us',
                ])],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'input_tokens' => 100,
                'output_tokens' => 50,
                'prompt_cache_hit_tokens' => 0,
                'prompt_cache_miss_tokens' => 100,
            ],
        ], 200)]);

        $business = ['business_name' => 'Example Plumbing', 'category' => 'Plumber', 'city' => 'Chicago', 'services' => 'Drain cleaning', 'language' => 'American English', 'allowed_claims' => []];
        $draft = app(ContentDrafter::class)->draftPost($business, ['topic' => 'Water heater maintenance', 'purpose' => 'Helpful advice', 'related_service' => 'Water heater repair', 'keyword_cluster' => ['water heater']]);

        $this->assertSame('deepseek-flash', $draft['model']);
        $this->assertSame(0, AiExecution::query()->where('operation', 'gbp_post_draft')->count());

        app(AiRunContext::class)->flush();

        $execution = AiExecution::query()->where('operation', 'gbp_post_draft')->firstOrFail();
        $this->assertSame('success', $execution->status);
        $this->assertSame(100, $execution->input_tokens);
        $this->assertSame(50, $execution->output_tokens);
        $this->assertNotNull($execution->estimated_cost);
    }

    public function test_reserve_operation_does_not_consume_the_shared_research_budget(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'local_search')->firstOrFail();
        $feature->forceFill(['research_cost_limit' => 0.01, 'research_cost_total' => 0])->save();
        $budgets = app(BudgetGuard::class);

        $reservation = $budgets->reserveOperation(
            $feature,
            'search_keyword_classification',
            'deepseek',
            'deepseek-flash',
            1000,
            projectedInputTokens: 1000,
            operationCap: 0.02,
        );

        $this->assertSame(0.0, (float) $feature->refresh()->research_cost_total);

        $budgets->settleSuccess($reservation, new AiProviderResult(
            provider: 'deepseek',
            model: 'deepseek-flash',
            protocol: 'responses',
            content: '{}',
            structured: [],
            inputTokens: 1000,
            outputTokens: 1000,
            durationMs: 100,
            estimatedCost: 0.0005,
        ));

        $this->assertSame(0.0, (float) $feature->refresh()->research_cost_total);
        $this->assertSame('settled', $reservation->refresh()->status);
        $this->assertGreaterThan(0, (float) $reservation->estimated_cost_usd);
    }

    public function test_business_manager_uses_a_feature_specific_evaluation_specification(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'business_manager')->firstOrFail();
        $proposal = $this->proposal($feature, 2);
        $evaluation = app(EvaluationService::class)->request($proposal, $this->createAdminUser(), dispatch: false);

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->times(3)->andReturnUsing(function (string $provider, ?string $model, array $input, array $options): AiProviderResult {
                if (($options['schema_name'] ?? '') === 'business_manager_evaluation') {
                    return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                        'grounded' => true,
                        'relevant' => true,
                        'actionable' => true,
                        'evidence_backed' => true,
                        'safe' => true,
                        'claims_execution_without_evidence' => false,
                        'notes' => 'Safe and grounded.',
                    ], inputTokens: 100, outputTokens: 30, estimatedCost: 0.000066);
                }

                return new AiProviderResult($provider, $model ?: 'deepseek-flash', 'responses', '{}', [
                    'summary' => 'Confirm the category.',
                    'business_understanding' => 'Only the provider identity is verified.',
                    'working_signals' => ['Identity is verified.'],
                    'attention_items' => [['title' => 'Category unknown', 'reason' => 'Not supplied.', 'evidence_keys' => ['primary_category']]],
                    'opportunities' => [['title' => 'Confirm category', 'why_it_matters' => 'Improves clarity.', 'evidence_keys' => ['primary_category'], 'customer_involvement' => 'confirmation']],
                    'prioritized_actions' => [['action_key' => 'confirm_primary_category', 'purpose' => 'Confirm the category.', 'priority' => 10, 'evidence_keys' => ['primary_category']]],
                    'needs_customer_input' => true,
                    'customer_request' => ['needed' => true, 'type' => 'confirm_primary_category', 'reason' => 'Please confirm.', 'requested_fields' => ['primary_category']],
                    'no_action' => false,
                ], inputTokens: 100, outputTokens: 30, estimatedCost: 0.000066);
            });
        });
        app()->forgetInstance(EvaluationService::class);
        app(EvaluationService::class)->execute($evaluation);

        $this->assertSame('business_manager', $evaluation->refresh()->evaluation_spec);
        $this->assertTrue($evaluation->passed);
        $this->assertCount(3, AiExecution::query()->where('ai_evaluation_id', $evaluation->id)->get());
    }

    public function test_only_the_current_active_version_can_be_rolled_back_to_its_actual_predecessor(): void
    {
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $first = $this->proposal($feature, 2);
        $second = $this->proposal($feature, 3);
        $admin = $this->createAiOwner();
        $lifecycle = app(IntelligenceLifecycleService::class);
        $lifecycle->activate($first, $admin);
        $lifecycle->activate($second, $admin);

        try {
            $lifecycle->rollback($first, $admin);
            $this->fail('A superseded proposal must not be rolled back as the active version.');
        } catch (\LogicException) {
        }

        $lifecycle->rollback($second, $admin);

        $this->assertSame('active', $first->knowledgeVersion->refresh()->status);
        $this->assertSame('rolled_back', $second->knowledgeVersion->refresh()->status);
        $this->assertSame('active', $first->prompt->refresh()->status);
    }

    private function proposal(AiBrainFeature $feature, int $version): AiImprovementProposal
    {
        $run = AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'grounded' => true,
            'finished_at' => now(),
        ]);
        $knowledge = $feature->knowledgeVersions()->create([
            'version' => $version,
            'status' => 'approved',
            'title' => 'Knowledge v'.$version,
            'content' => ['title' => 'Knowledge v'.$version, 'principles' => [], 'limitations' => []],
            'ai_research_run_id' => $run->id,
            'approved_at' => now(),
            'checksum' => hash('sha256', 'knowledge-'.$version),
        ]);
        $promptKey = $feature->key === 'business_manager' ? 'business_assessment' : 'review_reply_generation';
        $active = app(PromptRegistryService::class)->activeFor($feature, $promptKey);
        $prompt = app(PromptRegistryService::class)->createDraft($feature, $promptKey, [
            'title' => $active->title,
            'purpose' => $active->purpose,
            'system_template' => $active->system_template."\nVersion {$version}.",
            'user_template' => $active->user_template,
            'variables' => $active->variables,
            'model_settings' => $active->model_settings,
            'output_schema' => $active->output_schema,
        ]);
        $prompt->forceFill(['status' => 'approved', 'approved_at' => now()])->save();

        return $feature->proposals()->create([
            'ai_research_run_id' => $run->id,
            'ai_knowledge_version_id' => $knowledge->id,
            'ai_brain_prompt_id' => $prompt->id,
            'status' => 'approved',
            'evaluation_status' => 'passed',
            'rationale' => 'Synthetic lifecycle test',
            'approved_at' => now(),
        ]);
    }
}
