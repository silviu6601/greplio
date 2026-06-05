<?php

namespace App\Services\Greplio\ReviewReplies;

readonly class ReviewReplyGenerationResult
{
    /**
     * @param  array<int, string>  $safetyFlags
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $draftText,
        public string $provider,
        public ?string $model,
        public string $promptVersion,
        public array $safetyFlags = [],
        public array $metadata = [],
    ) {}
}
