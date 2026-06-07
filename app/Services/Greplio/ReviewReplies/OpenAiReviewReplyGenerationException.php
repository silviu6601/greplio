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
    ) {
        parent::__construct($fallbackReason);
    }
}
