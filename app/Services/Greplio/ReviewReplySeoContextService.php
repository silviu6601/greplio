<?php

namespace App\Services\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use Illuminate\Support\Str;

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
            $this->reviewTextDetailTerms($review?->review_text, $review?->original_review_text),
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

            foreach (['feature', 'assessment', 'topic', 'category'] as $key) {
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
    private function reviewTextDetailTerms(?string $reviewText, ?string $originalReviewText): array
    {
        $text = Str::of(implode(' ', array_filter([$reviewText, $originalReviewText])))
            ->lower()
            ->toString();

        if (! filled($text)) {
            return [];
        }

        $detailTerms = [
            'cocktail',
            'cocktails',
            'music',
            'dj',
            'food',
            'menu',
            'brunch',
            'happy hour',
            'staff',
            'rooftop views',
            'skyline',
            'terrace',
            'reservation',
            'service',
            'atmosphere',
        ];

        return $this->safeTerms(array_filter(
            $detailTerms,
            fn (string $term): bool => preg_match('/\b'.preg_quote($term, '/').'\b/i', $text) === 1,
        ), 8);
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

            $dedupeKey = Str::of($term)->lower()->toString();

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
            ->replaceMatches('/[^A-Za-z0-9& .,\'-]/', ' ')
            ->squish()
            ->limit(60, '')
            ->toString();

        if (! filled($term) || str_word_count($term) > 5) {
            return null;
        }

        $lower = Str::of($term)->lower()->toString();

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
