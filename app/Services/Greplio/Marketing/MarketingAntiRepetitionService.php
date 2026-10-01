<?php

namespace App\Services\Greplio\Marketing;

use App\Models\BlogPost;
use App\Models\MarketingPost;
use Illuminate\Support\Str;

/**
 * Deterministic, normalized similarity check for marketing content.
 *
 * Deliberately not a vector store: recent hooks, titles and topics are
 * compared with a token Jaccard score plus a normalized-string ratio so the
 * planner can reject obvious near-duplicates before autonomous publishing.
 */
class MarketingAntiRepetitionService
{
    /**
     * @return array{hooks: array<int, string>, titles: array<int, string>, topics: array<int, string>, blog_titles: array<int, string>}
     */
    public function recentWindow(?MarketingPost $excludePost = null, ?BlogPost $excludeBlogPost = null): array
    {
        $postLimit = (int) config('services.greplio.marketing.recent_social_posts', 20);
        $blogLimit = (int) config('services.greplio.marketing.recent_blog_titles', 10);

        $posts = MarketingPost::query()
            ->when($excludePost !== null, static fn ($query) => $query->whereKeyNot($excludePost->getKey()))
            ->orderByDesc('id')
            ->limit($postLimit)
            ->get(['internal_title', 'topic', 'core_copy']);

        $blogTitles = BlogPost::query()
            ->when($excludeBlogPost !== null, static fn ($query) => $query->whereKeyNot($excludeBlogPost->getKey()))
            ->orderByDesc('id')
            ->limit($blogLimit)
            ->pluck('title')
            ->map(static fn ($title): string => (string) $title)
            ->all();

        return [
            'hooks' => $posts
                ->map(static fn (MarketingPost $post): string => (string) Str::of((string) $post->core_copy)->before("\n")->limit(180, ''))
                ->filter()
                ->values()
                ->all(),
            'titles' => $posts->pluck('internal_title')->filter()->values()->all(),
            'topics' => $posts->pluck('topic')->filter()->values()->all(),
            'blog_titles' => $blogTitles,
        ];
    }

    /**
     * @param  array<int, string|null>  $candidates
     * @return array{duplicate: bool, score: float, matched: ?string}
     */
    public function check(string $candidate, array $candidates): array
    {
        $threshold = (float) config('services.greplio.marketing.duplicate_similarity_threshold', 0.7);
        $best = 0.0;
        $matched = null;

        foreach ($candidates as $existing) {
            if (blank($existing)) {
                continue;
            }

            $score = $this->similarity($candidate, (string) $existing);

            if ($score > $best) {
                $best = $score;
                $matched = (string) $existing;
            }
        }

        return [
            'duplicate' => $best >= $threshold,
            'score' => round($best, 4),
            'matched' => $matched,
        ];
    }

    /**
     * @param  array<int, string>  $existing
     */
    public function isDuplicate(string $candidate, array $existing): bool
    {
        return $this->check($candidate, $existing)['duplicate'];
    }

    public function similarity(string $a, string $b): float
    {
        $normalizedA = $this->normalize($a);
        $normalizedB = $this->normalize($b);

        if ($normalizedA === '' || $normalizedB === '') {
            return 0.0;
        }

        if ($normalizedA === $normalizedB) {
            return 1.0;
        }

        $tokensA = $this->tokens($normalizedA);
        $tokensB = $this->tokens($normalizedB);

        $union = array_unique(array_merge($tokensA, $tokensB));
        $intersection = array_intersect($tokensA, $tokensB);

        $jaccard = $union === [] ? 0.0 : count(array_unique($intersection)) / count($union);

        $maxLength = max(strlen($normalizedA), strlen($normalizedB));
        $levenshtein = $maxLength === 0
            ? 0.0
            : 1.0 - (levenshtein($normalizedA, $normalizedB) / $maxLength);

        // Token overlap dominates; the character ratio catches near-identical
        // phrasings with small wording changes.
        return max($jaccard, $levenshtein * 0.9);
    }

    public function normalize(string $value): string
    {
        $value = mb_strtolower($value);
        $value = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return trim($value);
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $normalized): array
    {
        $stopwords = [
            'the', 'and', 'for', 'with', 'that', 'this', 'your', 'you', 'are', 'not', 'but',
            'can', 'how', 'why', 'what', 'when', 'from', 'into', 'they', 'their', 'it', 'is',
            'on', 'in', 'to', 'of', 'a', 'an', 'as', 'at', 'or', 'be', 'by',
        ];

        $tokens = array_filter(
            explode(' ', $normalized),
            static fn (string $token): bool => $token !== '' && ! in_array($token, $stopwords, true),
        );

        return array_values(array_unique($tokens));
    }
}
