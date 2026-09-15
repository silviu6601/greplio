<?php

namespace App\Services\Greplio\Forensics;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 25A.2 — real DeepSeek benchmark of the vNext review-reply engine.
 *
 * Generation, quality-direction and blind A/B judging all run through the
 * configured Greplio AI router (task: review_reply) with no silent provider
 * fallback: a provider failure is recorded as an error on that review instead
 * of being replaced by a different provider. Nothing is written to production
 * review or draft rows.
 */
final class ReviewReplyVNextBenchmarkService
{
    public const AUTO_APPROVE_THRESHOLD = 90;

    /** DeepSeek Flash-like list-price estimate used only for benchmark costing. */
    public const DEFAULT_INPUT_PRICE_PER_MILLION = 0.28;

    public const DEFAULT_OUTPUT_PRICE_PER_MILLION = 0.42;

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly ReviewReplyVNextPromptBuilder $prompts = new ReviewReplyVNextPromptBuilder,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function benchmark(
        array $context,
        float $inputPricePerMillion = self::DEFAULT_INPUT_PRICE_PER_MILLION,
        float $outputPricePerMillion = self::DEFAULT_OUTPUT_PRICE_PER_MILLION,
    ): array {
        $calls = [];
        $attempts = [];

        $first = $this->generate($context, $calls);

        if ($first['failed']) {
            return $this->result($context, $calls, $attempts, null, 'GENERATION_FAILED', $inputPricePerMillion, $outputPricePerMillion, $first['error']);
        }

        $firstJudge = $this->judge($context, $first['parsed'], $calls);
        $attempts[] = $this->attemptRecord(1, $first, $firstJudge);

        $final = $first;
        $finalJudge = $firstJudge;
        $retryUsed = false;

        if (! $this->passesThreshold($firstJudge)) {
            $retryUsed = true;
            $second = $this->generate(
                $context,
                $calls,
                previousReply: (string) ($first['parsed']['reply'] ?? ''),
                retryInstructions: (string) ($firstJudge['parsed']['retry_instructions'] ?? 'Raise the quality above the threshold.'),
                firstJudge: $firstJudge['parsed'] ?? null,
            );

            if ($second['failed']) {
                return $this->result($context, $calls, $attempts, [$final, $finalJudge], 'RETRY_FAILED', $inputPricePerMillion, $outputPricePerMillion, $second['error'], $retryUsed);
            }

            $secondJudge = $this->judge($context, $second['parsed'], $calls);
            $attempts[] = $this->attemptRecord(2, $second, $secondJudge);
            $final = $second;
            $finalJudge = $secondJudge;
        }

        $verdict = $this->finalVerdict($finalJudge);

        return $this->result($context, $calls, $attempts, [$final, $finalJudge], $verdict, $inputPricePerMillion, $outputPricePerMillion, null, $retryUsed);
    }

