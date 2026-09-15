<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use Throwable;

/**
 * Step 25C — one shared recorder for every AI call the review-reply
 * intelligence engine makes (generator, quality director, final selector).
 *
 * The records are the audit trail persisted with the selected draft and the
 * per-call evidence written to the forensic benchmark shards, so the shape is
 * stable and contains no secrets.
 */
final class ReviewReplyAiCallTrace
{
    /**
     * @return array<string, mixed>
     */
    public function record(string $stage, GreplioAiResult $result, float $latencySeconds, ?string $error = null): array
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
    public function failed(string $stage, Throwable $exception, float $latencySeconds): array
    {
        return [
            'stage' => $stage,
            'provider' => (string) config('services.greplio.ai_manager.provider', 'deepseek'),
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

    public function errorMessage(Throwable $exception): string
    {
        if ($exception instanceof GreplioAiException) {
            return $exception->errorCategory.': '.$exception->getMessage();
        }

        return $exception::class.': '.$exception->getMessage();
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeStructured(GreplioAiResult $result): array
    {
        return $result->structured ?? $this->decode($result->content);
    }

    /**
     * @return array<string, mixed>
     */
    public function decode(string $content): array
    {
        $decoded = json_decode(trim($content), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Normalises a structured judge/selector payload: nested maps become
     * uppercase strings so the decisions, dimensions and dimension notes are
     * comparable, and booleans become YES/NO.
     *
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    public function stringifyPayload(?array $payload): array
    {
        $payload = is_array($payload) ? $payload : [];

        foreach ($payload as $key => $value) {
            if (is_array($value) && ! array_is_list($value)) {
                $payload[$key] = array_map(
                    fn ($item): string => is_scalar($item) ? strtoupper((string) $item) : (string) json_encode($item),
                    $value,
                );

                continue;
            }

            if (is_bool($value)) {
                $payload[$key] = $value ? 'YES' : 'NO';
            }
        }

        return $payload;
    }
}
