<?php

namespace App\Services\Greplio\ContentIdeas;

use Illuminate\Support\Str;

/**
 * Step 29A — semantic repetition detection for content ideas.
 *
 * A new idea must not merely restate a topic Greplio already used, dismissed or
 * published recently. Titles alone are not enough ("Sunday brunch" vs "Brunch
 * every Sunday"), so this guard compares the significant words of two topics.
 */
class ContentIdeaRepetitionGuard
{
    /** Topics at or above this word overlap count as the same concept. */
    public const SIMILARITY_THRESHOLD = 0.6;

    /**
     * @param  array<int, string>  $history
     */
    public function isRepeat(string $title, array $history): bool
    {
        $candidate = $this->tokens($title);

        foreach ($history as $previous) {
            if (trim($previous) === '') {
                continue;
            }

            if ($this->similarityToTokens($candidate, $this->tokens($previous)) >= self::SIMILARITY_THRESHOLD) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collapse near-duplicate ideas inside one model response, keeping the
     * first (highest-priority) one.
     *
     * @param  array<int, array<string, mixed>>  $ideas
     * @return array<int, array<string, mixed>>
     */
    public function dedupe(array $ideas): array
    {
        $kept = [];

        foreach ($ideas as $idea) {
            $tokens = $this->tokens((string) ($idea['title'] ?? ''));
            $duplicate = false;

            foreach ($kept as $existing) {
                if ($this->similarityToTokens($tokens, $existing['tokens']) >= self::SIMILARITY_THRESHOLD) {
                    $duplicate = true;

                    break;
                }
            }

            if (! $duplicate) {
                $kept[] = ['idea' => $idea, 'tokens' => $tokens];
            }
        }

        return array_values(array_map(fn (array $entry): array => $entry['idea'], $kept));
    }

    /**
     * @return array<int, string>
     */
    public function tokens(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii($text))) ?: [];
        $stop = ['the', 'and', 'for', 'with', 'your', 'our', 'you', 'this', 'that', 'from', 'into', 'about', 'what', 'when', 'how', 'why', 'are', 'was', 'were', 'will', 'can', 'not', 'but', 'all', 'new', 'post', 'idea', 'content'];

        $tokens = [];

        foreach ($words as $word) {
            if (mb_strlen($word) >= 3 && ! in_array($word, $stop, true)) {
                $tokens[] = $word;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * @param  array<int, string>  $left
     * @param  array<int, string>  $right
     */
    private function similarityToTokens(array $left, array $right): float
    {
        if ($left === [] || $right === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($left, $right));

        return $intersection / max(1, min(count($left), count($right)));
    }
}
