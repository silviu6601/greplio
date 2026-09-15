<?php

namespace App\Services\Greplio\Forensics;

use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyIntelligenceEngine;

/**
 * Step 25C — forensic benchmark harness.
 *
 * This service owns no reply intelligence of its own: it runs the ONE canonical
 * production engine (ReviewReplyIntelligenceEngine: generator → quality
 * director → bounded READY/REVISE loop → final selector) and returns the
 * benchmark record the shards and the archive already consume. That is what
 * makes the benchmark and production incapable of drifting apart.
 *
 * The blind A/B comparison stays here because it is benchmark-only evidence.
 */
final class ReviewReplyVNextBenchmarkService
{
    /** DeepSeek Flash-like list-price estimate used only for benchmark costing. */
    public const DEFAULT_INPUT_PRICE_PER_MILLION = ReviewReplyIntelligenceEngine::DEFAULT_INPUT_PRICE_PER_MILLION;

    public const DEFAULT_OUTPUT_PRICE_PER_MILLION = ReviewReplyIntelligenceEngine::DEFAULT_OUTPUT_PRICE_PER_MILLION;

    public const OUTCOME_READY = ReviewReplyIntelligenceEngine::OUTCOME_READY;

    public const OUTCOME_FINAL_SELECTOR = ReviewReplyIntelligenceEngine::OUTCOME_FINAL_SELECTOR;

    public const OUTCOME_GENERATION_FAILED = ReviewReplyIntelligenceEngine::OUTCOME_GENERATION_FAILED;

    public const OUTCOME_INTERRUPTED = ReviewReplyIntelligenceEngine::OUTCOME_INTERRUPTED;

    public function __construct(
        private readonly ReviewReplyIntelligenceEngine $engine,
    ) {}

    /**
     * Configured generation bound (GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS).
     */
    public function maxGenerations(): int
    {
        return $this->engine->maxGenerations();
    }

    /**
     * Full vNext benchmark record for one review context.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function benchmark(
        array $context,
        float $inputPricePerMillion = self::DEFAULT_INPUT_PRICE_PER_MILLION,
        float $outputPricePerMillion = self::DEFAULT_OUTPUT_PRICE_PER_MILLION,
    ): array {
        return $this->engine->run($context, $inputPricePerMillion, $outputPricePerMillion)->toBenchmarkRecord();
    }

    /**
     * Blind A/B comparison. $replyA/$replyB are randomized by the caller; the
     * judge never learns which one is the current production reply.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $calls
     * @return array<string, mixed>
     */
    public function blindCompare(array $context, string $replyA, string $replyB, array &$calls): array
    {
        return $this->engine->blindCompare($context, $replyA, $replyB, $calls);
    }
}
