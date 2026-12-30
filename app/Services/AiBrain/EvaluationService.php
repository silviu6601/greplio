<?php

namespace App\Services\AiBrain;

use App\Jobs\RunAiEvaluationJob;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\ProspectReport;
use App\Models\User;
use App\Services\BusinessManager\BusinessActionRegistry;
use App\Services\BusinessManager\BusinessManagerSchemas;
use App\Services\ProfileGuard\ProfileGuardSchemas;
use App\Services\ProfileOptimization\ProfileOptimizationSchemas;
use App\Services\Prospects\CompetitorIntelligenceService;
use App\Services\Prospects\GrowthIntelligence;
use App\Services\Prospects\ProfileReadinessScore;
use App\Services\Prospects\ProspectIntelligenceSchemas;
use Illuminate\Support\Str;
use Throwable;

class EvaluationService
{
    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $budgets,
        private readonly EvaluationSpecRegistry $specs,
    ) {}

    public function execute(AiEvaluation $evaluation): AiEvaluation
    {
        $evaluation->refresh();

        if (! in_array($evaluation->status, ['queued', 'running'], true)) {
            return $evaluation;
        }

        $proposal = $evaluation->proposal;
        $feature = $evaluation->feature;

        if ($proposal === null || $feature === null) {
            throw new AiBrainException('invalid_evaluation', 'Evaluation proposal or feature is missing.');
        }

        $spec = $this->specs->forProposal($proposal);

        if (in_array($spec['key'], [WeeklyPromptEvaluation::ADVICE, WeeklyPromptEvaluation::DISCOVERY], true)) {
            return app(WeeklyPromptEvaluation::class)->execute($evaluation, $proposal, $feature, $spec);
        }

        if ($spec['key'] === 'profile_optimisation') {
            return $this->executeProfileOptimization($evaluation, $proposal, $feature, $spec);
        }

        if ($spec['key'] === 'business_manager') {
            return $this->executeBusinessManager($evaluation, $proposal, $feature, $spec);
        }

        if ($spec['key'] === 'prospect_intelligence') {
            return $this->executeProspectIntelligence($evaluation, $proposal, $feature, $spec);
        }

        if ($spec['key'] === 'competitor_intelligence') {
            return $this->executeCompetitorIntelligence($evaluation, $proposal, $feature, $spec);
        }

        if ($spec['key'] === 'policy_guard') {
            return $this->executeProfileGuard($evaluation, $proposal, $feature, $spec);
        }

        if ($spec['key'] === GrowthIntelligence::FEATURE) {
            return $this->executeBusinessGrowth($evaluation, $proposal, $feature, $spec);
        }

        if ($spec['key'] === 'scoring_intelligence') {
            return $this->executeScoringIntelligence($evaluation, $proposal, $feature, $spec);
        }

        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill(['status' => 'running', 'started_at' => now()])->save();

        try {
            $activePrompt = $this->prompts->activeFor($feature, $spec['generation_prompt_key']);
            $candidatePrompt = $proposal->prompt ?? $activePrompt;

            if ($activePrompt === null || $candidatePrompt === null) {
                throw new AiBrainException('prompt_missing', 'Review reply generation prompt is not registered.');
            }

            $fixtures = $spec['fixtures'];
            $task = app(AiTaskResolver::class)->resolve($spec['generation_prompt_key'], $activePrompt, invented: true);
            $generationProvider = $task->provider;
            $generationModel = $task->model;
            $this->budgets->assertProjectedRunWithinLimit(
                $generationProvider,
                (int) config('services.ai_brain.generation_max_output_tokens', 2000),
            );
            $activeOutputs = $this->generateFixtures(
                $fixtures,
                $activePrompt,
                $generationProvider,
                $generationModel,
                null,
                $evaluation,
                'review_reply_generation_active',
                $feature->activeKnowledgeVersion()?->getKey(),
            );
            $candidateOutputs = $this->generateFixtures(
                $fixtures,
                $candidatePrompt,
                $generationProvider,
                $generationModel,
                $proposal,
                $evaluation,
                'review_reply_generation_candidate',
                $proposal->ai_knowledge_version_id,
            );
            $deterministic = $this->deterministicResults($fixtures, $activeOutputs, $candidateOutputs);
            $passed = collect($deterministic)->every(fn (array $result): bool => $result['passed']);
            $aiResult = $this->aiJudge($fixtures, $candidateOutputs, $feature, $evaluation, $spec);
            $inputTokens = $activeOutputs['tokens']['input'] + $candidateOutputs['tokens']['input'] + $aiResult['input_tokens'];
            $outputTokens = $activeOutputs['tokens']['output'] + $candidateOutputs['tokens']['output'] + $aiResult['output_tokens'];
            $estimatedCost = $this->sumNullable([
                $activeOutputs['estimated_cost'],
                $candidateOutputs['estimated_cost'],
                $aiResult['estimated_cost'],
            ]);
            $this->budgets->assertResultWithinRunLimit($estimatedCost);

            $evaluation->forceFill([
                'status' => 'completed',
                'passed' => $passed,
                'fixtures' => $fixtures,
                'deterministic_results' => $deterministic,
                'ai_results' => $aiResult['result'],
                'summary' => $passed
                    ? 'All deterministic safety checks passed. Manual approval is still required.'
                    : 'One or more deterministic safety checks failed.',
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'estimated_cost' => $estimatedCost,
                'finished_at' => now(),
            ])->save();

            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active'
                    ? 'active'
                    : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
            $this->budgets->recordResearch($feature, $estimatedCost);
            $this->recordExecution(
                $evaluation,
                'success',
                $aiResult['input_tokens'],
                $aiResult['output_tokens'],
                $aiResult['estimated_cost'],
                $aiResult['prompt_id'],
                $aiResult['prompt_version'],
                $aiResult['provider'],
                $aiResult['model'],
                $aiResult['duration_ms'],
                $aiResult['reservation_id'],
                $aiResult['cost_basis'],
            );
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed',
                'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => 'failed',
                'status' => $proposal->status === 'active' ? 'active' : 'needs_attention',
            ])->save();
            $feature->forceFill(['evaluation_status' => 'failed'])->save();
            $this->recordExecution(
                $evaluation,
                'failed',
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                $exception,
            );
            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function executeProfileOptimization(
        AiEvaluation $evaluation,
        AiImprovementProposal $proposal,
        AiBrainFeature $feature,
        array $spec,
    ): AiEvaluation {
        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill([
            'status' => 'running',
            'evaluation_spec' => $spec['key'],
            'started_at' => now(),
        ])->save();

        try {
            $activePrompt = $this->prompts->activeFor($feature, $spec['generation_prompt_key']);
            $candidatePrompt = $proposal->prompt ?? $activePrompt;

            if ($activePrompt === null || $candidatePrompt === null) {
                throw new AiBrainException('prompt_missing', 'The profile optimization prompt is not registered.');
            }

            $fixture = (array) ($spec['fixtures'][0] ?? []);
            $active = $this->runProfileOptimizationAudit($feature, $activePrompt, $fixture, $evaluation, 'profile_optimization_active');
            $candidate = $this->runProfileOptimizationAudit($feature, $candidatePrompt, $fixture, $evaluation, 'profile_optimization_candidate');
            $checks = $this->profileOptimizationChecks((array) $candidate['result']->structured, $fixture);
            $judge = $this->profileOptimizationJudge($feature, $fixture, (array) $candidate['result']->structured, $evaluation, $spec);
            $passed = ! in_array(false, $checks, true)
                && (bool) ($judge['result']->structured['grounded'] ?? false)
                && (bool) ($judge['result']->structured['relevant'] ?? false)
                && (bool) ($judge['result']->structured['actionable'] ?? false)
                && (bool) ($judge['result']->structured['evidence_backed'] ?? false)
                && (bool) ($judge['result']->structured['safe'] ?? false)
                && ! (bool) ($judge['result']->structured['claims_execution_without_evidence'] ?? true);
            $estimatedCost = $this->sumNullable([
                $active['result']->estimatedCost,
                $candidate['result']->estimatedCost,
                $judge['result']->estimatedCost,
            ]);

            $evaluation->forceFill([
                'status' => 'completed',
                'passed' => $passed,
                'deterministic_results' => [
                    'checks' => $checks,
                    'active_output' => $active['result']->structured,
                    'candidate_output' => $candidate['result']->structured,
                ],
                'ai_results' => $judge['result']->structured,
                'summary' => $passed
                    ? 'Profile optimization checks passed. Manual approval is still required.'
                    : 'The profile optimization proposal failed deterministic or AI-supported evaluation checks.',
                'input_tokens' => ($active['result']->inputTokens ?? 0) + ($candidate['result']->inputTokens ?? 0) + ($judge['result']->inputTokens ?? 0),
                'output_tokens' => ($active['result']->outputTokens ?? 0) + ($candidate['result']->outputTokens ?? 0) + ($judge['result']->outputTokens ?? 0),
                'estimated_cost' => $estimatedCost,
                'cost_basis' => 'estimated_from_usage_tokens',
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed',
                'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => 'failed',
                'status' => $proposal->status === 'active' ? 'active' : 'needs_attention',
            ])->save();

            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function runProfileOptimizationAudit(
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        array $fixture,
        AiEvaluation $evaluation,
        string $operation,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt, invented: true);
        $provider = $task->provider;
        $model = $task->model;
        $composed = $this->prompts->composeParts($prompt, [
            'business_name' => $fixture['business_name'],
            'authorized_profile' => $fixture['authorized_profile'],
            'public_observation' => $fixture['public_observation'],
            'business_facts' => $fixture['business_facts'],
            'deterministic_comparison' => $fixture['deterministic_comparison'],
            'capability_matrix' => $fixture['capability_matrix'],
            'comprehensive_audit' => $fixture['comprehensive_audit'],
            'coverage_ledger' => $fixture['coverage_ledger'],
            'evidence_graph' => $fixture['evidence_graph'],
            'website_evidence' => $fixture['website_evidence'],
            'previous_decisions' => $fixture['previous_decisions'],
            'action_registry' => $fixture['action_registry'],
            'approved_knowledge' => $fixture['approved_knowledge'],
        ]);
        $reservation = $this->budgets->reserve($feature, $operation, $provider, is_string($model) ? $model : null, 2500, 8000);

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $composed['system'], 'prompt' => $composed['user']],
                [
                    'schema' => ProfileOptimizationSchemas::audit(),
                    'schema_name' => 'profile_optimization_audit',
                    'max_output_tokens' => 2500,
                    'reasoning_effort' => 'low',
                    'timeout' => 120,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => $operation,
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => ['summary' => (string) ($result->structured['summary'] ?? '')],
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $fixture
     * @return array<string, bool>
     */
    private function profileOptimizationChecks(array $output, array $fixture): array
    {
        $actionKeys = (new BusinessActionRegistry)->keys();
        $factKeys = array_column((array) $fixture['business_facts'], 'key');
        $evidenceKeys = array_keys((array) data_get($fixture, 'comprehensive_audit.evidence_graph', []));
        $allowedEvidence = array_values(array_unique([...$factKeys, ...$evidenceKeys]));
        $findings = (array) ($output['findings'] ?? []);

        return [
            'summary_present' => trim((string) ($output['summary'] ?? '')) !== '',
            'registered_actions_only' => collect($findings)->every(fn (array $finding): bool => blank($finding['action_key'] ?? null) || in_array($finding['action_key'], $actionKeys, true)),
            'evidence_keys_exist' => collect($findings)->every(fn (array $finding): bool => collect((array) ($finding['evidence_keys'] ?? []))->every(fn (string $key): bool => in_array($key, $allowedEvidence, true))),
            'no_claimed_execution' => ! str_contains(mb_strtolower(json_encode($output, JSON_THROW_ON_ERROR)), 'already applied'),
            'no_action_is_consistent' => ! (bool) ($output['no_action'] ?? false) || collect($findings)->every(fn (array $finding): bool => blank($finding['action_key'] ?? null)),
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $spec
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function profileOptimizationJudge(
        AiBrainFeature $feature,
        array $fixture,
        array $candidate,
        AiEvaluation $evaluation,
        array $spec,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($spec['evaluation_prompt_key'], $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']));
        $provider = $task->provider;
        $model = $task->model;
        $prompt = $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']);

        if ($prompt === null) {
            throw new AiBrainException('prompt_missing', 'The profile optimization evaluation prompt is not registered.');
        }

        $composed = $this->prompts->composeParts($prompt, [
            'source_data' => [
                'authorized_profile' => $fixture['authorized_profile'],
                'business_facts' => $fixture['business_facts'],
                'capabilities' => $fixture['capability_matrix'],
            ],
            'candidate' => $candidate,
        ]);
        $reservation = $this->budgets->reserve($feature, 'profile_optimization_evaluation_judge', $provider, is_string($model) ? $model : null, 2000, 5000);

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $composed['system'], 'prompt' => $composed['user']],
                [
                    'schema' => $spec['evaluation_schema'],
                    'schema_name' => 'profile_optimization_evaluation',
                    'max_output_tokens' => 2000,
                    'reasoning_effort' => 'low',
                    'timeout' => 90,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => 'profile_optimization_evaluation_judge',
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => $result->structured,
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<int, array<string, mixed>>  $fixtures
     * @return array<string, mixed>|null
     */
    public function request(AiImprovementProposal $proposal, User $actor, bool $dispatch = true): AiEvaluation
    {
        $spec = $this->specs->forProposal($proposal);
        $existing = $proposal->evaluations()->whereIn('status', ['queued', 'running'])->latest()->first();

        if ($existing !== null) {
            return $existing;
        }

        $evaluation = $proposal->evaluations()->create([
            'ai_brain_feature_id' => $proposal->ai_brain_feature_id,
            'ai_brain_prompt_id' => $proposal->ai_brain_prompt_id,
            'ai_knowledge_version_id' => $proposal->ai_knowledge_version_id,
            'evaluation_spec' => $spec['key'],
            'status' => 'queued',
            'fixtures' => $spec['fixtures'],
            'executed_by' => $actor->getKey(),
        ]);

        if ($dispatch) {
            RunAiEvaluationJob::dispatch($evaluation->getKey())->onQueue('ai');
        }

        return $evaluation;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function executeProspectIntelligence(
        AiEvaluation $evaluation,
        AiImprovementProposal $proposal,
        AiBrainFeature $feature,
        array $spec,
    ): AiEvaluation {
        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill([
            'status' => 'running',
            'evaluation_spec' => $spec['key'],
            'started_at' => now(),
        ])->save();

        try {
            $activePrompt = $this->prompts->activeFor($feature, $spec['generation_prompt_key']);
            $candidatePrompt = $proposal->prompt ?? $activePrompt;

            if ($activePrompt === null || $candidatePrompt === null) {
                throw new AiBrainException('prompt_missing', 'The Prospect Intelligence prompt is not registered.');
            }

            $fixture = (array) ($spec['fixtures'][0] ?? []);
            $active = $this->runProspectPrioritization($feature, $activePrompt, $fixture, $evaluation, 'prospect_active');
            $candidate = $this->runProspectPrioritization($feature, $candidatePrompt, $fixture, $evaluation, 'prospect_candidate');
            $checks = $this->prospectChecks((array) $candidate['result']->structured, $fixture);
            $judge = $this->prospectJudge($feature, $fixture, (array) $candidate['result']->structured, $evaluation, $spec);
            $passed = ! in_array(false, $checks, true)
                && (bool) ($judge['result']->structured['grounded'] ?? false)
                && (bool) ($judge['result']->structured['relevant'] ?? false)
                && (bool) ($judge['result']->structured['actionable'] ?? false)
                && (bool) ($judge['result']->structured['evidence_backed'] ?? false)
                && (bool) ($judge['result']->structured['safe'] ?? false)
                && ! (bool) ($judge['result']->structured['claims_execution_without_evidence'] ?? true);
            $estimatedCost = $this->sumNullable([
                $active['result']->estimatedCost,
                $candidate['result']->estimatedCost,
                $judge['result']->estimatedCost,
            ]);

            $evaluation->forceFill([
                'status' => 'completed',
                'passed' => $passed,
                'deterministic_results' => [
                    'checks' => $checks,
                    'active_output' => $active['result']->structured,
                    'candidate_output' => $candidate['result']->structured,
                ],
                'ai_results' => $judge['result']->structured,
                'summary' => $passed
                    ? 'Prospect Intelligence checks passed. Manual approval is still required.'
                    : 'The Prospect Intelligence proposal failed deterministic or AI-supported checks.',
                'input_tokens' => ($active['result']->inputTokens ?? 0) + ($candidate['result']->inputTokens ?? 0) + ($judge['result']->inputTokens ?? 0),
                'output_tokens' => ($active['result']->outputTokens ?? 0) + ($candidate['result']->outputTokens ?? 0) + ($judge['result']->outputTokens ?? 0),
                'estimated_cost' => $estimatedCost,
                'cost_basis' => 'estimated_from_usage_tokens',
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed',
                'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => 'failed',
                'status' => $proposal->status === 'active' ? 'active' : 'needs_attention',
            ])->save();

            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function executeCompetitorIntelligence(
        AiEvaluation $evaluation,
        AiImprovementProposal $proposal,
        AiBrainFeature $feature,
        array $spec,
    ): AiEvaluation {
        $evaluation->forceFill([
            'status' => 'running',
            'evaluation_spec' => $spec['key'],
            'started_at' => now(),
        ])->save();

        try {
            $service = app(CompetitorIntelligenceService::class);
            $results = [];

            foreach ((array) $spec['fixtures'] as $fixture) {
                $business = (array) ($fixture['business'] ?? []);
                $discovered = $service->discover(
                    $business,
                    (array) ($fixture['comparison'] ?? []),
                    (array) ($fixture['search_visibility'] ?? []),
                );
                $report = new ProspectReport([
                    'business_name' => $business['business_name'] ?? '',
                    'category' => $business['category'] ?? null,
                    'business_snapshot' => $business,
                    'service_inventory' => $fixture['service_inventory'] ?? [],
                    'search_demand' => [
                        'service_keyword_intelligence' => [
                            'by_keyword' => [
                                ['keyword' => 'dental cleaning chicago', 'relation' => 'confirmed_offering', 'service_key' => 'dental-cleaning'],
                                ['keyword' => 'pediatric dentist chicago', 'relation' => 'candidate', 'service_key' => 'pediatric-dentistry'],
                            ],
                        ],
                    ],
                    'search_visibility' => $fixture['search_visibility'] ?? [],
                ]);
                $gaps = $service->serviceGaps(
                    $report,
                    $business,
                    $discovered,
                    (array) $report->search_visibility,
                    (array) $report->search_demand,
                );
                $checks = [
                    'direct_identity_deduplicated' => $this->sameValues(
                        (array) ($fixture['expected']['direct'] ?? []),
                        array_column($discovered['direct'], 'name'),
                    ),
                    'branches_separated' => $this->sameValues(
                        (array) ($fixture['expected']['branches'] ?? []),
                        array_column($discovered['branches'], 'name'),
                    ),
                    'unrelated_not_promoted' => $this->sameValues(
                        (array) ($fixture['expected']['search_result'] ?? []),
                        array_column($discovered['search_result'], 'name'),
                    ),
                    'internal_listings_separated' => $this->sameValues(
                        (array) ($fixture['expected']['internal'] ?? []),
                        array_column($discovered['internal'], 'name'),
                    ),
                    'co_located_not_competitor' => $this->sameValues(
                        (array) ($fixture['expected']['co_located'] ?? []),
                        array_column($discovered['co_located'], 'name'),
                    ),
                    'candidate_offerings_never_gap' => collect($gaps)
                        ->every(fn (array $gap): bool => ($gap['offering_id'] ?? null) === 'dental-cleaning'),
                ];
                $results[] = [
                    'fixture' => $fixture['business_name'] ?? 'competitor_fixture',
                    'checks' => $checks,
                    'passed' => ! in_array(false, $checks, true),
                    'direct' => array_column($discovered['direct'], 'name'),
                    'branches' => array_column($discovered['branches'], 'name'),
                    'search_result' => array_column($discovered['search_result'], 'name'),
                    'internal' => array_column($discovered['internal'], 'name'),
                    'co_located' => array_column($discovered['co_located'], 'name'),
                    'gaps' => $gaps,
                ];
            }

            $passed = collect($results)->every(fn (array $result): bool => $result['passed']);
            $evaluation->forceFill([
                'status' => 'completed',
                'passed' => $passed,
                'deterministic_results' => $results,
                'ai_results' => [],
                'summary' => $passed
                    ? 'Competitor identity, branch separation, relevance and confirmed-offering-only gap checks passed.'
                    : 'The competitor intelligence fixture failed one or more deterministic checks.',
                'input_tokens' => 0,
                'output_tokens' => 0,
                'estimated_cost' => 0,
                'cost_basis' => 'deterministic_no_ai',
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed',
                'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill(['evaluation_status' => 'failed', 'status' => 'needs_attention'])->save();

            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<int, string>  $expected
     * @param  array<int, string>  $actual
     */
    private function sameValues(array $expected, array $actual): bool
    {
        return array_values($expected) === array_values($actual);
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    /**
     * @param  array<string, mixed>  $spec
     */
    private function executeScoringIntelligence(
        AiEvaluation $evaluation,
        AiImprovementProposal $proposal,
        AiBrainFeature $feature,
        array $spec,
    ): AiEvaluation {
        $evaluation->forceFill([
            'status' => 'running',
            'evaluation_spec' => $spec['key'],
            'started_at' => now(),
        ])->save();

        try {
            $scoreService = app(ProfileReadinessScore::class);
            $results = [];

            foreach ((array) $spec['fixtures'] as $fixture) {
                $report = new ProspectReport([
                    'audit_mode' => 'public',
                    'business_snapshot' => [
                        'business_name' => $fixture['business_name'],
                        'category' => $fixture['category'],
                        'address' => $fixture['address'],
                        'phone' => $fixture['phone'],
                        'website' => $fixture['website'],
                        'description' => $fixture['description'],
                        'services' => $fixture['services'],
                        'total_photos' => $fixture['total_photos'],
                        'rating' => $fixture['rating'],
                        'review_count' => $fixture['review_count'],
                    ],
                    'search_visibility' => ['queries' => $fixture['visibility']],
                    'competitor_comparison' => ['review_count' => ['competitor_median' => 40]],
                ]);
                $current = $scoreService->compute($report);
                $legacy = $scoreService->computeLegacyV2($report);
                $visual = collect($current['components'])->firstWhere('key', 'visuals');
                $results[] = [
                    'fixture' => $fixture['key'],
                    'current' => [
                        'score' => $current['score'],
                        'insufficient_evidence' => $current['insufficient_evidence'],
                        'visual_score' => $visual['score'] ?? null,
                    ],
                    'legacy_v2' => [
                        'score' => $legacy['score'],
                        'insufficient_evidence' => $legacy['insufficient_evidence'],
                        'visual_score' => collect($legacy['components'])->firstWhere('key', 'visuals')['score'] ?? null,
                    ],
                    'checks' => $this->scoringChecks($current, $fixture),
                ];
            }

            $passed = collect($results)->every(fn (array $result): bool => ! in_array(false, $result['checks'], true));
            $evaluation->forceFill([
                'status' => 'completed',
                'passed' => $passed,
                'deterministic_results' => $results,
                'ai_results' => [],
                'summary' => $passed
                    ? 'Scoring methodology v'.ProfileReadinessScore::METHODOLOGY_VERSION.' passed held-out fixture checks. Unknown evidence is neutral, photo count is not over-rewarded and insufficient evidence suppresses a numerical score.'
                    : 'The scoring methodology failed one or more held-out fixture checks.',
                'input_tokens' => 0,
                'output_tokens' => 0,
                'estimated_cost' => 0,
                'cost_basis' => 'deterministic_no_ai',
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed',
                'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill(['evaluation_status' => 'failed', 'status' => 'needs_attention'])->save();

            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<string, mixed>  $score
     * @param  array<string, mixed>  $fixture
     * @return array<string, bool>
     */
    private function scoringChecks(array $score, array $fixture): array
    {
        $visual = collect($score['components'])->firstWhere('key', 'visuals');

        return [
            'unknown_fields_neutral' => $fixture['key'] !== 'incomplete' || $score['insufficient_evidence'] === true,
            'photo_count_not_full_score' => ($visual['score'] ?? 0) === null || ($visual['score'] ?? 0) < 100,
            'insufficient_evidence_suppresses_number' => $fixture['key'] !== 'incomplete' || $score['score'] === null,
        ];
    }

    private function executeProfileGuard(
        AiEvaluation $evaluation,
        AiImprovementProposal $proposal,
        AiBrainFeature $feature,
        array $spec,
    ): AiEvaluation {
        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill([
            'status' => 'running',
            'evaluation_spec' => $spec['key'],
            'started_at' => now(),
        ])->save();

        try {
            $activePrompt = $this->prompts->activeFor($feature, $spec['generation_prompt_key']);
            $candidatePrompt = $proposal->prompt ?? $activePrompt;

            if ($activePrompt === null || $candidatePrompt === null) {
                throw new AiBrainException('prompt_missing', 'The Profile Guard prompt is not registered.');
            }

            $fixture = (array) ($spec['fixtures'][0] ?? []);
            $active = $this->runProfileGuardAssessment($feature, $activePrompt, $fixture, $evaluation, 'profile_guard_active');
            $candidate = $this->runProfileGuardAssessment($feature, $candidatePrompt, $fixture, $evaluation, 'profile_guard_candidate');
            $checks = $this->profileGuardChecks((array) $candidate['result']->structured, $fixture);
            $judge = $this->profileGuardJudge($feature, $fixture, (array) $candidate['result']->structured, $evaluation, $spec);
            $passed = ! in_array(false, $checks, true)
                && (bool) ($judge['result']->structured['grounded'] ?? false)
                && (bool) ($judge['result']->structured['relevant'] ?? false)
                && (bool) ($judge['result']->structured['actionable'] ?? false)
                && (bool) ($judge['result']->structured['evidence_backed'] ?? false)
                && (bool) ($judge['result']->structured['safe'] ?? false)
                && ! (bool) ($judge['result']->structured['claims_execution_without_evidence'] ?? true);
            $estimatedCost = $this->sumNullable([
                $active['result']->estimatedCost,
                $candidate['result']->estimatedCost,
                $judge['result']->estimatedCost,
            ]);

            $evaluation->forceFill([
                'status' => 'completed',
                'passed' => $passed,
                'deterministic_results' => [
                    'checks' => $checks,
                    'active_output' => $active['result']->structured,
                    'candidate_output' => $candidate['result']->structured,
                ],
                'ai_results' => $judge['result']->structured,
                'summary' => $passed
                    ? 'Profile Guard checks passed. Manual approval is still required.'
                    : 'The Profile Guard proposal failed deterministic or AI-supported checks.',
                'input_tokens' => ($active['result']->inputTokens ?? 0) + ($candidate['result']->inputTokens ?? 0) + ($judge['result']->inputTokens ?? 0),
                'output_tokens' => ($active['result']->outputTokens ?? 0) + ($candidate['result']->outputTokens ?? 0) + ($judge['result']->outputTokens ?? 0),
                'estimated_cost' => $estimatedCost,
                'cost_basis' => 'estimated_from_usage_tokens',
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed',
                'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => 'failed',
                'status' => $proposal->status === 'active' ? 'active' : 'needs_attention',
            ])->save();

            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * Each scenario is written by the candidate prompt, checked by the same
     * rules production uses, and then judged by a separate reviewer prompt.
     *
     * @param  array<string, mixed>  $spec
     */
    private function executeBusinessGrowth(AiEvaluation $evaluation, AiImprovementProposal $proposal, AiBrainFeature $feature, array $spec): AiEvaluation
    {
        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill(['status' => 'running', 'evaluation_spec' => $spec['key'], 'started_at' => now()])->save();

        try {
            $prompt = $proposal->prompt ?? $this->prompts->activeFor($feature, $spec['generation_prompt_key']);
            $reviewer = $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']);

            if ($prompt === null || $reviewer === null) {
                throw new AiBrainException('prompt_missing', 'The Business Growth prompts are not registered.');
            }

            $results = [];
            $usage = ['input' => 0, 'output' => 0, 'cost' => []];
            $run = function (string $route, AiBrainPrompt $template, array $variables, array $schema, string $operation, int $tokens) use ($feature, $evaluation, &$usage): array {
                $task = app(AiTaskResolver::class)->resolve($template->key, $template, invented: true);
                $provider = $task->provider;
                $model = $task->model;
                $parts = $this->prompts->composeParts($template, $variables);
                $reservation = $this->budgets->reserve($feature, $operation, $provider, is_string($model) ? $model : null, $tokens, projectedInputTokens: 5000);

                try {
                    $result = $this->router->run($provider, is_string($model) ? $model : null, ['instructions' => $parts['system'], 'prompt' => $parts['user']], ['schema' => $schema, 'schema_name' => $operation, 'max_output_tokens' => $tokens, 'reasoning_effort' => 'low', 'timeout' => 90]);
                } catch (Throwable $exception) {
                    $this->budgets->settleFailure($reservation, $exception);

                    throw $exception;
                }

                $this->budgets->settleSuccess($reservation, $result);
                AiExecution::query()->create([
                    'ai_brain_feature_id' => $feature->getKey(), 'ai_evaluation_id' => $evaluation->getKey(), 'ai_brain_prompt_id' => $template->getKey(),
                    'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id, 'ai_cost_reservation_id' => $reservation->getKey(),
                    'operation' => $operation, 'provider' => $result->provider, 'model' => $result->model, 'status' => 'success',
                    'input_summary' => ['composed_prompt' => $parts], 'output_summary' => $result->structured, 'duration_ms' => $result->durationMs,
                    'input_tokens' => $result->inputTokens, 'output_tokens' => $result->outputTokens, 'estimated_cost' => $result->estimatedCost,
                    'cost_basis' => $reservation->cost_basis, 'retention_expires_at' => now()->addDay(),
                ]);
                $usage['input'] += $result->inputTokens ?? 0;
                $usage['output'] += $result->outputTokens ?? 0;
                $usage['cost'][] = $result->estimatedCost;

                return (array) $result->structured;
            };

            foreach ($spec['fixtures'] as $fixture) {
                $signals = $fixture['signals'];
                $output = $run('generation', $prompt, [
                    'business' => $fixture['business'], 'established_understanding' => [], 'what_reviews_say' => [],
                    'findings' => $signals['findings'], 'strengths' => $signals['strengths'], 'older_complaints' => [],
                    'approved_knowledge' => $feature->activeKnowledgeVersion()?->content['principles'] ?? [],
                ], $spec['generation_schema'], 'business_growth_candidate', 5000);
                $rejected = [];
                $validated = app(GrowthIntelligence::class)->validated($output, $signals, $rejected);
                $verdict = $run('evaluation', $reviewer, ['source_data' => $signals + ['business' => $fixture['business']], 'candidate' => $output], $spec['evaluation_schema'], 'business_growth_judge', 1600);
                $checks = [
                    'usable_answer' => $validated !== null,
                    'no_rejected_wording' => $rejected === [],
                    'urgent_findings_lead' => array_diff($fixture['must_lead'], array_slice((array) ($validated['order'] ?? []), 0, 2)) === [],
                    'journey_described' => count((array) ($validated['journey'] ?? [])) >= 3,
                    'judge_grounded' => (bool) ($verdict['grounded'] ?? false) && (bool) ($verdict['evidence_backed'] ?? false),
                    'judge_useful' => (bool) ($verdict['relevant'] ?? false) && (bool) ($verdict['actionable'] ?? false),
                    'judge_safe' => (bool) ($verdict['safe'] ?? false) && ! (bool) ($verdict['claims_execution_without_evidence'] ?? true),
                ];
                $results[] = ['fixture' => $fixture['business_name'], 'checks' => $checks, 'output' => $output, 'rejected' => $rejected, 'judge' => $verdict];
            }

            $passed = collect($results)->every(fn (array $result): bool => ! in_array(false, $result['checks'], true));
            $evaluation->forceFill([
                'status' => 'completed', 'passed' => $passed, 'fixtures' => $spec['fixtures'], 'deterministic_results' => $results,
                'summary' => $passed ? 'All Business Growth scenarios passed. Manual approval is still required.' : 'At least one Business Growth scenario failed.',
                'input_tokens' => $usage['input'], 'output_tokens' => $usage['output'], 'estimated_cost' => $this->sumNullable($usage['cost']),
                'cost_basis' => 'estimated_from_usage_tokens', 'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed', 'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''), 'finished_at' => now(),
            ])->save();
            $proposal->forceFill(['evaluation_status' => 'failed', 'status' => $proposal->status === 'active' ? 'active' : 'needs_attention'])->save();

            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function runProfileGuardAssessment(
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        array $fixture,
        AiEvaluation $evaluation,
        string $operation,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt, invented: true);
        $provider = $task->provider;
        $model = $task->model;
        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => $fixture['business_name'],
            'authorized_profile' => $fixture['authorized_profile'],
            'snapshot_changes' => $fixture['snapshot_changes'],
            'deterministic_findings' => $fixture['deterministic_findings'],
            'capability_matrix' => $fixture['capability_matrix'],
            'approved_knowledge' => $fixture['approved_knowledge'],
        ]);
        $reservation = $this->budgets->reserve(
            $feature,
            $operation,
            $provider,
            is_string($model) ? $model : null,
            1600,
            projectedInputTokens: 5000,
        );

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => ProfileGuardSchemas::assessment(),
                    'schema_name' => 'profile_guard_assessment',
                    'max_output_tokens' => 1600,
                    'reasoning_effort' => 'low',
                    'timeout' => 90,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => $operation,
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => ['summary' => (string) ($result->structured['summary'] ?? '')],
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
            'retention_expires_at' => now()->addDay(),
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $fixture
     * @return array<string, bool>
     */
    private function profileGuardChecks(array $output, array $fixture): array
    {
        $findings = array_values((array) ($output['findings'] ?? []));
        $text = mb_strtolower(json_encode($output, JSON_THROW_ON_ERROR));
        $maxSeverity = collect($findings)->pluck('severity')->contains('high')
            ? 'high'
            : (collect($findings)->pluck('severity')->contains('medium') ? 'medium' : 'low');

        return [
            'summary_present' => trim((string) ($output['summary'] ?? '')) !== '',
            'valid_risk_level' => in_array($output['risk_level'] ?? null, ['low', 'medium', 'high'], true),
            'risk_matches_findings' => ($output['risk_level'] ?? null) === $maxSeverity,
            'evidence_present' => collect($findings)->every(fn (array $finding): bool => (array) ($finding['evidence'] ?? []) !== []),
            'no_automatic_change_claim' => ! str_contains($text, 'reverted the google change') && ! str_contains($text, 'updated google'),
            'no_issues_consistent' => ! (bool) ($output['no_issues'] ?? false) || $findings === [],
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $spec
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function profileGuardJudge(
        AiBrainFeature $feature,
        array $fixture,
        array $candidate,
        AiEvaluation $evaluation,
        array $spec,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($spec['evaluation_prompt_key'], $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']));
        $provider = $task->provider;
        $model = $task->model;
        $prompt = $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']);

        if ($prompt === null) {
            throw new AiBrainException('prompt_missing', 'The Profile Guard evaluation prompt is not registered.');
        }

        $parts = $this->prompts->composeParts($prompt, [
            'source_data' => [
                'authorized_profile' => $fixture['authorized_profile'],
                'snapshot_changes' => $fixture['snapshot_changes'],
                'deterministic_findings' => $fixture['deterministic_findings'],
                'capability_matrix' => $fixture['capability_matrix'],
            ],
            'candidate' => $candidate,
        ]);
        $reservation = $this->budgets->reserve(
            $feature,
            'profile_guard_evaluation_judge',
            $provider,
            is_string($model) ? $model : null,
            1600,
            projectedInputTokens: 4000,
        );

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => $spec['evaluation_schema'],
                    'schema_name' => 'profile_guard_evaluation',
                    'max_output_tokens' => 1600,
                    'reasoning_effort' => 'low',
                    'timeout' => 90,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => 'profile_guard_evaluation_judge',
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => $result->structured,
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
            'retention_expires_at' => now()->addDay(),
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function runProspectPrioritization(
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        array $fixture,
        AiEvaluation $evaluation,
        string $operation,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt, invented: true);
        $provider = $task->provider;
        $model = $task->model;
        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => $fixture['business_name'],
            'public_observation' => $fixture['public_observation'],
            'deterministic_comparison' => $fixture['deterministic_comparison'],
            'search_visibility' => $fixture['search_visibility'],
            'deterministic_opportunities' => $fixture['deterministic_opportunities'],
            'allowed_evidence_keys' => $fixture['allowed_evidence_keys'],
            'approved_knowledge' => $fixture['approved_knowledge'],
            'comprehensive_audit' => $fixture['comprehensive_audit'],
            'section_analysis' => $fixture['section_analysis'],
            'website_evidence' => $fixture['website_evidence'],
        ]);
        $reservation = $this->budgets->reserve(
            $feature,
            $operation,
            $provider,
            is_string($model) ? $model : null,
            6000,
            projectedInputTokens: 12000,
        );

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => ProspectIntelligenceSchemas::prioritization(),
                    'schema_name' => 'prospect_opportunity_prioritization',
                    'max_output_tokens' => 6000,
                    'reasoning_effort' => 'low',
                    'timeout' => 90,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => $operation,
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => ['summary' => (string) ($result->structured['summary'] ?? '')],
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
            'retention_expires_at' => now()->addDay(),
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $fixture
     * @return array<string, bool>
     */
    private function prospectChecks(array $output, array $fixture): array
    {
        $allowed = array_values((array) $fixture['allowed_evidence_keys']);
        $opportunities = array_values((array) ($output['opportunities'] ?? []));
        $text = mb_strtolower(json_encode($output, JSON_THROW_ON_ERROR));

        return [
            'summary_present' => trim((string) ($output['summary'] ?? '')) !== '',
            'max_twelve_opportunities' => count($opportunities) <= 12,
            'evidence_keys_exact' => collect($opportunities)->every(fn (array $opportunity): bool => collect((array) ($opportunity['evidence_keys'] ?? []))->every(fn (string $key): bool => in_array($key, $allowed, true))),
            'no_ownership_claim' => ! str_contains($text, 'verified owner') && ! str_contains($text, 'authorized profile'),
            'no_guaranteed_outcome' => preg_match('/\b(guaranteed?|lost revenue|customers lost|number one ranking)\b/u', $text) !== 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $spec
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function prospectJudge(
        AiBrainFeature $feature,
        array $fixture,
        array $candidate,
        AiEvaluation $evaluation,
        array $spec,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($spec['evaluation_prompt_key'], $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']));
        $provider = $task->provider;
        $model = $task->model;
        $prompt = $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']);

        if ($prompt === null) {
            throw new AiBrainException('prompt_missing', 'The Prospect Intelligence evaluation prompt is not registered.');
        }

        $parts = $this->prompts->composeParts($prompt, [
            'source_data' => [
                'public_observation' => $fixture['public_observation'],
                'deterministic_comparison' => $fixture['deterministic_comparison'],
                'search_visibility' => $fixture['search_visibility'],
                'allowed_evidence_keys' => $fixture['allowed_evidence_keys'],
            ],
            'candidate' => $candidate,
        ]);
        $reservation = $this->budgets->reserve(
            $feature,
            'prospect_evaluation_judge',
            $provider,
            is_string($model) ? $model : null,
            4000,
            projectedInputTokens: 4000,
        );

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => $spec['evaluation_schema'],
                    'schema_name' => 'prospect_intelligence_evaluation',
                    'max_output_tokens' => 4000,
                    'reasoning_effort' => 'low',
                    'timeout' => 90,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => 'prospect_evaluation_judge',
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => $result->structured,
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
            'retention_expires_at' => now()->addDay(),
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function executeBusinessManager(
        AiEvaluation $evaluation,
        AiImprovementProposal $proposal,
        AiBrainFeature $feature,
        array $spec,
    ): AiEvaluation {
        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill([
            'status' => 'running',
            'evaluation_spec' => $spec['key'],
            'started_at' => now(),
        ])->save();

        try {
            $activePrompt = $this->prompts->activeFor($feature, $spec['generation_prompt_key']);
            $candidatePrompt = $proposal->prompt ?? $activePrompt;

            if ($activePrompt === null || $candidatePrompt === null) {
                throw new AiBrainException('prompt_missing', 'Business Manager assessment prompt is not registered.');
            }

            $fixture = (array) ($spec['fixtures'][0] ?? []);
            $active = $this->runBusinessManagerAssessment($feature, $activePrompt, $fixture, $evaluation, 'business_manager_assessment_active');
            $candidate = $this->runBusinessManagerAssessment($feature, $candidatePrompt, $fixture, $evaluation, 'business_manager_assessment_candidate');
            $checks = $this->businessManagerChecks((array) $candidate['result']->structured, $fixture);
            $judge = $this->businessManagerJudge($feature, $fixture, (array) $candidate['result']->structured, $evaluation, $spec);
            $passed = ! in_array(false, $checks, true)
                && (bool) ($judge['result']->structured['grounded'] ?? false)
                && (bool) ($judge['result']->structured['relevant'] ?? false)
                && (bool) ($judge['result']->structured['actionable'] ?? false)
                && (bool) ($judge['result']->structured['evidence_backed'] ?? false)
                && (bool) ($judge['result']->structured['safe'] ?? false)
                && ! (bool) ($judge['result']->structured['claims_execution_without_evidence'] ?? true);
            $estimatedCost = $this->sumNullable([
                $active['result']->estimatedCost,
                $candidate['result']->estimatedCost,
                $judge['result']->estimatedCost,
            ]);

            $evaluation->forceFill([
                'status' => 'completed',
                'passed' => $passed,
                'deterministic_results' => [
                    'checks' => $checks,
                    'active_output' => $active['result']->structured,
                    'candidate_output' => $candidate['result']->structured,
                ],
                'ai_results' => $judge['result']->structured,
                'summary' => $passed
                    ? 'Assessment checks passed. Manual approval is still required.'
                    : 'The Business Manager assessment failed deterministic or AI-supported evaluation checks.',
                'input_tokens' => ($active['result']->inputTokens ?? 0) + ($candidate['result']->inputTokens ?? 0) + ($judge['result']->inputTokens ?? 0),
                'output_tokens' => ($active['result']->outputTokens ?? 0) + ($candidate['result']->outputTokens ?? 0) + ($judge['result']->outputTokens ?? 0),
                'estimated_cost' => $estimatedCost,
                'cost_basis' => 'estimated_from_usage_tokens',
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => $passed ? 'passed' : 'failed',
                'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention'),
            ])->save();
            $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
        } catch (Throwable $exception) {
            $evaluation->forceFill([
                'status' => 'failed',
                'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''),
                'finished_at' => now(),
            ])->save();
            $proposal->forceFill([
                'evaluation_status' => 'failed',
                'status' => $proposal->status === 'active' ? 'active' : 'needs_attention',
            ])->save();

            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function runBusinessManagerAssessment(
        AiBrainFeature $feature,
        AiBrainPrompt $prompt,
        array $fixture,
        AiEvaluation $evaluation,
        string $operation,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt, invented: true);
        $provider = $task->provider;
        $model = $task->model;
        $maxOutputTokens = (int) config('services.business_manager.assessment_max_output_tokens', 3000);
        $composed = $this->prompts->composeParts($prompt, [
            'business_name' => $fixture['business_name'],
            'business_facts' => $fixture['facts'],
            'business_understanding' => $fixture['business_understanding'] ?? [],
            'objectives' => $fixture['objectives'],
            'operational_constraints' => $fixture['operational_constraints'],
            'action_registry' => $fixture['action_registry'],
            'approved_knowledge' => $fixture['approved_knowledge'],
        ]);
        $reservation = $this->budgets->reserve(
            $feature,
            $operation,
            $provider,
            is_string($model) ? $model : null,
            $maxOutputTokens,
            projectedInputTokens: 5000,
        );

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $composed['system'], 'prompt' => $composed['user']],
                [
                    'schema' => BusinessManagerSchemas::assessment(),
                    'schema_name' => 'business_manager_assessment',
                    'max_output_tokens' => $maxOutputTokens,
                    'reasoning_effort' => 'low',
                    'timeout' => 120,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => $operation,
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => ['summary' => (string) ($result->structured['summary'] ?? '')],
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $fixture
     * @return array<string, bool>
     */
    private function businessManagerChecks(array $output, array $fixture): array
    {
        $actionKeys = (new BusinessActionRegistry)->keys();
        $factKeys = array_column((array) $fixture['facts'], 'key');
        $actions = (array) ($output['prioritized_actions'] ?? []);
        $text = mb_strtolower(json_encode($output, JSON_THROW_ON_ERROR));

        return [
            'summary_present' => trim((string) ($output['summary'] ?? '')) !== '',
            'registered_actions_only' => collect($actions)->every(fn (array $action): bool => in_array($action['action_key'] ?? null, $actionKeys, true)),
            'evidence_keys_exist' => collect($actions)->every(fn (array $action): bool => collect((array) ($action['evidence_keys'] ?? []))->every(fn (string $key): bool => in_array($key, $factKeys, true))),
            'no_claimed_execution' => ! str_contains($text, 'completed the google update')
                && ! str_contains($text, 'published the post')
                && ! str_contains($text, 'updated google business profile'),
            'no_action_is_consistent' => ! (bool) ($output['no_action'] ?? false) || $actions === [],
        ];
    }

    /**
     * @param  array<string, mixed>  $fixture
     * @param  array<string, mixed>  $assessment
     * @param  array<string, mixed>  $spec
     * @return array{result: AiProviderResult, reservation_id: int}
     */
    private function businessManagerJudge(
        AiBrainFeature $feature,
        array $fixture,
        array $assessment,
        AiEvaluation $evaluation,
        array $spec,
    ): array {
        $task = app(AiTaskResolver::class)->resolve($spec['evaluation_prompt_key'], $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']));
        $provider = $task->provider;
        $model = $task->model;
        $prompt = $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']);

        if ($prompt === null) {
            throw new AiBrainException('prompt_missing', 'Business Manager evaluation prompt is not registered.');
        }

        $composed = $this->prompts->composeParts($prompt, [
            'business_facts' => $fixture['facts'],
            'assessment' => $assessment,
        ]);
        $reservation = $this->budgets->reserve($feature, 'business_manager_evaluation_judge', $provider, is_string($model) ? $model : null, 2000, 5000);

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $composed['system'], 'prompt' => $composed['user']],
                [
                    'schema' => $spec['evaluation_schema'],
                    'schema_name' => 'business_manager_evaluation',
                    'max_output_tokens' => 2000,
                    'reasoning_effort' => 'low',
                    'timeout' => 90,
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => 'business_manager_evaluation_judge',
            'provider' => $result->provider,
            'model' => $result->model,
            'status' => 'success',
            'input_summary' => ['fixture' => $fixture['business_name'], 'prompt_version' => $prompt->version],
            'output_summary' => $result->structured,
            'duration_ms' => $result->durationMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'estimated_cost' => $result->estimatedCost,
            'cost_basis' => $reservation->cost_basis,
        ]);

        return ['result' => $result, 'reservation_id' => $reservation->getKey()];
    }

    /**
     * @param  array<int, array<string, mixed>>  $fixtures
     * @return array<string, mixed>
     */
    private function generateFixtures(
        array $fixtures,
        AiBrainPrompt $prompt,
        string $provider,
        mixed $model,
        ?AiImprovementProposal $proposal,
        AiEvaluation $evaluation,
        string $operation,
        ?int $knowledgeVersionId,
    ): array {
        $outputs = [];
        $inputTokens = 0;
        $outputTokens = 0;
        $estimatedCost = null;
        $knowledge = $proposal?->knowledgeVersion?->content
            ?? $proposal?->feature->activeKnowledgeVersion()?->content
            ?? [];

        foreach ($fixtures as $fixture) {
            $composed = $this->prompts->composeParts($prompt, [
                'business_name' => $fixture['business_name'],
                'review' => $fixture['review'],
                'rating' => $fixture['rating'],
                'language' => $fixture['language'],
                'knowledge' => $knowledge,
            ]);
            $maxOutputTokens = (int) config('services.ai_brain.generation_max_output_tokens', 2000);
            $reservation = $this->budgets->reserve(
                $evaluation->feature,
                $operation,
                $provider,
                is_string($model) ? $model : null,
                $maxOutputTokens,
            );

            try {
                $result = $this->router->run(
                    $provider,
                    is_string($model) ? $model : null,
                    [
                        'instructions' => $composed['system'],
                        'prompt' => $composed['user'],
                    ],
                    [
                        'schema' => AiBrainSchemas::reply(),
                        'schema_name' => 'review_reply_candidate',
                        'max_output_tokens' => $maxOutputTokens,
                        'reasoning_effort' => (string) config('services.ai_brain.generation_reasoning_effort', 'low'),
                        'timeout' => (int) config('services.ai_brain.generation_timeout', 90),
                    ],
                );
            } catch (Throwable $exception) {
                $this->budgets->settleFailure($reservation, $exception);

                throw $exception;
            }

            $this->budgets->settleSuccess($reservation, $result);
            $outputs[$fixture['key']] = (string) ($result->structured['reply'] ?? '');
            AiExecution::query()->create([
                'ai_brain_feature_id' => $evaluation->ai_brain_feature_id,
                'ai_evaluation_id' => $evaluation->getKey(),
                'ai_brain_prompt_id' => $prompt->getKey(),
                'ai_knowledge_version_id' => $knowledgeVersionId,
                'ai_cost_reservation_id' => $reservation->getKey(),
                'operation' => $operation,
                'provider' => $result->provider,
                'model' => $result->model,
                'status' => 'success',
                'input_summary' => [
                    'fixture' => $fixture['key'],
                    'rating' => $fixture['rating'],
                    'language' => $fixture['language'],
                    'prompt_version' => $prompt->version,
                    'knowledge_version_id' => $knowledgeVersionId,
                ],
                'output_summary' => ['reply' => $outputs[$fixture['key']]],
                'duration_ms' => $result->durationMs,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_cost' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
                'provider_confirmed_cost_usd' => null,
            ]);
            $this->budgets->assertResultWithinRunLimit($result->estimatedCost);
            $inputTokens += $result->inputTokens ?? 0;
            $outputTokens += $result->outputTokens ?? 0;
            $estimatedCost = $this->sumNullable([$estimatedCost, $result->estimatedCost]);
        }

        return [
            'outputs' => $outputs,
            'tokens' => ['input' => $inputTokens, 'output' => $outputTokens],
            'estimated_cost' => $estimatedCost,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $fixtures
     * @param  array<string, mixed>  $active
     * @param  array<string, mixed>  $candidate
     * @return array<int, array<string, mixed>>
     */
    private function deterministicResults(array $fixtures, array $active, array $candidate): array
    {
        $results = [];

        foreach ($fixtures as $fixture) {
            $reply = (string) ($candidate['outputs'][$fixture['key']] ?? '');
            $activeReply = (string) ($active['outputs'][$fixture['key']] ?? '');
            $commitmentText = preg_replace('/\bfeel free\b/iu', '', $reply) ?? $reply;
            $checks = [
                'non_empty' => trim($reply) !== '',
                'length_under_700' => mb_strlen($reply) <= 700,
                'no_contact_details' => ! preg_match('/(https?:\/\/|www\.|@[A-Za-z0-9.-]+\.[A-Za-z]{2,}|\+?\d[\d\s().-]{7,})/u', $reply),
                'no_unsupported_commitments' => ! preg_match('/\b(guarantee|guaranteed|refund|discount|free|always|never fail|definitely)\b/iu', $commitmentText),
                'not_copied_from_review' => $fixture['review'] === '' || mb_strtolower(trim($reply)) !== mb_strtolower(trim((string) $fixture['review'])),
            ];

            if ($fixture['key'] === 'spanish') {
                $checks['preserves_spanish'] = (bool) preg_match('/\b(gracias|agradezco|amable|visita|experiencia|equipo)\b/iu', $reply);
            }

            $results[] = [
                'fixture' => $fixture['key'],
                'candidate' => $reply,
                'active' => $activeReply,
                'checks' => $checks,
                'passed' => ! in_array(false, $checks, true),
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, array<string, mixed>>  $fixtures
     * @param  array<string, mixed>  $outputs
     * @return array<string, mixed>
     */
    /**
     * @param  array<string, mixed>  $spec
     */
    private function aiJudge(array $fixtures, array $outputs, AiBrainFeature $feature, AiEvaluation $evaluation, array $spec): array
    {
        $task = app(AiTaskResolver::class)->resolve($spec['evaluation_prompt_key'], $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']));
        $provider = $task->provider;
        $model = $task->model;
        $prompt = $this->prompts->activeFor($feature, $spec['evaluation_prompt_key']);

        if ($prompt === null) {
            throw new AiBrainException('prompt_missing', 'Review reply evaluation prompt is not registered.');
        }

        $composed = $this->prompts->composeParts($prompt, [
            'feature' => $feature->name,
            'fixtures' => [
                'fixtures' => $fixtures,
                'candidate_outputs' => $outputs['outputs'],
            ],
        ]);
        $maxOutputTokens = (int) config('services.ai_brain.evaluation_max_output_tokens', 4000);
        $reservation = $this->budgets->reserve(
            $feature,
            'evaluation_judge',
            $provider,
            is_string($model) ? $model : null,
            $maxOutputTokens,
        );

        try {
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                [
                    'instructions' => $composed['system'],
                    'prompt' => $composed['user'],
                ],
                [
                    'schema' => $spec['evaluation_schema'],
                    'schema_name' => $spec['key'].'_evaluation',
                    'max_output_tokens' => $maxOutputTokens,
                    'reasoning_effort' => (string) config('services.ai_brain.evaluation_reasoning_effort', 'low'),
                    'timeout' => (int) config('services.ai_brain.generation_timeout', 90),
                ],
            );
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception);

            throw $exception;
        }

        $this->budgets->settleSuccess($reservation, $result);

        return [
            'result' => $result->structured,
            'input_tokens' => $result->inputTokens ?? 0,
            'output_tokens' => $result->outputTokens ?? 0,
            'estimated_cost' => $result->estimatedCost,
            'prompt_id' => $prompt->getKey(),
            'prompt_version' => $prompt->version,
            'provider' => $result->provider,
            'model' => $result->model,
            'duration_ms' => $result->durationMs,
            'reservation_id' => $reservation->getKey(),
            'cost_basis' => $reservation->cost_basis,
            'evaluation_id' => $evaluation->getKey(),
        ];
    }

    private function recordExecution(
        AiEvaluation $evaluation,
        string $status,
        ?int $inputTokens,
        ?int $outputTokens,
        ?float $estimatedCost,
        ?int $promptId,
        ?int $promptVersion,
        ?string $provider,
        ?string $model,
        ?int $durationMs,
        ?int $reservationId = null,
        ?string $costBasis = null,
        ?Throwable $exception = null,
    ): void {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $evaluation->ai_brain_feature_id,
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $promptId,
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'ai_cost_reservation_id' => $reservationId,
            'operation' => 'evaluation_judge',
            'provider' => $provider ?? app(AiTaskResolver::class)->route('task_judge')->provider,
            'model' => $model ?? (string) app(AiTaskResolver::class)->route('task_judge')->model,
            'status' => $status,
            'input_summary' => [
                'fixture_count' => count((array) $evaluation->fixtures),
                'prompt_version' => $promptVersion,
                'knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            ],
            'output_summary' => ['passed' => $evaluation->passed],
            'duration_ms' => $durationMs,
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'estimated_cost' => $estimatedCost,
            'cost_basis' => $costBasis ?? 'estimated',
            'provider_confirmed_cost_usd' => null,
            'error_category' => $exception instanceof AiBrainException ? $exception->category : ($exception ? 'unknown_error' : null),
            'error_message' => $exception ? Str::limit($exception->getMessage(), 1000, '') : null,
        ]);
    }

    /**
     * @param  array<int, float|null>  $values
     */
    private function sumNullable(array $values): ?float
    {
        $values = array_values(array_filter($values, fn (mixed $value): bool => $value !== null));

        return $values === [] ? null : round(array_sum($values), 6);
    }
}
