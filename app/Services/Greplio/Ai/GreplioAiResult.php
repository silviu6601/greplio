<?php

namespace App\Services\Greplio\Ai;

/**
 * Normalized AI run result delivered to business/managers.
 *
 * Domain code reads this value object only; provider-specific response
 * structures never leak into managers. Raw provider payloads may be retained
 * by adapters according to Greplio debug/audit conventions, never here.
 */
class GreplioAiResult
{
    /**
     * @param  array<string, mixed>|null  $structured
     */
    public function __construct(
        public readonly string $task,
        public readonly string $provider,
        public readonly string $model,
        public readonly string $protocol,
        public readonly string $content,
        public readonly ?array $structured = null,
        public readonly ?string $requestId = null,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?int $reasoningTokens = null,
        public readonly ?float $latencyMs = null,
        public readonly ?string $finishReason = null,
        public readonly ?string $errorCategory = null,
    ) {}
}
