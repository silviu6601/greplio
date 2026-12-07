<?php

namespace Tests\Feature;

use App\Models\AiBrainFeature;
use App\Models\AiResearchRun;
use App\Models\User;
use App\Services\AiBrain\EvaluationService;
use App\Services\AiBrain\IntelligenceLifecycleService;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\AiBrain\ResearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScoringIntelligenceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function feature(): AiBrainFeature
    {
        return AiBrainFeature::query()->where('key', 'scoring_intelligence')->firstOrFail();
    }

    public function test_scoring_feature_is_registered_with_a_research_prompt(): void
    {
        $feature = $this->feature();

        $this->assertTrue($feature->research_enabled);
        $this->assertNotNull(app(PromptRegistryService::class)->activeFor($feature, 'research'));
    }

    public function test_scoring_research_can_be_requested_and_queued(): void
    {
        Queue::fake();
        $feature = $this->feature();
        $run = app(ResearchService::class)->request($feature, 'manual', $this->admin());

        $this->assertSame('queued', $run->status);
        $this->assertNotNull($run->prompt);
    }

    public function test_scoring_evaluation_passes_and_can_be_approved_activated_and_rolled_back(): void
    {
        Queue::fake();
        $feature = $this->feature();
        $admin = $this->admin();
        $prompts = app(PromptRegistryService::class);

        $baseline = $feature->knowledgeVersions()->create([
            'version' => 1,
            'status' => 'active',
            'title' => 'Scoring baseline v2',
            'summary' => 'Deterministic v2 methodology.',
            'content' => ['methodology_version' => 2],
            'source_references' => [],
            'checksum' => hash('sha256', 'baseline'),
        ]);
        $candidate = $feature->knowledgeVersions()->create([
            'version' => 2,
            'status' => 'draft',
            'title' => 'Scoring methodology v3',
            'summary' => 'Quality-based description, neutral unknowns, no arbitrary photo tiers.',
            'content' => ['methodology_version' => 3],
            'source_references' => [],
            'checksum' => hash('sha256', 'candidate'),
        ]);
        $baselinePrompt = $prompts->activeFor($feature, 'research');
        $candidatePrompt = $prompts->createDraft($feature, 'research', [
            'title' => $baselinePrompt->title,
            'purpose' => $baselinePrompt->purpose,
            'system_template' => $baselinePrompt->system_template,
            'user_template' => $baselinePrompt->user_template,
            'variables' => $baselinePrompt->variables,
            'model_settings' => $baselinePrompt->model_settings,
            'output_schema' => $baselinePrompt->output_schema,
        ]);
        $run = AiResearchRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'ai_brain_feature_id' => $feature->id,
            'ai_brain_prompt_id' => $baselinePrompt->id,
            'requested_by' => $admin->id,
            'trigger' => 'manual',
            'status' => 'completed',
            'grounded' => true,
            'finished_at' => now(),
        ]);
        $proposal = $feature->proposals()->create([
            'ai_research_run_id' => $run->id,
            'ai_knowledge_version_id' => $candidate->id,
            'ai_brain_prompt_id' => $candidatePrompt->id,
            'status' => 'proposed',
            'rationale' => 'Corrected methodology v3.',
            'proposed_changes' => ['methodology_version' => 3],
        ]);

        $evaluation = app(EvaluationService::class)->request($proposal, $admin);
        $evaluation = app(EvaluationService::class)->execute($evaluation);

        $this->assertSame('completed', $evaluation->refresh()->status);
        $this->assertTrue($evaluation->passed);
        $this->assertSame('evaluated', $proposal->refresh()->status);

        $lifecycle = app(IntelligenceLifecycleService::class);
        $lifecycle->approve($proposal, $admin);
        $lifecycle->activate($proposal, $admin);

        $this->assertSame('superseded', $baseline->refresh()->status);
        $this->assertSame('active', $candidate->refresh()->status);

        $lifecycle->rollback($proposal, $admin);

        $this->assertSame('active', $baseline->refresh()->status);
        $this->assertSame('rolled_back', $candidate->refresh()->status);
        $this->assertDatabaseHas('ai_activation_events', [
            'ai_brain_feature_id' => $feature->id,
            'action' => 'rollback',
        ]);
    }
}
