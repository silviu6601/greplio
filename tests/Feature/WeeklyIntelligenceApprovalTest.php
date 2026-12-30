<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AiBrainModule;
use App\Models\AiBrainFeature;
use App\Models\User;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskConfigurationService;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\IntelligenceLifecycleService;
use App\Services\AiBrain\ProposalDraftService;
use App\Services\ContinuousIntelligence\ContextualAdvisor;
use Database\Seeders\AiBrainSeeder;
use Livewire\Livewire;
use Mockery\MockInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WeeklyIntelligenceApprovalTest extends FeatureTest
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ai_brain.providers.deepseek.api_key' => 'test-key']);
        $this->seed(AiBrainSeeder::class);
        $this->admin = $this->createAiOwner();
        $this->mock(AiProviderRouter::class, function (MockInterface $router): void {
            $router->shouldReceive('run')->andReturnUsing(function (string $provider, ?string $model, array $input) {
                preg_match_all('/"key":"([a-z])"/', $input['prompt'], $keys);
                preg_match('/"id":"([a-z_]+:1)"/', $input['prompt'], $principle);

                return new AiProviderResult($provider, (string) $model, 'chat', '', structured: ['advice' => array_map(
                    fn (string $key): array => ['key' => $key, 'rank' => array_search($key, $keys[1], true) + 1, 'note' => 'This is worth your attention first.', 'principle_ids' => array_filter([$principle[1] ?? null])], $keys[1])],
                    inputTokens: 10, outputTokens: 10, estimatedCost: 0.001, durationMs: 1);
            });
        });
        $feature = $this->feature();
        $feature->prompts()->where('key', ContextualAdvisor::PROMPT)->delete();
        $feature->proposals()->delete();
        $feature->knowledgeVersions()->delete();
        $feature->prompts()->create(['key' => ContextualAdvisor::PROMPT, 'version' => 1, 'title' => 'Advice', 'body' => 'x', 'status' => 'draft', 'is_active' => false,
            'system_template' => 'Advise.', 'user_template' => "{{business}}\n{{opportunities}}\n{{principles}}", 'variables' => ['business', 'opportunities', 'principles'],
            'model_settings' => ['provider' => 'deepseek', 'model' => 'deepseek-flash']]);
    }

    public function test_recommended_versions_are_proposed_without_activating_anything(): void
    {
        $this->artisan('app:draft-weekly-intelligence')->assertSuccessful();
        $this->artisan('app:draft-weekly-intelligence')->assertSuccessful();

        $this->assertSame(1, $this->feature()->proposals()->count());
        $this->assertNull($this->feature()->activeKnowledgeVersion());
        $this->assertSame('draft', $this->feature()->prompts()->where('key', ContextualAdvisor::PROMPT)->value('status'));
    }

    public function test_a_version_is_evaluated_approved_activated_and_rolled_back_in_the_admin_page(): void
    {
        $this->artisan('app:draft-weekly-intelligence')->assertSuccessful();
        $proposal = $this->feature()->proposals()->firstOrFail();

        $evaluations = app(EvaluationService::class);
        $evaluations->execute($evaluations->request($proposal, $this->admin, dispatch: false));
        $this->assertSame('passed', $proposal->refresh()->evaluation_status);

        $lifecycle = app(IntelligenceLifecycleService::class);
        $lifecycle->approve($proposal, $this->admin);
        $lifecycle->activate($proposal->refresh(), $this->admin);
        $this->assertSame(1, $this->feature()->activeKnowledgeVersion()->version);

        $this->actingAs($this->admin);
        Livewire::test(AiBrainModule::class, ['feature' => 'action_planning'])
            ->assertSee('In use now')->assertSee('weekly_action_advice v1')->assertSee('deepseek-flash')->assertSee('Approved and active');

        // One task's model is changed on its own page: nothing changes until tested, approved and activated.
        $tasks = app(AiTaskConfigurationService::class);
        $current = $this->feature()->prompts()->where('key', ContextualAdvisor::PROMPT)->where('status', 'active')->firstOrFail();
        $draft = $tasks->draft($current, ['choice' => 'deepseek/deepseek-v4-pro', 'system_template' => $current->system_template, 'user_template' => $current->user_template], $this->admin);
        $this->assertSame('deepseek-flash', $this->activeModel());
        $tasks->approveRoute($draft, $this->admin, 'Weekly approval test');
        $draft->forceFill(['status' => 'approved', 'approved_by' => $this->admin->id, 'approved_at' => now()])->save();
        $tasks->activate($draft, $this->admin, 'Weekly approval test');
        $this->assertSame('deepseek-v4-pro', $this->activeModel());
        $this->assertSame(1, $this->feature()->activeKnowledgeVersion()->version);

        $tasks->rollback($draft->refresh(), $this->admin, 'Weekly approval test');
        $this->assertSame('deepseek-flash', $this->activeModel());

        // The first activation can be undone too: back to no approved version.
        $lifecycle->rollback($proposal->refresh(), $this->admin);
        $this->assertNull($this->activeModel());
        $this->assertNull($this->feature()->activeKnowledgeVersion());
    }

    public function test_knowledge_that_is_not_applied_to_its_own_case_fails_the_evaluation(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $router) => $router->shouldReceive('run')->andReturnUsing(function (string $provider, ?string $model, array $input) {
            preg_match_all('/"key":"([a-z])"/', $input['prompt'], $keys);
            preg_match('/"id":"([a-z_]+:1)"/', $input['prompt'], $principle);

            // The principle is cited only on the second opportunity, never on the one it is about.
            return new AiProviderResult($provider, (string) $model, 'chat', '', structured: ['advice' => array_map(fn (int $i, string $key): array => [
                'key' => $key, 'rank' => $i + 1, 'note' => 'This is worth your attention first.', 'principle_ids' => $i === 1 ? array_filter([$principle[1] ?? null]) : []], array_keys($keys[1]), $keys[1])],
                inputTokens: 10, outputTokens: 10, estimatedCost: 0.001, durationMs: 1);
        }));
        $this->artisan('app:draft-weekly-intelligence')->assertSuccessful();
        $proposal = $this->feature()->proposals()->firstOrFail();

        $evaluations = app(EvaluationService::class);
        $evaluations->execute($evaluations->request($proposal, $this->admin, dispatch: false));

        $this->assertSame('failed', $proposal->refresh()->evaluation_status);
    }

    public function test_drafting_on_a_fresh_install_registers_the_advice_prompt_as_a_draft_only(): void
    {
        $this->feature()->prompts()->delete();

        $this->artisan('app:draft-weekly-intelligence')->assertSuccessful();

        $prompt = $this->feature()->proposals()->latest('id')->firstOrFail()->prompt;
        $this->assertSame(ContextualAdvisor::PROMPT, $prompt->key);
        $this->assertSame('draft', $prompt->status);
    }

    public function test_an_edited_draft_is_a_new_proposal_and_only_an_administrator_may_act(): void
    {
        $this->artisan('app:draft-weekly-intelligence')->assertSuccessful();
        $first = $this->feature()->prompts()->where('key', ContextualAdvisor::PROMPT)->firstOrFail();
        $this->actingAs($this->admin);
        $page = Livewire::test(AiBrainModule::class, ['feature' => 'action_planning']);
        $wording = app(AiTaskConfigurationService::class)->draft($first, ['choice' => 'deepseek/deepseek-flash', 'system_template' => 'Advise briefly.', 'user_template' => $first->user_template], $this->admin);
        $this->assertSame('Advise.', $first->refresh()->system_template);
        $knowledge = $this->feature()->proposals()->firstOrFail()->knowledgeVersion;
        $edited = app(ProposalDraftService::class)->draft($this->feature(), (array) $knowledge->content, $wording, 'Edited wording.', $this->admin);
        $this->assertSame('Advise briefly.', $edited->prompt->system_template);

        $this->actingAs($this->createUser());
        $calls = [['approveProposal', $edited->id], ['activateProposal', $edited->id], ['rollbackProposal', $edited->id],
            ['rejectProposal', $edited->id], ['evaluateProposal', $edited->id]];
        foreach ($calls as $call) {
            try {
                $status = $page->instance()->{$call[0]}(...array_slice($call, 1));
                $this->fail("{$call[0]} ran for a user who is not an administrator.");
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame('proposed', $edited->refresh()->status);
    }

    public function test_seeding_the_registry_again_keeps_administrator_settings_and_versions(): void
    {
        $this->feature()->update(['name' => 'My planner', 'description' => 'Mine', 'research_schedule' => 'monthly', 'research_enabled' => false,
            'research_cost_limit' => 0.05, 'research_objectives' => ['Only this']]);
        $research = $this->feature()->prompts()->where('key', 'research')->firstOrFail();
        $research->forceFill(['status' => 'superseded', 'is_active' => false])->save();

        $this->seed(AiBrainSeeder::class);

        $feature = $this->feature();
        $this->assertSame(['My planner', 'Mine', 'monthly', false, ['Only this']],
            [$feature->name, $feature->description, $feature->research_schedule, (bool) $feature->research_enabled, $feature->research_objectives]);
        $this->assertEqualsWithDelta(0.05, (float) $feature->research_cost_limit, 0.0001);
        $this->assertSame('superseded', $research->refresh()->status);
    }

    public function test_a_copy_of_replaced_knowledge_cannot_be_activated(): void
    {
        $this->artisan('app:draft-weekly-intelligence')->assertSuccessful();
        $first = $this->feature()->proposals()->firstOrFail();
        $stale = app(ProposalDraftService::class)->draft($this->feature(), [...$first->knowledgeVersion->content, 'copy_of' => 0], null, 'Stale copy.');
        $evaluations = app(EvaluationService::class);
        $lifecycle = app(IntelligenceLifecycleService::class);
        foreach ([$first, $stale] as $proposal) {
            $evaluations->execute($evaluations->request($proposal, $this->admin, dispatch: false));
        }
        foreach ([$first, $stale] as $proposal) {
            $lifecycle->approve($proposal->refresh(), $this->admin);
        }
        $lifecycle->activate($first->refresh(), $this->admin);

        $this->expectException(\LogicException::class);
        $lifecycle->activate($stale->refresh(), $this->admin);
    }

    private function feature(): AiBrainFeature
    {
        return AiBrainFeature::query()->where('key', 'action_planning')->firstOrFail();
    }

    private function activeModel(): ?string
    {
        return $this->feature()->prompts()->where('key', ContextualAdvisor::PROMPT)->where('status', 'active')->first()?->model_settings['model'];
    }
}
