<?php

namespace App\Services\Greplio\ReviewReplyGenerators\OpenAi;

use App\Models\Review;
use App\Services\Greplio\ReviewReplyGenerators\Contracts\ReviewReplyGeneratorInterface;
use RuntimeException;

class OpenAiReviewReplyGenerator implements ReviewReplyGeneratorInterface
{
    public function generatorSlug(): string
    {
        return 'openai';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.openai.api_key'))
            && filled(config('services.greplio.ai_reply_model'));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generate(Review $review, array $context = []): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('OpenAI review reply generation is not configured.');
        }

        throw new RuntimeException('OpenAI review reply generation is not implemented yet.');
    }
}
