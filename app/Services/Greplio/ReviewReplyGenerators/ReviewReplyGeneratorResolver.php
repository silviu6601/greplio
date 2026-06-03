<?php

namespace App\Services\Greplio\ReviewReplyGenerators;

use App\Services\Greplio\ReviewReplyGenerators\Contracts\ReviewReplyGeneratorInterface;
use App\Services\Greplio\ReviewReplyGenerators\OpenAi\OpenAiReviewReplyGenerator;

class ReviewReplyGeneratorResolver
{
    public function __construct(
        private LocalReviewReplyGenerator $localReviewReplyGenerator,
        private OpenAiReviewReplyGenerator $openAiReviewReplyGenerator,
    ) {}

    public function resolve(): ReviewReplyGeneratorInterface
    {
        if (
            config('services.greplio.ai_reply_provider', 'local') === 'openai'
            && $this->openAiReviewReplyGenerator->isConfigured()
        ) {
            return $this->openAiReviewReplyGenerator;
        }

        return $this->localReviewReplyGenerator;
    }
}
