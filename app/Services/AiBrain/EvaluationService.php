<?php

namespace App\Services\AiBrain;

use App\Jobs\RunAiEvaluationJob;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Models\User;
use Illuminate\Support\Str;
use Throwable;

class EvaluationService
{
    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $budgets,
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

        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill(['status' => 'running', 'started_at' => now()])->save();

        try {
            $activePrompt = $this->prompts->activeFor($feature, 'review_reply_generation');
            $candidatePrompt = $proposal->prompt ?? $activePrompt;

            if ($activePrompt === null || $candidatePrompt === null) {
                throw new AiBrainException('prompt_missing', 'Review reply generation prompt is not registered.');
            }

            $fixtures = (array) config('services.ai_brain.review_reply_fixtures', []);
            $generationProvider = (string) config('services.ai_brain.generation_provider', 'deepseek');
            $generationModel = config('services.ai_brain.generation_model');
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
            $aiResult = $this->aiJudge($fixtures, $candidateOutputs, $feature);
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
                $exception,
            );
            throw $exception;
        }

        return $evaluation->refresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $fixtures
     * @return array<string, mixed>|null
     */
    public function request(AiImprovementProposal $proposal, User $actor, bool $dispatch = true): AiEvaluation
    {
        $existing = $proposal->evaluations()->whereIn('status', ['queued', 'running'])->latest()->first();

        if ($existing !== null) {
            return $existing;
        }

        $evaluation = $proposal->evaluations()->create([
            'ai_brain_feature_id' => $proposal->ai_brain_feature_id,
            'ai_brain_prompt_id' => $proposal->ai_brain_prompt_id,
            'ai_knowledge_version_id' => $proposal->ai_knowledge_version_id,
            'status' => 'queued',
            'fixtures' => (array) config('services.ai_brain.review_reply_fixtures', []),
            'executed_by' => $actor->getKey(),
        ]);

        if ($dispatch) {
            RunAiEvaluationJob::dispatch($evaluation->getKey())->onQueue('ai');
        }

        return $evaluation;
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
                    'max_output_tokens' => (int) config('services.ai_brain.generation_max_output_tokens', 2000),
                    'reasoning_effort' => (string) config('services.ai_brain.generation_reasoning_effort', 'low'),
                    'timeout' => (int) config('services.ai_brain.generation_timeout', 90),
                ],
            );
            $outputs[$fixture['key']] = (string) ($result->structured['reply'] ?? '');
            AiExecution::query()->create([
                'ai_brain_feature_id' => $evaluation->ai_brain_feature_id,
                'ai_evaluation_id' => $evaluation->getKey(),
                'ai_brain_prompt_id' => $prompt->getKey(),
                'ai_knowledge_version_id' => $knowledgeVersionId,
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
    private function aiJudge(array $fixtures, array $outputs, AiBrainFeature $feature): array
    {
        $provider = (string) config('services.ai_brain.evaluation_provider', 'deepseek');
        $model = config('services.ai_brain.evaluation_model');
        $prompt = $this->prompts->activeFor($feature, 'review_reply_evaluation');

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
        $result = $this->router->run(
            $provider,
            is_string($model) ? $model : null,
            [
                'instructions' => $composed['system'],
                'prompt' => $composed['user'],
            ],
            [
                'schema' => AiBrainSchemas::evaluation(),
                'schema_name' => 'review_reply_evaluation',
                'max_output_tokens' => (int) config('services.ai_brain.evaluation_max_output_tokens', 4000),
                'reasoning_effort' => (string) config('services.ai_brain.evaluation_reasoning_effort', 'low'),
                'timeout' => (int) config('services.ai_brain.generation_timeout', 90),
            ],
        );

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
        ?Throwable $exception = null,
    ): void {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $evaluation->ai_brain_feature_id,
            'ai_evaluation_id' => $evaluation->getKey(),
            'ai_brain_prompt_id' => $promptId,
            'ai_knowledge_version_id' => $evaluation->ai_knowledge_version_id,
            'operation' => 'evaluation_judge',
            'provider' => $provider ?? (string) config('services.ai_brain.evaluation_provider', 'deepseek'),
            'model' => $model ?? (string) config('services.ai_brain.evaluation_model', ''),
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
