<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AiTasks;
use App\Models\AiActivationEvent;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiExecution;
use App\Models\User;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderPolicy;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskCatalogue;
use App\Services\AiBrain\AiTaskConfigurationService;
use App\Services\AiBrain\AiTaskRegistry;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\PromptRegistryService;
use Database\Seeders\AiBrainSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use LogicException;

class AiRoutingPolicyTest extends FeatureTest
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ai_brain.providers.deepseek.api_key' => 'test-key', 'services.ai_brain.providers.openai.api_key' => 'test-key']);
        AiActivationEvent::query()->delete();
        AiExecution::query()->delete();
        AiBrainPrompt::query()->where('key', 'review_reply_generation')->delete();
        $this->seed(AiBrainSeeder::class);
        $this->owner = $this->createAiOwner();
    }

    private function prompt(): AiBrainPrompt
    {
        return app(PromptRegistryService::class)->activeFor(AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail(), 'review_reply_generation');
    }

    /** A version in use that names OpenAI, as the earlier configuration did. */
    private function legacyOpenAiVersion(): AiBrainPrompt
    {
        $base = $this->prompt();
        $legacy = app(PromptRegistryService::class)->createDraft($base->feature, $base->key, [
            ...$base->only(['title', 'system_template', 'user_template', 'variables', 'output_schema']),
            'model_settings' => ['provider' => 'openai', 'model' => 'gpt-6-luna'],
        ]);
        $base->forceFill(['status' => 'superseded', 'is_active' => false])->save();
        $legacy->forceFill(['status' => 'active', 'is_active' => true])->save();

        return $legacy;
    }

    public function test_a_stored_openai_setting_and_environment_values_cannot_override_the_standard(): void
    {
        $legacy = $this->legacyOpenAiVersion();
        putenv('AI_BRAIN_GENERATION_PROVIDER=openai');
        config(['services.ai_brain.generation_provider' => 'openai', 'services.ai_brain.private_provider' => 'openai']);

        $task = app(AiTaskResolver::class)->resolve('review_reply_generation', $legacy, invented: true);

        $this->assertSame(['deepseek', 'deepseek-flash', 'standard'], [$task->provider, $task->model, $task->source]);
        putenv('AI_BRAIN_GENERATION_PROVIDER');
    }

    public function test_every_listed_operation_runs_on_the_standard_and_image_generation_stays_planned(): void
    {
        $this->legacyOpenAiVersion();
        $rows = app(AiTaskCatalogue::class)->rows();

        foreach ($rows as $id => $row) {
            if ($row['status'] !== 'planned') {
                $this->assertStringStartsWith('deepseek / deepseek-flash', $row['effective'], $id);
            }
        }
        $this->assertSame('planned', $rows['planned.gbp_post_image']['status']);
        $this->actingAs($this->owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(AiTasks::class)->assertOk();
    }

    public function test_the_committed_configuration_runs_private_tasks_on_deepseek_only(): void
    {
        $providers = (require base_path('config/services.php'))['ai_brain']['providers'];

        $this->assertTrue($providers['deepseek']['private_data']);
        config(['services.ai_brain.providers' => $providers]);
        foreach (AiTaskRegistry::PRIVATE_DATA as $key) {
            $this->assertSame('deepseek', app(AiTaskResolver::class)->resolve($key)->provider, $key);
        }
    }

    public function test_private_data_is_blocked_recorded_and_never_sent_elsewhere(): void
    {
        config(['services.ai_brain.providers.deepseek.private_data' => false]);
        Http::fake();

        try {
            app(AiTaskResolver::class)->resolve('review_reply_generation', $this->prompt());
            $this->fail('Private data was routed.');
        } catch (AiBrainException $exception) {
            $this->assertSame('processor_not_eligible', $exception->category);
        }

        $this->assertDatabaseHas('ai_executions', ['operation' => 'review_reply_generation', 'status' => 'blocked', 'provider' => 'deepseek']);
        Http::assertNothingSent();
    }

    public function test_the_request_sent_matches_what_admin_shows_and_a_failure_switches_nothing(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.deepseek.com/*' => Http::response(['error' => ['message' => 'down']], 500)]);
        $prompt = $this->prompt();
        $shown = app(AiTaskConfigurationService::class)->preview($prompt);
        app(PromptRegistryService::class)->composeParts($prompt, array_fill_keys((array) $prompt->variables, 'x'));

        try {
            app(AiProviderRouter::class)->run($shown['provider'], $shown['model'], ['instructions' => 'x', 'prompt' => 'x'],
                ['schema' => ['type' => 'object', 'properties' => []], 'reasoning_effort' => 'low']);
            $this->fail('The provider failure was hidden.');
        } catch (AiBrainException $exception) {
            $this->assertSame('provider_error', $exception->category);
        }

        $this->assertSame('disabled', $shown['thinking']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['model'] === 'deepseek-flash'
            && $request['thinking'] === ['type' => 'disabled'] && ! isset($request['reasoning_effort']));
    }

    public function test_rollback_to_an_unapproved_route_is_refused(): void
    {
        $legacy = $this->legacyOpenAiVersion();
        $next = app(PromptRegistryService::class)->createDraft($legacy->feature, $legacy->key, [
            ...$legacy->only(['title', 'system_template', 'user_template', 'variables', 'output_schema']), 'model_settings' => [],
        ]);
        $legacy->forceFill(['status' => 'superseded', 'is_active' => false])->save();
        $next->forceFill(['status' => 'active', 'is_active' => true])->save();
        AiActivationEvent::query()->create(['ai_brain_feature_id' => $next->ai_brain_feature_id, 'ai_brain_prompt_id' => $next->getKey(),
            'actor_id' => $this->owner->getKey(), 'action' => 'task_activate', 'previous_prompt_version_id' => $legacy->getKey()]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('owner');
        app(AiTaskConfigurationService::class)->rollback($next, $this->owner, 'Back to the old model');
    }

    public function test_an_approval_only_counts_from_the_owner_and_for_that_exact_content(): void
    {
        $base = $this->prompt();
        $service = app(AiTaskConfigurationService::class);
        $draft = $service->draft($base, ['choice' => 'openai/gpt-6-luna', 'system_template' => $base->system_template, 'user_template' => $base->user_template], $this->owner);
        $policy = app(AiProviderPolicy::class);
        $service->approveRoute($draft, $this->owner, 'Owner allows one comparison');

        $this->assertTrue($policy->allows('openai', 'gpt-6-luna', $draft));
        $this->assertFalse($policy->allows('openai', 'gpt-6.1-terra', $draft));
        $draft->forceFill(['system_template' => $draft->system_template.' Changed.'])->save();
        $this->assertFalse($policy->allows('openai', 'gpt-6-luna', $draft));
        $record = json_decode((string) AiActivationEvent::query()->where('action', AiProviderPolicy::ROUTE_APPROVAL)->firstOrFail()->notes, true);
        $this->assertSame(['Owner allows one comparison', 'deepseek', 'openai'], [$record['reason'], $record['previous']['provider'] ?? 'deepseek', $record['proposed']['provider']]);
    }

    public function test_the_routing_migration_keeps_wording_and_history_and_can_be_repeated(): void
    {
        $legacy = $this->legacyOpenAiVersion();

        $this->artisan('ai:apply-routing-policy', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($legacy->getKey(), $this->prompt()->getKey());
        $this->artisan('ai:apply-routing-policy')->assertSuccessful();

        $current = $this->prompt();
        $this->assertSame([$legacy->system_template, $legacy->user_template, $legacy->version + 1], [$current->system_template, $current->user_template, $current->version]);
        $this->assertSame(['deepseek', 'deepseek-flash'], [$current->model_settings['provider'], $current->model_settings['model']]);
        $this->assertSame(['superseded', 'openai'], [$legacy->refresh()->status, $legacy->model_settings['provider']]);
        $this->assertDatabaseHas('ai_activation_events', ['action' => 'routing_migration', 'previous_prompt_version_id' => $legacy->getKey()]);
        $this->artisan('ai:apply-routing-policy')->expectsOutputToContain('0 version(s) changed.')->assertSuccessful();
    }
}
