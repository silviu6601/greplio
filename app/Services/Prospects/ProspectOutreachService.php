<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\ProspectOutreachDraft;
use App\Models\ProspectReport;
use App\Models\User;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Support\Str;
use Throwable;

class ProspectOutreachService
{
    public function __construct(
        private readonly PromptRegistryService $prompts,
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
        private readonly ProspectBudgetService $prospectBudgets,
        private readonly ProspectSettingsService $settings,
    ) {}

    public function draft(ProspectReport $report, User $actor): ProspectOutreachDraft
    {
        if ($report->status !== 'completed') {
            throw new ProspectIntelligenceException('report_incomplete', 'A completed report is required.');
        }

        $evidenceKeys = collect((array) $report->opportunities)
            ->flatMap(fn (array $opportunity): array => (array) ($opportunity['evidence_keys'] ?? []))
            ->unique()
            ->values()
            ->all();
        $body = $this->deterministicBody($report);
        $promptId = null;
        $promptVersion = null;
        $knowledgeId = null;
        $knowledgeVersion = null;

        if ($this->settings->aiEnabled()) {
            $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->first();
            $prompt = $feature ? $this->prompts->activeFor($feature, 'outreach_draft') : null;

            if ($feature instanceof AiBrainFeature && $prompt !== null) {
                $composed = $this->prompts->composeParts($prompt, [
                    'business_name' => $report->business_name,
                    'report_summary' => $report->summary,
                    'strengths' => $report->strengths,
                    'opportunities' => $report->opportunities,
                    'approved_knowledge' => $feature->activeKnowledgeVersion()?->content ?? [],
                ]);
                $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
                $provider = $task->provider;
                $model = $task->model;
                $prospectReference = 'outreach-ai:'.$report->uuid.':'.Str::uuid();

                try {
                    $this->prospectBudgets->reserve(
                        (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02),
                        $prospectReference,
                        'ai',
                    );
                } catch (Throwable) {
                    return $this->storeDraft($report, $actor, $body, $evidenceKeys);
                }

                try {
                    $reservation = $this->budgets->reserve(
                        $feature,
                        'prospect_outreach_draft',
                        $provider,
                        is_string($model) ? $model : null,
                        500,
                        projectedInputTokens: 3000,
                        operationCap: (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02),
                    );
                } catch (Throwable) {
                    $this->prospectBudgets->settle($prospectReference, 0);

                    return $this->storeDraft($report, $actor, $body, $evidenceKeys);
                }

                try {
                    $result = $this->router->run(
                        $provider,
                        is_string($model) ? $model : null,
                        ['instructions' => $composed['system'], 'prompt' => $composed['user']],
                        [
                            'schema' => ProspectIntelligenceSchemas::outreach(),
                            'schema_name' => 'prospect_outreach_draft',
                            'max_output_tokens' => $task->tokens(500),
                            'reasoning_effort' => $task->effort('low'),
                            'timeout' => 60,
                        ],
                    );
                    $this->budgets->settleSuccess($reservation, $result);
                    $this->prospectBudgets->settle($prospectReference, $result->estimatedCost);
                    $candidate = trim((string) data_get($result->structured, 'body'));
                    $candidateEvidence = array_values((array) data_get($result->structured, 'evidence_keys', []));
                    $text = mb_strtolower($candidate);

                    if ($candidate !== ''
                        && preg_match('/\b(guaranteed?|lost revenue|number one ranking|fabricated)\b/u', $text) !== 1
                        && array_diff($candidateEvidence, $evidenceKeys) === []) {
                        $body = $candidate;
                        $promptId = $prompt->getKey();
                        $promptVersion = $prompt->version;
                        $knowledgeId = $feature->activeKnowledgeVersion()?->getKey();
                        $knowledgeVersion = $feature->activeKnowledgeVersion()?->version;
                    }

                    AiExecution::query()->create([
                        'ai_brain_feature_id' => $feature->getKey(),
                        'ai_brain_prompt_id' => $prompt->getKey(),
                        'ai_knowledge_version_id' => $knowledgeId,
                        'ai_cost_reservation_id' => $reservation->getKey(),
                        'operation' => 'prospect_outreach_draft',
                        'provider' => $result->provider,
                        'model' => $result->model,
                        'status' => $body === $candidate ? 'success' : 'invalid',
                        'input_summary' => ['report_uuid' => $report->uuid],
                        'output_summary' => ['draft' => $body === $candidate],
                        'input_tokens' => $result->inputTokens,
                        'output_tokens' => $result->outputTokens,
                        'estimated_cost' => $result->estimatedCost,
                        'cost_basis' => $reservation->cost_basis,
                        'retention_expires_at' => now()->addDay(),
                    ]);
                } catch (Throwable $exception) {
                    $this->budgets->settleFailure($reservation, $exception);
                    $this->prospectBudgets->settle($prospectReference, null);
                }
            }
        }

        return $this->storeDraft($report, $actor, $body, $evidenceKeys);
    }

    /**
     * @param  array<int, string>  $evidenceKeys
     */
    private function storeDraft(ProspectReport $report, User $actor, string $body, array $evidenceKeys): ProspectOutreachDraft
    {
        return ProspectOutreachDraft::query()->create([
            'prospect_report_id' => $report->getKey(),
            'created_by' => $actor->getKey(),
            'body' => $body,
            'evidence_keys' => $evidenceKeys,
            'status' => 'draft',
        ]);
    }

    private function deterministicBody(ProspectReport $report): string
    {
        $opportunity = (string) data_get($report->opportunities, '0.title');
        $line = $opportunity !== ''
            ? 'I found one concrete opportunity: '.mb_strtolower($opportunity).'.'
            : 'I did not find a substantial immediate public-profile weakness to invent a sales angle around.';

        return "Hi,\n\nI reviewed {$report->business_name}'s publicly visible Google Business Profile. "
            .$report->summary."\n\n".$line
            ."\n\nI prepared a free public report with the exact observations and limitations. If useful, I can explain what Greplio could manage after Google access is authorized and the business is verified."
            ."\n\nYou can read the report without an account. I will not claim ownership or change anything publicly without explicit approval.";
    }
}
