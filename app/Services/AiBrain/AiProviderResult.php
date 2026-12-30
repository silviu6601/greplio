<?php

namespace App\Services\AiBrain;

class AiProviderResult
{
    /**
     * @param  array<string, mixed>|null  $structured
     * @param  array<int, array{id: string, url: string, title: ?string}>  $citations
     */
    public function __construct(
        public readonly string $provider,
        public readonly string $model,
        public readonly string $protocol,
        public readonly string $content,
        public readonly ?array $structured,
        public readonly array $citations = [],
        public readonly int $searchCallCount = 0,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
        public readonly ?int $durationMs = null,
        public readonly ?float $estimatedCost = null,
        public readonly ?string $requestId = null,
        public readonly ?int $promptCacheHitTokens = null,
        public readonly ?int $promptCacheMissTokens = null,
        public readonly ?int $reasoningTokens = null,
        public readonly ?string $finishReason = null,
        public readonly ?string $pricingVersion = null,
        public readonly ?string $returnedModel = null,
    ) {}
}
