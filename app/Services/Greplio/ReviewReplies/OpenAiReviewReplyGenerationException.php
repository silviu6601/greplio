<?php

namespace App\Services\Greplio\ReviewReplies;

use RuntimeException;

class OpenAiReviewReplyGenerationException extends RuntimeException
{
    public function __construct(
        public readonly string $fallbackReason,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorType = null,
        public readonly ?string $safeMessage = null,
        public readonly ?array $responseShape = null,
        public readonly array $unsupportedTerms = [],
        public readonly ?string $retryAfter = null,
        public readonly bool $retryable = false,
        public readonly ?string $messageClassification = null,
        public readonly int $attempts = 1,
    ) {
        parent::__construct($fallbackReason);
    }
}
