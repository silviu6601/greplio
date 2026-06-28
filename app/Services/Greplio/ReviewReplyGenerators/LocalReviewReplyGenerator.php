<?php

namespace App\Services\Greplio\ReviewReplyGenerators;

use App\Models\Review;
use App\Services\Greplio\ReviewReplyGenerators\Contracts\ReviewReplyGeneratorInterface;
use Illuminate\Support\Str;

class LocalReviewReplyGenerator implements ReviewReplyGeneratorInterface
{
    /**
     * @var array<int, string>
     */
    private const BLOCKED_PHRASES = [
        'refund',
        'refunds',
        'we guarantee',
        'guaranteed',
        'private customer details',
        'private patient details',
        'private client details',
    ];

    public function generatorSlug(): string
    {
        return 'local-deterministic';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function generate(Review $review, array $context = []): string
    {
        $reply = 'Hi there, thank you for taking the time to share your feedback.';

        if ($review->rating >= 4) {
            $reply .= ' We are glad to hear you had a positive experience.';
        } else {
            $reply .= ' We are sorry your experience did not meet expectations, and we would like the opportunity to follow up.';
        }

        if (filled($context['brand_voice'] ?? null)) {
            $reply .= ' We will keep our response aligned with our reply style.';
        }

        return Str::limit($this->sanitize($reply, $context), 1000, '');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function sanitize(string $reply, array $context): string
    {
        foreach ($this->blockedPhrases($context) as $phrase) {
            $reply = str_ireplace($phrase, '', $reply);
        }

        return trim(preg_replace('/\s+/', ' ', $reply) ?? $reply);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, string>
     */
    private function blockedPhrases(array $context): array
    {
        return array_values(array_filter(array_unique(array_merge(
            self::BLOCKED_PHRASES,
            $context['forbidden_phrases'] ?? [],
        ))));
    }
}
