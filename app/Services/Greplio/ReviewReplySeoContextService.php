<?php

namespace App\Services\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;

class ReviewReplySeoContextService
{
    /**
     * @var array<int, string>
     */
    private array $blockedTerms = [
        'legal',
        'lawsuit',
        'police',
        'injury',
        'sick',
        'food poisoning',
        'discrimination',
        'harassment',
        'refund',
        'compensation',
        'scam',
        'fraud',
        'theft',
    ];

    /**
     * @var array<int, string>
     */
    private array $reviewTermStopWords = [
        'about',
        'after',
        'again',
        'also',
        'because',
        'been',
        'being',
        'could',
        'from',
        'great',
        'have',
        'just',
        'like',
        'really',
        'that',
        'their',
        'there',
        'they',
        'this',
        'cookie',
        'secret',
        'token',
        'very',
        'visit',
        'with',
        'would',
        'your',
    ];

    /**
     * @return array{business_name: ?string, city: ?string, state: ?string, country: ?string, business_categories: array<int, string>, grounded_review_terms: array<int, string>, safe_business_terms: array<int, string>, seo_terms: array<int, string>}
     */
    public function contextFor(Location $location, ?ReviewAnalysisResult $analysisResult, ?Review $review = null): array
    {
        $snapshot = $this->latestSnapshot($location);
        $businessName = $this->safeTerm($snapshot?->business_name) ?? $this->safeTerm($location->name);
        $categories = $this->safeTerms(array_merge(
            [$snapshot?->primary_category],
            is_array($snapshot?->additional_categories) ? $snapshot->additional_categories : [],
        ), 3);

        $groundedReviewTerms = $this->safeTerms(array_merge(
            $this->reviewTextTerms($review?->review_text, $review?->original_review_text),
            $this->safeTerms($analysisResult?->topics ?? [], 8),
            $this->safeTerms($analysisResult?->praise_categories ?? [], 8),
            $this->safeTerms($analysisResult?->complaint_categories ?? [], 8),
            $this->highlightFeatureTerms($analysisResult?->review_highlights ?? []),
        ), 8);

        $safeBusinessTerms = $this->safeTerms(array_merge(
            [$businessName],
            [$this->safeTerm($location->city)],
            [$this->safeTerm($location->state)],
            [$this->safeTerm($location->country)],
            $categories,
            $this->safeLocationMetadataTerms($location),
        ), 8);

        return [
            'business_name' => $businessName,
            'city' => $this->safeTerm($location->city),
            'state' => $this->safeTerm($location->state),
            'country' => $this->safeTerm($location->country),
            'business_categories' => $categories,
            'grounded_review_terms' => $groundedReviewTerms,
            'safe_business_terms' => $safeBusinessTerms,
            'seo_terms' => $this->safeTerms(array_merge($groundedReviewTerms, $safeBusinessTerms), 2),
        ];
    }

    private function latestSnapshot(Location $location): ?BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->latest('id')
            ->first();
    }

    /**
     * @param  array<int|string, mixed>  $highlights
     * @return array<int, string>
     */
    private function highlightFeatureTerms(array $highlights): array
    {
        $terms = [];

        foreach ($highlights as $highlight) {
            if (! is_array($highlight)) {
                continue;
            }

            foreach (['feature', 'topic', 'category'] as $key) {
                if (isset($highlight[$key])) {
                    $terms[] = $highlight[$key];
                }
            }
        }

        return $this->safeTerms($terms, 8);
    }

    /**
     * @return array<int, string>
     */
    private function reviewTextTerms(?string $reviewText, ?string $originalReviewText): array
    {
        $text = str(implode(' ', array_filter([$reviewText, $originalReviewText])))
            ->replaceMatches('/https?:\/\/\S+/i', ' ')
            ->replaceMatches('/\b(authorization|api[_-]?key|access[_-]?token|refresh[_-]?token|token|cookie|session[_-]?id|csrf[_-]?token|password)\s*[:=]\s*\S+/i', ' ')
            ->replaceMatches('/[^\p{L}\p{N} ]+/u', ' ')
            ->squish()
            ->toString();
        $text = mb_strtolower($text);

        if (! filled($text)) {
            return [];
        }

        preg_match_all('/\b[\p{L}\p{N}]{4,}\b/u', $text, $matches);

        return $this->safeTerms(array_values(array_filter(
            array_unique($matches[0] ?? []),
            fn (string $term): bool => ! in_array($term, $this->reviewTermStopWords, true)
                && preg_match('/\d/', $term) !== 1,
        )), 8);
    }

    /**
     * @return array<int, string>
     */
    private function safeLocationMetadataTerms(Location $location): array
    {
        $terms = [
            $location->region,
        ];

        if (is_array($location->address_components)) {
            $terms = array_merge($terms, $this->flattenScalarTerms($location->address_components));
        }

        return $this->safeTerms($terms, 4);
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<int, string>
     */
    private function flattenScalarTerms(array $values): array
    {
        $terms = [];

        foreach ($values as $value) {
            if (is_array($value)) {
                $terms = array_merge($terms, $this->flattenScalarTerms($value));

                continue;
            }

            if (is_scalar($value) && filled((string) $value)) {
                $terms[] = (string) $value;
            }
        }

        return $terms;
    }

    /**
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function safeTerms(array $values, int $limit): array
    {
        $terms = [];

        foreach ($values as $value) {
            $term = $this->safeTerm(is_scalar($value) ? (string) $value : null);

            if ($term === null) {
                continue;
            }

            $dedupeKey = mb_strtolower($term);

            if (array_key_exists($dedupeKey, $terms)) {
                continue;
            }

            $terms[$dedupeKey] = $term;

            if (count($terms) >= $limit) {
                break;
            }
        }

        return array_values($terms);
    }

    private function safeTerm(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        $term = str((string) $value)
            ->replace('_', ' ')
            ->replaceMatches('/https?:\/\/\S+/i', '')
            ->replaceMatches('/\b(authorization|api[_-]?key|access[_-]?token|refresh[_-]?token|token|cookie|session[_-]?id|csrf[_-]?token|password)\s*[:=]\s*\S+/i', '')
            ->replaceMatches('/[^\p{L}\p{N}& .,\'-]/u', ' ')
            ->squish()
            ->limit(60, '')
            ->toString();

        preg_match_all('/[\p{L}\p{N}]+/u', $term, $matches);

        if (! filled($term) || count($matches[0] ?? []) > 5) {
            return null;
        }

        $lower = mb_strtolower($term);

        foreach ($this->blockedTerms as $blockedTerm) {
            if ($lower === $blockedTerm || str_contains($lower, $blockedTerm)) {
                return null;
            }
        }

        if (preg_match('/\b(fuck|shit|damn|bitch|asshole)\b/i', $term) === 1) {
            return null;
        }

        return $term;
    }
}
