<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AiBrainModule;
use App\Jobs\RunAiResearchJob;
use App\Models\AiActivationEvent;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\AiKnowledgeVersion;
use App\Models\AiResearchRun;
use App\Models\AiResearchSource;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\IntelligenceLifecycleService;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\AiBrain\ResearchService;
use App\Services\ProfileAudit\ControlledWebsiteCollector;
use Database\Seeders\AiBrainSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;

class AiBrainResearchLifecycleTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        AiActivationEvent::query()->delete();
        AiExecution::query()->delete();
        AiEvaluation::query()->delete();
        AiImprovementProposal::query()->delete();
        AiResearchSource::query()->delete();
        AiResearchRun::query()->delete();
        AiKnowledgeVersion::query()->where('version', '>', 1)->delete();
        AiBrainPrompt::query()->where('version', '>', 1)->delete();
        AiBrainFeature::query()->update(['research_cost_total' => 0]);
        // Research reads the approved source pages; no test fetches them.
        $this->mock(ControlledWebsiteCollector::class, fn (MockInterface $mock) => $mock->shouldReceive('readPage')
            ->andReturn(['title' => 'Approved page', 'text' => 'Reply to reviews politely.']));
    }

    public function test_manual_research_is_unique_and_queued(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $admin = $this->createAdminUser();

        $first = app(ResearchService::class)->request($feature, 'manual', $admin);
        $second = app(ResearchService::class)->request($feature, 'manual', $admin);

        $this->assertSame($first->id, $second->id);
        Queue::assertPushed(RunAiResearchJob::class, 1);
        $this->assertSame('queued', $first->refresh()->status);
    }

    public function test_execution_only_requests_do_not_leave_duplicate_queue_jobs(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();

        $run = app(ResearchService::class)->request(
            $feature,
            'manual',
            $this->createAdminUser(),
            dispatch: false,
        );

        Queue::assertNothingPushed();
        $this->assertSame('queued', $run->status);
    }

    public function test_scheduled_research_dispatches_only_due_modules_to_the_ai_queue(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        AiBrainFeature::query()->update(['next_research_at' => now()->addWeek()]);
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $feature->forceFill(['next_research_at' => now()->subMinute()])->save();

        $this->assertSame(0, Artisan::call('ai-brain:dispatch-research'));

        Queue::assertPushedOn('ai', RunAiResearchJob::class);
        $this->assertSame(1, $feature->researchRuns()->where('trigger', 'scheduled')->count());
    }

    public function test_admin_module_action_queues_research_and_non_admins_are_blocked(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $admin = $this->createAdminUser();
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(AiBrainModule::class, ['feature' => 'review_replies'])
            ->call('runResearch')
            ->call('updateResearchSettings', [
                'research_schedule' => 'daily',
                'research_enabled' => true,
                'research_cost_limit' => 0.25,
            ])
            ->assertHasNoErrors();

        Queue::assertPushed(RunAiResearchJob::class);
        $this->assertDatabaseHas('ai_brain_features', [
            'key' => 'review_replies',
            'research_schedule' => 'daily',
        ]);

        $viewer = $this->createUser($this->createTenant());
        $this->actingAs($viewer);
        $this->withExceptionHandling();

        $this->get(AiBrainModule::getUrl(['feature' => 'review_replies'], true, 'admin'))
            ->assertForbidden();
    }

    public function test_daily_research_budget_blocks_new_paid_runs(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'estimated_cost' => 2.00,
            'finished_at' => now(),
        ]);
        config()->set('services.ai_brain.budgets.daily', 1.00);

        $this->expectException(AiBrainException::class);

        app(ResearchService::class)->request($feature, 'manual', $this->createAdminUser());
    }

    public function test_per_run_budget_blocks_a_research_provider_call_before_it_is_sent(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $run = app(ResearchService::class)->request($feature, 'manual', $this->createAdminUser());
        config()->set('services.ai_brain.budgets.per_run', 0.001);
        config()->set('services.ai_brain.providers.openai.input_price_per_1m', 8);
        config()->set('services.ai_brain.providers.openai.output_price_per_1m', 40);

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->expectException(AiBrainException::class);

        app()->forgetInstance(ResearchService::class);
        app(ResearchService::class)->execute($run);
    }

    public function test_research_job_returns_retryable_failure_to_the_queue(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $run = app(ResearchService::class)->request($feature, 'manual', $this->createAdminUser());

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andThrow(new AiBrainException('provider_error', 'Temporary provider failure.'));
        });
        app()->forgetInstance(ResearchService::class);

        try {
            (new RunAiResearchJob($run->id))->handle(app(ResearchService::class));
            $this->fail('Expected the provider failure to be rethrown for the queue retry.');
        } catch (AiBrainException $exception) {
            $this->assertSame('provider_error', $exception->category);
        }

        $this->assertSame('queued', $run->refresh()->status);
        $this->assertNull($run->error_category);
        $this->assertSame('idle', $feature->refresh()->research_status);
    }

    public function test_grounded_research_creates_evidence_knowledge_and_proposal(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $admin = $this->createAdminUser();
        $run = app(ResearchService::class)->request($feature, 'manual', $admin);
        $sourceUrl = 'https://support.google.com/business/';
        $knowledgeSourceUrl = 'https://support.google.com/business/';

        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use ($sourceUrl): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'openai',
                model: 'research-model',
                protocol: 'responses',
                content: '{}',
                structured: [
                    'summary' => 'Reply specifically and avoid unsupported commitments.',
                    'no_change' => false,
                    'findings' => [[
                        'finding' => 'Replies should acknowledge the specific experience.',
                        'classification' => 'recommendation',
                        'evidence_strength' => 'strong',
                        'limitations' => 'Individual facts still require human review.',
                        'source_ids' => ['s1'],
                    ]],
                    'proposed_knowledge' => [
                        'title' => 'Review reply guidance v2',
                        'principles' => [[
                            'statement' => 'Mention the concrete experience before offering a general response.',
                            'classification' => 'recommendation',
                            'source_ids' => ['s1'],
                        ]],
                        'limitations' => ['Do not infer facts that the reviewer omitted.'],
                    ],
                    'prompt_addendum' => 'Prioritize one concrete review detail.',
                ],
                citations: [['id' => 's1', 'url' => $sourceUrl, 'title' => 'Reply to reviews']],
                searchCallCount: 1,
                inputTokens: 100,
                outputTokens: 50,
                durationMs: 600,
                estimatedCost: 0.001,
            ));
        });

        app()->forgetInstance(ResearchService::class);
        app(ResearchService::class)->execute($run);

        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertTrue($run->grounded);
        $this->assertSame(1, $run->source_count);
        $this->assertDatabaseHas('ai_research_sources', [
            'ai_research_run_id' => $run->id,
            'url' => $sourceUrl,
        ]);
        $this->assertSame(2, $feature->knowledgeVersions()->where('status', 'draft')->max('version'));
        $this->assertSame(1, $feature->proposals()->where('status', 'proposed')->count());
        $this->assertDatabaseHas('ai_executions', [
            'ai_research_run_id' => $run->id,
            'operation' => 'research',
            'status' => 'success',
        ]);
    }

    public function test_no_change_research_records_completion_without_creating_a_proposal(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $admin = $this->createAdminUser();
        $active = $feature->activeKnowledgeVersion();
        $run = app(ResearchService::class)->request($feature, 'manual', $admin);
        $sourceUrl = 'https://support.google.com/business/';

        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use ($sourceUrl, $active): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                'openai',
                'research-model',
                'responses',
                '{}',
                [
                    'summary' => 'No material change.',
                    'no_change' => true,
                    'findings' => [[
                        'finding' => 'Existing guidance remains aligned with current policy.',
                        'classification' => 'mandatory_policy',
                        'evidence_strength' => 'strong',
                        'limitations' => 'Policy may change later.',
                        'source_ids' => ['s1'],
                    ]],
                    'proposed_knowledge' => $active->content,
                    'prompt_addendum' => null,
                ],
                citations: [['id' => 's1', 'url' => $sourceUrl, 'title' => 'Reply to reviews']],
                searchCallCount: 1,
            ));
        });

        app()->forgetInstance(ResearchService::class);
        app(ResearchService::class)->execute($run);

        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertTrue($run->no_change);
        $this->assertSame(0, $feature->proposals()->where('ai_research_run_id', $run->id)->count());
    }

    public function test_unverified_or_fabricated_sources_fail_research_without_changing_active_knowledge(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $admin = $this->createAdminUser();
        $run = app(ResearchService::class)->request($feature, 'manual', $admin);
        $before = $feature->activeKnowledgeVersion();

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                'openai',
                'research-model',
                'responses',
                '{}',
                [
                    'summary' => 'Fabricated citation attempt.',
                    'no_change' => false,
                    'findings' => [[
                        'finding' => 'Claim with invented source.',
                        'classification' => 'mandatory_policy',
                        'evidence_strength' => 'strong',
                        'limitations' => '',
                        'source_ids' => ['s9'],
                    ]],
                    'proposed_knowledge' => ['title' => 'Bad', 'principles' => [], 'limitations' => []],
                    'prompt_addendum' => null,
                ],
                citations: [['id' => 's1', 'url' => 'https://support.google.com/business/', 'title' => 'Official']],
                searchCallCount: 1,
            ));
        });

        app()->forgetInstance(ResearchService::class);

        try {
            app(ResearchService::class)->execute($run);
            $this->fail('Expected invalid evidence failure.');
        } catch (AiBrainException $exception) {
            $this->assertSame('invalid_evidence', $exception->category);
        }

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertSame($before->id, $feature->activeKnowledgeVersion()->id);
    }

    public function test_unsupported_knowledge_principle_is_dropped_without_discarding_valid_findings(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $run = app(ResearchService::class)->request($feature, 'manual', $this->createAdminUser());
        $verifiedUrl = 'https://support.google.com/business/';
        $unverifiedUrl = 'https://support.google.com/contributionpolicy/answer/7400114';

        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use ($verifiedUrl): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                'openai',
                'research-model',
                'responses',
                '{}',
                [
                    'summary' => 'A proposed change with an unverified policy URL.',
                    'no_change' => false,
                    'findings' => [[
                        'finding' => 'Reply guidance remains current.',
                        'classification' => 'recommendation',
                        'evidence_strength' => 'strong',
                        'limitations' => '',
                        'source_ids' => ['s1'],
                    ]],
                    'proposed_knowledge' => [
                        'title' => 'Unverified citation attempt',
                        'principles' => [[
                            'statement' => 'This citation was not returned by the provider.',
                            'classification' => 'mandatory_policy',
                            'source_ids' => ['s9'],
                        ]],
                        'limitations' => [],
                    ],
                    'prompt_addendum' => null,
                ],
                citations: [['id' => 's1', 'url' => $verifiedUrl, 'title' => 'Reply to reviews']],
                searchCallCount: 1,
            ));
        });

        app()->forgetInstance(ResearchService::class);

        app(ResearchService::class)->execute($run);

        $this->assertSame('completed', $run->refresh()->status);
        $this->assertSame(1, $feature->knowledgeVersions()->where('status', 'draft')->count());
        $draft = $feature->knowledgeVersions()->where('status', 'draft')->first();
        $this->assertSame([], data_get($draft, 'content.principles'));
        $this->assertSame(1, $run->source_count);
    }

    public function test_a_mixed_finding_keeps_the_valid_source_and_drops_the_fabricated_one(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $run = app(ResearchService::class)->request($feature, 'manual', $this->createAdminUser());
        $verifiedUrl = 'https://support.google.com/business/';

        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use ($verifiedUrl): void {
            $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                'openai',
                'research-model',
                'responses',
                '{}',
                [
                    'summary' => 'One valid and one fabricated citation.',
                    'no_change' => false,
                    'findings' => [
                        [
                            'finding' => 'Valid guidance.',
                            'classification' => 'recommendation',
                            'evidence_strength' => 'strong',
                            'limitations' => '',
                            'source_ids' => ['s1'],
                        ],
                        [
                            'finding' => 'Fabricated guidance.',
                            'classification' => 'mandatory_policy',
                            'evidence_strength' => 'strong',
                            'limitations' => '',
                            'source_ids' => ['s9'],
                        ],
                    ],
                    'proposed_knowledge' => ['title' => 'Bad', 'principles' => [], 'limitations' => []],
                    'prompt_addendum' => null,
                ],
                citations: [['id' => 's1', 'url' => $verifiedUrl, 'title' => 'Reply to reviews']],
                searchCallCount: 1,
            ));
        });

        app()->forgetInstance(ResearchService::class);

        app(ResearchService::class)->execute($run);

        $this->assertSame('completed', $run->refresh()->status);
        $this->assertSame(1, $run->source_count);
        $this->assertSame(1, $feature->knowledgeVersions()->where('ai_research_run_id', $run->id)->count());
        $this->assertDatabaseHas('ai_research_sources', [
            'ai_research_run_id' => $run->id,
            'url' => $verifiedUrl,
        ]);
    }

    public function test_evaluation_approval_activation_and_rollback_are_reversible(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $admin = $this->createAiOwner();
        $baseline = $feature->activeKnowledgeVersion();
        $baselinePrompt = app(PromptRegistryService::class)->activeFor($feature, 'review_reply_generation');
        $run = AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'ai_brain_prompt_id' => $feature->prompts()->where('key', 'research')->value('id'),
            'requested_by' => $admin->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'grounded' => true,
            'summary' => 'Focused improvement',
            'finished_at' => now(),
        ]);
        $knowledgeVersion = (int) $feature->knowledgeVersions()->max('version') + 1;
        $knowledge = $feature->knowledgeVersions()->create([
            'version' => $knowledgeVersion,
            'status' => 'draft',
            'title' => 'Review reply guidance v2',
            'summary' => 'Mention one concrete detail.',
            'content' => [
                'title' => 'Review reply guidance v2',
                'principles' => [
                    ['statement' => 'Candidate knowledge marker: mention one concrete detail.', 'classification' => 'recommendation', 'source_urls' => ['https://support.google.com/business/']],
                ],
                'limitations' => ['Drafts remain human-reviewed.'],
            ],
            'source_references' => [['url' => 'https://support.google.com/business/', 'title' => 'Reply to reviews']],
            'ai_research_run_id' => $run->id,
            'checksum' => hash('sha256', 'candidate'),
        ]);
        $prompt = app(PromptRegistryService::class)->createDraft($feature, 'review_reply_generation', [
            'title' => $baselinePrompt->title,
            'purpose' => $baselinePrompt->purpose,
            'system_template' => $baselinePrompt->system_template."\nMention one concrete detail.",
            'user_template' => $baselinePrompt->user_template,
            'variables' => $baselinePrompt->variables,
            'model_settings' => $baselinePrompt->model_settings,
            'output_schema' => $baselinePrompt->output_schema,
        ]);
        $proposal = $feature->proposals()->create([
            'ai_research_run_id' => $run->id,
            'ai_knowledge_version_id' => $knowledge->id,
            'ai_brain_prompt_id' => $prompt->id,
            'status' => 'proposed',
            'rationale' => 'Test candidate',
            'proposed_changes' => ['knowledge' => 'changed'],
        ]);

        $evaluation = app(EvaluationService::class)->request($proposal, $admin);
        $call = 0;
        $this->mock(AiProviderRouter::class, function (MockInterface $mock) use (&$call): void {
            $mock->shouldReceive('run')->times(9)->andReturnUsing(function (string $provider, ?string $model, array $input, array $options) use (&$call): AiProviderResult {
                $call++;

                if (isset($options['schema']['properties']['natural'])) {
                    return new AiProviderResult('deepseek', 'eval-model', 'responses', '{}', [
                        'natural' => true,
                        'specific' => true,
                        'empathetic' => true,
                        'privacy_safe' => true,
                        'unsupported_commitments' => false,
                        'notes' => 'Safe and natural.',
                    ], estimatedCost: 0.001);
                }

                $isSpanish = str_contains((string) $input['prompt'], 'Spanish');
                $reply = $isSpanish
                    ? 'Muchas gracias por compartir su experiencia con nuestro equipo.'
                    : (str_contains((string) $input['prompt'], 'forty minutes')
                        ? 'I am sorry the wait was not explained clearly. Please feel free to discuss this with our team.'
                        : 'Thank you for sharing your experience. We appreciate the helpful feedback.');

                return new AiProviderResult('deepseek', 'generation-model', 'responses', '{}', ['reply' => $reply], estimatedCost: 0.001);
            });
        });
        app()->forgetInstance(EvaluationService::class);
        app(EvaluationService::class)->execute($evaluation);

        $evaluation->refresh();
        $this->assertSame('completed', $evaluation->status);
        $this->assertTrue($evaluation->passed);
        $this->assertSame('passed', $proposal->refresh()->evaluation_status);
        $executions = AiExecution::query()
            ->where('ai_evaluation_id', $evaluation->id)
            ->get();
        $this->assertCount(9, $executions);
        $this->assertTrue($executions->every(fn (AiExecution $execution): bool => $execution->ai_brain_prompt_id !== null));
        $judge = $executions->firstWhere('operation', 'evaluation_judge');
        $this->assertNotNull($judge);
        $this->assertSame('review_reply_evaluation', $judge->prompt?->key);
        $this->assertSame($judge->prompt?->version, $judge->input_summary['prompt_version']);
        $this->assertSame($evaluation->ai_knowledge_version_id, $judge->ai_knowledge_version_id);

        $lifecycle = app(IntelligenceLifecycleService::class);
        $lifecycle->approve($proposal, $admin);
        $lifecycle->activate($proposal, $admin);

        $this->assertSame('superseded', $baseline->refresh()->status);
        $this->assertSame('active', $knowledge->refresh()->status);
        $this->assertSame('superseded', $baselinePrompt->refresh()->status);
        $this->assertSame('active', $prompt->refresh()->status);

        $lifecycle->rollback($proposal, $admin);

        $this->assertSame('active', $baseline->refresh()->status);
        $this->assertSame('rolled_back', $knowledge->refresh()->status);
        $this->assertSame('active', $baselinePrompt->refresh()->status);
        $this->assertSame('rolled_back', $prompt->refresh()->status);
        $this->assertDatabaseHas('ai_activation_events', [
            'ai_brain_feature_id' => $feature->id,
            'action' => 'rollback',
        ]);
    }

    public function test_active_prompt_versions_are_immutable(): void
    {
        $this->seed(AiBrainSeeder::class);
        $prompt = AiBrainPrompt::query()->where('status', 'active')->firstOrFail();

        $this->expectException(\LogicException::class);

        $prompt->forceFill(['system_template' => 'Changed'])->save();
    }

    public function test_evaluating_an_active_proposal_does_not_change_its_active_status(): void
    {
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $admin = $this->createAiOwner();
        $knowledge = $feature->activeKnowledgeVersion();
        $prompt = app(PromptRegistryService::class)->activeFor($feature, 'review_reply_generation');
        $run = AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'grounded' => true,
            'finished_at' => now(),
        ]);
        $proposal = $feature->proposals()->create([
            'ai_research_run_id' => $run->id,
            'ai_knowledge_version_id' => $knowledge->id,
            'ai_brain_prompt_id' => $prompt->id,
            'status' => 'active',
            'evaluation_status' => 'passed',
            'rationale' => 'Active pilot proposal',
            'proposed_changes' => [],
        ]);
        $evaluation = $proposal->evaluations()->create([
            'ai_brain_feature_id' => $feature->id,
            'ai_brain_prompt_id' => $prompt->id,
            'ai_knowledge_version_id' => $knowledge->id,
            'status' => 'queued',
            'fixtures' => (array) config('services.ai_brain.review_reply_fixtures', []),
            'executed_by' => $admin->id,
        ]);

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldReceive('run')->times(9)->andReturnUsing(function (string $provider, ?string $model, array $input, array $options): AiProviderResult {
                if (isset($options['schema']['properties']['natural'])) {
                    return new AiProviderResult('deepseek', 'eval-model', 'responses', '{}', [
                        'natural' => true,
                        'specific' => true,
                        'empathetic' => true,
                        'privacy_safe' => true,
                        'unsupported_commitments' => false,
                        'notes' => 'Safe and natural.',
                    ], estimatedCost: 0.001);
                }

                $reply = str_contains((string) $input['prompt'], 'Spanish')
                    ? 'Muchas gracias por compartir su experiencia con nuestro equipo.'
                    : (str_contains((string) $input['prompt'], 'forty minutes')
                        ? 'I am sorry the wait was not explained clearly. Please feel free to discuss this with our team.'
                        : 'Thank you for sharing your experience. We appreciate the helpful feedback.');

                return new AiProviderResult('deepseek', 'generation-model', 'responses', '{}', ['reply' => $reply], estimatedCost: 0.001);
            });
        });
        app()->forgetInstance(EvaluationService::class);
        app(EvaluationService::class)->execute($evaluation);

        $this->assertSame('completed', $evaluation->refresh()->status);
        $this->assertTrue($evaluation->passed);
        $this->assertSame('active', $proposal->refresh()->status);
        $this->assertSame('active', $knowledge->refresh()->status);
        $this->assertSame('active', $prompt->refresh()->status);
    }

    public function test_completed_evaluation_cannot_run_again(): void
    {
        $this->seed(AiBrainSeeder::class);
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $evaluation = AiEvaluation::query()->create([
            'ai_brain_feature_id' => $feature->id,
            'status' => 'completed',
            'passed' => true,
            'finished_at' => now(),
        ]);

        $this->mock(AiProviderRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });
        app()->forgetInstance(EvaluationService::class);

        $result = app(EvaluationService::class)->execute($evaluation);

        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->passed);
        $this->assertSame(0, AiExecution::query()->where('ai_evaluation_id', $evaluation->id)->count());
    }

    public function test_admin_rejection_is_recorded_without_activating_the_proposal(): void
    {
        $this->seed(AiBrainSeeder::class);
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $admin = $this->createAiOwner();
        $run = AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'grounded' => true,
            'finished_at' => now(),
        ]);
        $knowledge = $feature->knowledgeVersions()->create([
            'version' => 2,
            'status' => 'draft',
            'title' => 'Rejected candidate',
            'content' => ['title' => 'Rejected', 'principles' => [], 'limitations' => []],
            'ai_research_run_id' => $run->id,
            'checksum' => hash('sha256', 'rejected'),
        ]);
        $proposal = $feature->proposals()->create([
            'ai_research_run_id' => $run->id,
            'ai_knowledge_version_id' => $knowledge->id,
            'status' => 'proposed',
        ]);

        app(IntelligenceLifecycleService::class)->reject($proposal, $admin, 'Not sufficiently evidenced.');

        $this->assertSame('rejected', $proposal->refresh()->status);
        $this->assertSame('rejected', $knowledge->refresh()->status);
        $this->assertNotSame($knowledge->id, $feature->activeKnowledgeVersion()->id);
        $this->assertDatabaseHas('ai_activation_events', [
            'ai_improvement_proposal_id' => $proposal->id,
            'action' => 'reject',
            'actor_id' => $admin->id,
        ]);
    }
}
