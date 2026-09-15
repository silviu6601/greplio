<?php

namespace App\Services\Greplio\ReviewReplies;

use RuntimeException;

/**
 * Step 25C — the production review-reply intelligence generator could not return
 * a publishable candidate (provider interrupted, every generation failed, or the
 * review could not be loaded).
 *
 * Throwing keeps the existing production semantics: the draft service catches
 * the failure, records the reason in the draft metadata and falls back to the
 * safe rule-based draft. Nothing is published, and the failure is retryable.
 */
class ReviewReplyIntelligenceGenerationException extends RuntimeException
{
    public function __construct(
        public readonly string $failureReason,
        public readonly bool $retryable = false,
        ?string $message = null,
    ) {
        parent::__construct($message ?? $failureReason);
    }
}
