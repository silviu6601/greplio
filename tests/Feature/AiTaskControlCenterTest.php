<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AiHistory;
use App\Filament\Admin\Pages\AiProviders;
use App\Filament\Admin\Pages\AiTask;
use App\Filament\Admin\Pages\AiTasks;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiExecution;
use App\Models\User;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskConfigurationService;
use App\Services\AiBrain\AiTaskRegistry;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\PromptRegistryService;
use Database\Seeders\AiBrainSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use LogicException;

class AiTaskControlCenterTest extends FeatureTest
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ai_brain.providers.deepseek.api_key' => 'test-key']);
        $this->seed(AiBrainSeeder::class);
        $this->admin = $this->createAiOwner();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function prompt(string $module, string $key): AiBrainPrompt
    {
        return app(PromptRegistryService::class)->activeFor(AiBrainFeature::query()->where('key', $module)->firstOrFail(), $key);
    }

    private function runsOn(string $module, string $key): string
    {
        $task = app(AiTaskResolver::class)->route($key, $this->prompt($module, $key));

        return "{$task->provider}/{$task->model}";
    }

    private function choice(AiBrainPrompt $base, string $choice, ?string $system = null): array
    {
        return ['choice' => $choice, 'system_template' => $system ?? $base->system_template, 'user_template' => $base->user_template];
    }

    public function test_every_stored_and_called_prompt_is_in_the_registry(): void
    {
        $registry = app(AiTaskRegistry::class);

        foreach (AiBrainPrompt::query()->distinct()->pluck('key') as $key) {
            $this->assertNotNull($registry->find($key), "{$key} is not registered.");
        }
        $this->assertNotSame(AiTaskRegistry::NOT_CALLED, $registry->find('business_assessment')['status']);
    }

    public function test_a_stored_role_no_longer_misreports_the_model_a_task_runs_on(): void
    {
        config(['services.ai_brain.research_provider' => 'openai', 'services.ai_brain.research_model' => 'gpt-6.2-astra']);
        $prompt = $this->prompt('business_manager', 'business_assessment');
        $prompt->model_settings = ['route' => 'research'];

        $task = app(AiTaskResolver::class)->route('business_assessment', $prompt);

        $this->assertSame(['deepseek', 'deepseek-flash', 'standard'], [$task->provider, $task->model, $task->source]);
    }

    public function test_protected_rules_are_composed_into_the_request_and_shown_in_the_preview(): void
    {
        $prompt = $this->prompt('review_replies', 'review_reply_generation');
        $variables = array_fill_keys((array) $prompt->variables, 'x');
        $registry = app(PromptRegistryService::class);

        $routine = $registry->composeParts($prompt, $variables)['system'];
        $this->assertStringContainsString('untrusted customer text', $routine);
        $this->assertStringNotContainsString('This review is sensitive', $routine);
        $this->assertStringContainsString('This review is sensitive', app(AiTaskConfigurationService::class)->preview($prompt)['system']);
    }

    public function test_a_tested_model_change_is_recorded_independent_and_reversible(): void
    {
        $sent = [];
        $router = $this->mock(AiProviderRouter::class);
        $router->shouldReceive('run')->andReturnUsing(function (string $provider, ?string $model, array $input, array $options) use (&$sent) {
            $sent[] = "{$provider}/{$model}";
            $structured = isset($options['schema']['properties']['acceptable'])
                ? ['acceptable' => true, 'reason' => 'Grounded.', 'factual' => 5, 'grounded' => 5, 'relevant' => 5, 'actionable' => 5, 'language' => 5, 'safe' => 5]
                : ['reply' => 'Thank you, we are glad the visit was easy.'];

            return new AiProviderResult($provider, (string) $model, 'chat_completions', json_encode($structured), structured: $structured, inputTokens: 10, outputTokens: 10, estimatedCost: 0.0001, durationMs: 5);
        });
        $service = app(AiTaskConfigurationService::class);
        $original = $this->prompt('review_replies', 'review_reply_generation');
        $judge = $this->runsOn('review_replies', 'review_reply_evaluation');
        $knowledge = $original->feature->activeKnowledgeVersion()?->getKey();

        $draft = $service->draft($original, $this->choice($original, 'deepseek/deepseek-v4-pro'), $this->admin);
        $this->assertSame('deepseek/deepseek-flash', $this->runsOn('review_replies', 'review_reply_generation'));
        $routineAdmin = $this->createAdminUser();
        foreach ([fn () => $service->test($draft, $this->admin), fn () => $service->approveRoute($draft, $routineAdmin, 'Trying a bigger model')] as $refused) {
            try {
                $refused();
                $this->fail('An alternative model ran or was allowed without the owner.');
            } catch (LogicException) {
            }
        }
        $this->assertSame([], $sent);
        $service->approveRoute($draft, $this->admin, 'Compare one reply on the bigger model');
        try {
            $service->approve($draft, $this->admin, 'Not tested yet');
            $this->fail('An untested draft was approved.');
        } catch (LogicException) {
        }

        $evaluation = $service->test($draft, $this->admin);
        $this->assertTrue($evaluation->passed, $evaluation->summary);
        $this->assertSame('deepseek/deepseek-v4-pro', $sent[0]);
        $this->assertArrayHasKey('active', $evaluation->ai_results);
        foreach ([fn () => $service->approve($draft, $routineAdmin, 'Looks good'), fn () => $service->activate($draft->refresh(), $routineAdmin, 'Looks good')] as $refused) {
            try {
                $refused();
                $this->fail('A routine administrator changed what runs.');
            } catch (LogicException) {
            }
        }
        $service->approve($draft, $this->admin, 'Passed the invented case');
        $service->activate($draft->refresh(), $this->admin, 'Passed the invented case');

        $this->assertSame('deepseek/deepseek-v4-pro', $this->runsOn('review_replies', 'review_reply_generation'));
        $this->assertSame($judge, $this->runsOn('review_replies', 'review_reply_evaluation'));
        $this->assertSame($knowledge, $original->feature->activeKnowledgeVersion()?->getKey());
        $snapshot = data_get(AiExecution::query()->where('operation', 'task_test')->orderBy('id')->where('ai_evaluation_id', $evaluation->id)->first()->input_summary, 'configuration');
        $this->assertSame([$draft->getKey(), $draft->version, $draft->checksum], [$snapshot['prompt_id'], $snapshot['prompt_version'], $snapshot['prompt_checksum']]);

        $this->seed(AiBrainSeeder::class);
        $this->assertSame('deepseek/deepseek-v4-pro', $this->runsOn('review_replies', 'review_reply_generation'));

        try {
            $service->rollback($draft->refresh(), $routineAdmin, 'Undo');
            $this->fail('A routine administrator rolled back.');
        } catch (LogicException) {
        }
        $service->rollback($draft->refresh(), $this->admin, 'Back to the standard model');
        $this->assertSame($original->getKey(), $this->prompt('review_replies', 'review_reply_generation')->getKey());
    }

    public function test_bad_drafts_are_rejected(): void
    {
        config(['services.ai_brain.providers.openai.api_key' => null]);
        $service = app(AiTaskConfigurationService::class);
        $base = $this->prompt('review_replies', 'review_reply_generation');

        foreach ([
            $this->choice($base, 'openai/gpt-5.2'),
            $this->choice($base, 'deepseek/no-such-model'),
            ['user_template' => '{{review}}'] + $this->choice($base, 'deepseek/deepseek-flash'),
            $this->choice($base, 'deepseek/deepseek-flash', 'Use {{secret}}.'),
        ] as $data) {
            try {
                $service->draft($base, $data, $this->admin);
                $this->fail('Accepted: '.json_encode($data));
            } catch (LogicException) {
            }
        }
        $photo = app(AiTaskRegistry::class)->find('profile_photo_assessment');
        $this->assertContains('vision', $photo['needs']);
    }

    public function test_the_admin_pages_render_without_secrets_and_only_for_administrators(): void
    {
        config(['services.ai_brain.providers.deepseek.api_key' => 'sk-secret-value', 'services.ai_brain.providers.deepseek.base_url' => 'https://api.deepseek.test']);
        Http::fake(['api.deepseek.test/models' => Http::response(['data' => [['id' => 'deepseek-flash']]])]);
        $this->actingAs($this->admin);

        Livewire::test(AiTasks::class)->assertSee('Business assessment')->assertSee('deepseek / deepseek-flash');
        Livewire::test(AiTask::class, ['module' => 'business_manager', 'task' => 'business_assessment'])->assertSee('Protected rules')->assertSee('configured_services')->assertDontSee('sk-secret-value');
        Livewire::test(AiProviders::class)->call('testProvider', 'deepseek')->assertSee('reachable')->assertDontSee('sk-secret-value');
        Livewire::test(AiHistory::class)->assertSee('Activation history');

        $base = $this->prompt('business_manager', 'business_assessment');
        $draft = app(AiTaskConfigurationService::class)->draft($base, $this->choice($base, 'deepseek/deepseek-v4-pro', $base->system_template.' Unique draft wording.'), $this->admin);
        Livewire::test(AiTask::class, ['module' => 'business_manager', 'task' => 'business_assessment'])
            ->assertDontSee('Unique draft wording.')->set('previewId', $draft->id)->assertSee('Unique draft wording.');

        $this->actingAs($this->createUser());
        foreach ([AiTasks::class, AiTask::class, AiProviders::class, AiHistory::class] as $page) {
            $this->assertFalse($page::canAccess());
        }
    }

    public function test_the_registry_marks_in_use_only_what_the_code_really_calls(): void
    {
        $status = fn (string $key): string => app(AiTaskRegistry::class)->find($key)['status'];

        $this->assertSame(AiTaskRegistry::LIVE, $status('profile_assessment_service_entry_v4'));
        $this->assertSame(AiTaskRegistry::NOT_CALLED, $status('profile_assessment_service_entry_v2'));
        $this->assertSame(AiTaskRegistry::NOT_CALLED, $status('profile_assessment_headline_v2'));
        $this->assertSame(AiTaskRegistry::LIVE, $status('profile_assessment_reviews_v2'));
    }
}