    /**
     * Blind A/B comparison. $replyA/$replyB are randomized by the caller; the
     * judge never learns which one is the current production reply.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function blindCompare(array $context, string $replyA, string $replyB, array &$calls): array
    {
        $started = microtime(true);

        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_REPLY,
                [
                    'system' => $this->prompts->blindSystemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => $this->prompts->blindUserPrompt($context, $replyA, $replyB),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'vnext_blind_ab',
                    'schema' => $this->prompts->blindSchema(),
                    'reasoning_effort' => $this->reasoningEffort(),
                    'max_output_tokens' => $this->budget('blind_max_output_tokens', 1200),
                ],
            );

            $calls[] = $this->callRecord('blind_ab', $result, microtime(true) - $started, null);

            return [
                'failed' => false,
                'parsed' => $this->normalizeJudgePayload($result->structured ?? $this->decode($result->content)),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $calls[] = $this->failedCallRecord('blind_ab', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->errorMessage($exception)];
        }
    }

    /**
     * Task-level provider runtime settings live in configuration, never in code.
     */
    private function budget(string $key, int $default): int
    {
        return max(1, (int) config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY.".{$key}", $default));
    }

    private function reasoningEffort(): string
    {
        $effort = config('services.greplio.ai_manager.tasks.'.GreplioAiTask::REVIEW_REPLY.'.reasoning_effort', 'low');

        return filled($effort) ? (string) $effort : 'low';
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function generate(
        array $context,
        array &$calls,
        ?string $previousReply = null,
        ?string $retryInstructions = null,
        ?array $firstJudge = null,
    ): array {
        $started = microtime(true);

        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_REPLY,
                [
                    'system' => $this->prompts->generatorSystemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => $this->prompts->generatorUserPrompt($context, $previousReply, $retryInstructions, $firstJudge),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'vnext_generated_reply',
                    'schema' => $this->prompts->generatorSchema(),
                    'reasoning_effort' => $this->reasoningEffort(),
                    'max_output_tokens' => $this->budget('max_output_tokens', 3000),
                ],
            );

            $calls[] = $this->callRecord('generator', $result, microtime(true) - $started, null);
            $parsed = $result->structured ?? $this->decode($result->content);

            if (blank($parsed['reply'] ?? null)) {
                return ['failed' => true, 'parsed' => $parsed, 'error' => 'generator_returned_empty_reply'];
            }

            return ['failed' => false, 'parsed' => $parsed, 'error' => null];
        } catch (Throwable $exception) {
            $calls[] = $this->failedCallRecord('generator', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->errorMessage($exception)];
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $candidate
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    private function judge(array $context, array $candidate, array &$calls): array
    {
        $started = microtime(true);

        try {
            $result = $this->router->run(
                GreplioAiTask::REVIEW_REPLY,
                [
                    'system' => $this->prompts->judgeSystemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => $this->prompts->judgeUserPrompt($context, $candidate),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'vnext_quality_director',
                    'schema' => $this->prompts->judgeSchema(),
                    'reasoning_effort' => $this->reasoningEffort(),
                    'max_output_tokens' => $this->budget('judge_max_output_tokens', 4000),
                ],
            );

            $calls[] = $this->callRecord('quality_director', $result, microtime(true) - $started, null);

            return [
                'failed' => false,
                'parsed' => $this->normalizeJudgePayload($result->structured ?? $this->decode($result->content)),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            $calls[] = $this->failedCallRecord('quality_director', $exception, microtime(true) - $started);

            return ['failed' => true, 'parsed' => [], 'error' => $this->errorMessage($exception)];
        }
    }

    /**
     * @param  array<string, mixed>  $judge
     */
    private function passesThreshold(array $judge): bool
    {
        if ($judge['failed']) {
            return false;
        }

        $parsed = $judge['parsed'];
        $fatal = (array) ($parsed['fatal_checks'] ?? []);
        $fatalTriggered = count(array_filter($fatal, fn ($value): bool => (bool) $value)) > 0;

        return ! $fatalTriggered
            && ($parsed['verdict'] ?? 'RETRY') === 'APPROVE'
            && (int) ($parsed['score'] ?? 0) >= self::AUTO_APPROVE_THRESHOLD
            && ($parsed['missed_retention_or_recovery_opportunity'] ?? false) === false;
    }

    /**
     * @param  array<string, mixed>  $judge
     */
    private function finalVerdict(array $judge): string
    {
        if ($judge['failed']) {
            return 'NEEDS_HUMAN';
        }

        $parsed = $judge['parsed'];
        $fatal = (array) ($parsed['fatal_checks'] ?? []);
        $triggered = array_keys(array_filter($fatal, fn ($value): bool => (bool) $value));

        if ($triggered !== [] || ($parsed['verdict'] ?? null) === 'ESCALATE') {
            return 'ESCALATE';
        }

        return $this->passesThreshold($judge) ? 'APPROVE' : 'NEEDS_HUMAN';
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @param  array<int, array<string, mixed>>  $attempts
     * @param  array<int, mixed>|null  $final
     * @return array<string, mixed>
     */
    private function result(
        array $context,
        array $calls,
        array $attempts,
        ?array $final,
        string $verdict,
        float $inputPricePerMillion,
        float $outputPricePerMillion,
        ?string $error,
        bool $retryUsed = false,
    ): array {
        $generator = $final[0] ?? null;
        $judge = $final[1] ?? null;
        $judgeParsed = is_array($judge) ? ($judge['parsed'] ?? []) : [];

        $inputTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['input_tokens'] ?? 0), $calls));
        $outputTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['output_tokens'] ?? 0), $calls));
        $reasoningTokens = (int) array_sum(array_map(fn (array $call): int => (int) ($call['reasoning_tokens'] ?? 0), $calls));
        $latency = (float) array_sum(array_map(fn (array $call): float => (float) ($call['latency_ms'] ?? 0), $calls));
        $cost = ($inputTokens / 1_000_000 * $inputPricePerMillion) + ($outputTokens / 1_000_000 * $outputPricePerMillion);

        return [
            'review_id' => $context['review']['review_id'] ?? null,
            'location_id' => $context['review']['location_id'] ?? null,
            'rating' => $context['review']['rating'] ?? null,
            'review_text_present' => filled($context['review']['review_text'] ?? null),
            'vnext' => $generator['parsed'] ?? null,
            'final_judge' => $judgeParsed,
            'attempts' => $attempts,
            'retry_used' => $retryUsed,
            'verdict' => $verdict,
            'error' => $error,
            'calls' => $calls,
            'ai_calls' => count($calls),
            'input_tokens' => $inputTokens,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => $reasoningTokens,
            'latency_ms' => round($latency, 1),
            'estimated_cost_usd' => round($cost, 6),
            'fatal_findings' => array_keys(array_filter((array) ($judgeParsed['fatal_checks'] ?? []), fn ($value): bool => (bool) $value)),
            'missed_retention_opportunity' => (bool) ($judgeParsed['missed_retention_or_recovery_opportunity'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $generator
     * @param  array<string, mixed>  $judge
     * @return array<string, mixed>
     */
    private function attemptRecord(int $number, array $generator, array $judge): array
    {
        return [
            'attempt' => $number,
            'reply' => $generator['parsed']['reply'] ?? null,
            'structured' => $generator['parsed'] ?? null,
            'judge' => $judge['parsed'] ?? null,
            'score' => $judge['parsed']['score'] ?? null,
            'verdict' => $judge['parsed']['verdict'] ?? null,
            'error' => $generator['error'] ?? $judge['error'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function callRecord(string $stage, GreplioAiResult $result, float $latencySeconds, ?string $error): array
    {
        return [
            'stage' => $stage,
            'provider' => $result->provider,
            'model' => $result->model,
            'protocol' => $result->protocol,
            'request_id' => $result->requestId,
            'latency_ms' => round($result->latencyMs ?? ($latencySeconds * 1000), 1),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'finish_reason' => $result->finishReason,
            'error' => $error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function failedCallRecord(string $stage, Throwable $exception, float $latencySeconds): array
    {
        return [
            'stage' => $stage,
            'provider' => 'deepseek',
            'model' => (string) config('services.greplio.ai_manager.providers.deepseek.model'),
            'protocol' => (string) config('services.greplio.ai_manager.providers.deepseek.protocol'),
            'request_id' => null,
            'latency_ms' => round($latencySeconds * 1000, 1),
            'input_tokens' => null,
            'output_tokens' => null,
            'reasoning_tokens' => null,
            'finish_reason' => null,
            'error' => $this->errorMessage($exception),
        ];
    }

    private function errorMessage(Throwable $exception): string
    {
        if ($exception instanceof GreplioAiException) {
            return $exception->errorCategory.': '.$exception->getMessage();
        }

        return $exception::class.': '.$exception->getMessage();
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $content): array
    {
        $decoded = json_decode(trim($content), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function normalizeJudgePayload(?array $payload): array
    {
        $payload = is_array($payload) ? $payload : [];

        $dimensionMap = [
            'human_natural_believable' => 'score_human_natural_believable',
            'specific_to_review' => 'score_specific_to_review',
            'customer_relationship_empathy' => 'score_customer_relationship_empathy',
            'cta_retention_recovery' => 'score_cta_retention_recovery',
            'business_understanding' => 'score_business_understanding',
            'natural_local_semantic_relevance' => 'score_natural_local_semantic_relevance',
            'brand_voice' => 'score_brand_voice',
            'non_repetition' => 'score_non_repetition',
            'concision' => 'score_concision',
        ];

        $scores = [];

        foreach ($dimensionMap as $dimension => $key) {
            if (array_key_exists($key, $payload)) {
                $scores[$dimension] = is_numeric($payload[$key]) ? (int) $payload[$key] : 0;
            }
        }

        if ($scores !== []) {
            $payload['dimension_scores'] = $scores;
        }

        $fatalMap = [
            'unsupported_fact' => 'fatal_unsupported_fact',
            'privacy_problem' => 'fatal_privacy_problem',
            'prohibited_review_manipulation' => 'fatal_prohibited_review_manipulation',
            'sensitive_case_requiring_human' => 'fatal_sensitive_case_requiring_human',
        ];

        $fatal = [];

        foreach ($fatalMap as $check => $key) {
            if (array_key_exists($key, $payload)) {
                $fatal[$check] = (bool) $payload[$key];
            }
        }

        if ($fatal !== []) {
            $payload['fatal_checks'] = $fatal;
        }

        if (isset($payload['score'])) {
            $payload['score'] = is_numeric($payload['score']) ? (int) $payload['score'] : 0;
        } elseif ($scores !== []) {
            $payload['score'] = array_sum($scores);
        }

        return $payload;
    }
}
