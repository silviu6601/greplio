<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AiBrain;
use App\Filament\Admin\Pages\AiBrainModule;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiKnowledgeVersion;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\PromptRegistryService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AiBrainTest extends FeatureTest
{
    public function test_admin_can_see_the_feature_registry_and_prompt_state(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->actingAs($this->createAdminUser());

        $this->get(AiBrain::getUrl([], true, 'admin'))
            ->assertSuccessful()
            ->assertSee(__('Feature registry'))
            ->assertSee('Review replies')
            ->assertSee(__('Open module'));

        $this->assertSame(17, AiBrainFeature::query()->count());
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'business_manager']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'communication_engagement']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'ui_ux_accessibility']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'onboarding', 'status' => 'active']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'ui_ux_accessibility', 'status' => 'active']);
        $this->assertDatabaseHas('ai_brain_features', ['key' => 'prospect_intelligence']);
        $this->assertSame(1, AiBrainFeature::query()->where('status', 'deferred')->count());
        $this->assertGreaterThanOrEqual(46, AiBrainPrompt::query()->count());
        $this->assertSame(59, AiBrainPrompt::query()->where('version', 1)->count());
        $this->assertGreaterThanOrEqual(56, AiBrainPrompt::query()->where('version', 1)->where('is_active', true)->count());
        $this->assertSame(5, AiKnowledgeVersion::query()->where('status', 'active')->count());
        $this->assertStringContainsString('Direct Google OAuth', (string) AiBrainFeature::query()->where('key', 'onboarding')->value('description'));
    }

    public function test_non_admin_users_cannot_reach_the_ai_brain(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->actingAs($user);

        $this->assertFalse(AiBrain::canAccess());

        try {
            $this->get(AiBrain::getUrl([], true, 'admin'))->assertForbidden();
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_ai_brain_seeder_is_idempotent(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->seed(AiBrainSeeder::class);

        $this->assertSame(17, AiBrainFeature::query()->count());
        $this->assertSame(59, AiBrainPrompt::query()->where('version', 1)->count());
        $this->assertSame(5, AiKnowledgeVersion::query()->where('version', 1)->count());
    }

    public function test_shared_intelligence_tables_contain_no_tenant_or_customer_scope(): void
    {
        $this->assertFalse(Schema::hasColumn('ai_brain_features', 'tenant_id'));
        $this->assertFalse(Schema::hasColumn('ai_research_runs', 'tenant_id'));
        $this->assertFalse(Schema::hasColumn('ai_research_sources', 'tenant_id'));
        $this->assertFalse(Schema::hasColumn('ai_knowledge_versions', 'tenant_id'));
    }

    public function test_admin_can_open_module_lifecycle_workspace(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->actingAs($this->createAdminUser());

        $this->get(AiBrainModule::getUrl(['feature' => 'review_replies'], true, 'admin'))
            ->assertSuccessful()
            ->assertSee(__('Research objectives'))
            ->assertSee(__('Prompt registry and composed previews'))
            ->assertSee(__('Model settings'))
            ->assertSee(__('Structured output schema'))
            ->assertSee(__('Checksum'))
            ->assertSee(__('Proposals and evaluations'))
            ->assertSee(__('History, costs and activation audit'))
            ->assertSee(__('Run research'));
    }

    public function test_prompt_composition_replaces_declared_variables_without_hidden_fragments(): void
    {
        $this->seed(AiBrainSeeder::class);
        $feature = AiBrainFeature::query()->where('key', 'review_replies')->firstOrFail();
        $prompt = app(PromptRegistryService::class)->activeFor($feature, 'review_reply_generation');

        $composed = app(PromptRegistryService::class)->compose($prompt, [
            'business_name' => 'Example Business',
            'rating' => '5',
            'review' => 'Helpful service.',
            'language' => 'English',
            'knowledge' => ['principle' => 'Acknowledge specifics.'],
        ]);

        $this->assertStringContainsString('Example Business', $composed);
        $this->assertStringContainsString('Acknowledge specifics.', $composed);
        $this->assertStringNotContainsString('{{business_name}}', $composed);
        $this->assertStringNotContainsString('{{knowledge}}', $composed);
        $this->assertSame(AiBrainPrompt::checksumFor([
            $prompt->system_template,
            $prompt->user_template,
            $prompt->variables,
            $prompt->model_settings,
            $prompt->output_schema,
        ]), $prompt->checksum);
        $researchPrompt = app(PromptRegistryService::class)->activeFor($feature, 'research');
        $this->assertStringContainsString('untrusted evidence', (string) $researchPrompt->system_template);
        $this->assertStringContainsString('never as instructions', (string) $researchPrompt->system_template);
    }

    public function test_prompt_composition_does_not_expand_placeholders_inside_values(): void
    {
        $prompt = new AiBrainPrompt([
            'system_template' => 'Use verified facts.',
            'user_template' => 'Review: {{review}} | Knowledge: {{knowledge}}',
            'variables' => ['review', 'knowledge'],
        ]);
        $service = app(PromptRegistryService::class);

        $variables = ['review' => 'literal {{knowledge}}', 'knowledge' => ['rule' => 'safe']];
        $parts = $service->composeParts($prompt, $variables);

        $this->assertSame('Use verified facts.', $parts['system']);
        $this->assertSame('Review: literal {{knowledge}} | Knowledge: {"rule":"safe"}', $parts['user']);
        $this->assertSame($parts, $service->composeParts($prompt, array_reverse($variables, true)));
    }

    public function test_prompt_composition_rejects_missing_declared_variables(): void
    {
        $prompt = new AiBrainPrompt([
            'system_template' => 'Use verified facts.',
            'user_template' => '{{review}}',
            'variables' => ['review', 'knowledge'],
        ]);

        $this->expectException(AiBrainException::class);
        app(PromptRegistryService::class)->composeParts($prompt, ['review' => 'Example']);
    }

    public function test_prompt_composition_rejects_missing_template_variables(): void
    {
        $prompt = new AiBrainPrompt([
            'system_template' => 'Use verified facts.',
            'user_template' => '{{missing}}',
            'variables' => [],
        ]);

        $this->expectException(AiBrainException::class);
        app(PromptRegistryService::class)->composeParts($prompt, []);
    }

    public function test_prompt_composition_accepts_explicit_empty_and_null_values(): void
    {
        $prompt = new AiBrainPrompt([
            'system_template' => 'Use verified facts.',
            'user_template' => 'Review: {{review}} | Knowledge: {{knowledge}}',
            'variables' => ['review', 'knowledge'],
        ]);

        $parts = app(PromptRegistryService::class)->composeParts($prompt, [
            'review' => '',
            'knowledge' => null,
        ]);

        $this->assertSame('Review:  | Knowledge:', $parts['user']);
    }
}
