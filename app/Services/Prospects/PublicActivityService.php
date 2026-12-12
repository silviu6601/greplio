<?php

namespace App\Services\Prospects;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Deterministic normalization of sampled public review and Google post
 * activity. This service only derives facts from structured provider rows;
 * it never invents a review, a reply, a post or a publication date.
 */
class PublicActivityService
{
    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function reviews(array $items): array
    {
        $rows = collect($items)
            ->map(fn (array $item): ?array => $this->normalizeReview($item))
            ->filter()
            ->unique(fn (array $row): string => filled($row['review_id'] ?? null)
                ? (string) $row['review_id']
                : hash('sha256', $row['reviewer'].'|'.$row['text'].'|'.($row['timestamp']?->toIso8601String() ?? '')))
            ->sortByDesc(fn (array $row): int => $row['timestamp']?->getTimestamp() ?? 0)
            ->values();

        $replied = $rows->filter(fn (array $row): bool => $row['has_owner_reply']);
        $replyDelays = $replied
            ->map(fn (array $row): ?int => $this->daysBetween($row['timestamp'], $row['owner_timestamp']))
            ->filter(fn (?int $days): bool => $days !== null && $days >= 0)
            ->values();

        $latest = $rows->first();
        $latestAgeDays = $latest !== null ? $this->ageInDays($latest['timestamp']) : null;
        $now = now();

        return [
            'observed' => $rows->isNotEmpty(),
            'sampled_count' => $rows->count(),
            'latest_review_age_days' => $latestAgeDays,
            'reviews_last_90_days' => $rows->filter(
                fn (array $row): bool => $row['timestamp'] !== null && $row['timestamp']->greaterThanOrEqualTo($now->copy()->subDays(90)),
            )->count(),
            'observed_owner_replies' => $replied->count(),
            'reply_rate_percent' => $rows->isEmpty() ? null : (int) round(($replied->count() / $rows->count()) * 100),
            'average_reply_delay_days' => $replyDelays->isEmpty() ? null : round($replyDelays->avg(), 1),
            'unanswered_count' => $rows->count() - $replied->count(),
            'recent' => $rows->take(5)->map(fn (array $row): array => [
                'rating' => $row['rating'],
                'text' => $row['text'],
                'reviewer' => $row['reviewer'],
                'review_id' => $row['review_id'],
                'date' => $row['timestamp']?->format('j F Y'),
                'owner_reply' => $row['owner_reply'],
                'has_owner_reply' => $row['has_owner_reply'],
            ])->values()->all(),
            // Every retrieved text, without reviewer identity, for theme analysis.
            'sample' => $rows->map(fn (array $row): array => [
                'rating' => $row['rating'],
                'text' => $row['text'],
                'date' => $row['timestamp']?->toDateString(),
                'has_owner_reply' => $row['has_owner_reply'],
            ])->values()->all(),
            'limitations' => [
                'These are sampled recent reviews, not the complete review history or the official total review count.',
                'A missing owner reply does not mean the business never replies; it only means no reply was observed on the sampled review.',
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function posts(array $items): array
    {
        $rows = collect($items)
            ->map(fn (array $item): ?array => $this->normalizePost($item))
            ->filter()
            ->sortByDesc(fn (array $row): int => $row['timestamp']?->getTimestamp() ?? 0)
            ->values();

        $latest = $rows->first();

        return [
            'observed' => $rows->isNotEmpty(),
            'sampled_count' => $rows->count(),
            'latest_post_age_days' => $latest !== null ? $this->ageInDays($latest['timestamp']) : null,
            'recent' => $rows->take(5)->map(fn (array $row): array => [
                'type' => $row['type'],
                'text' => $row['text'],
                'url' => $row['url'],
                'date' => $row['date'],
                'has_image' => $row['has_image'],
            ])->values()->all(),
            'limitations' => [
                'A no-result response does not prove the business never posted; it only means no public posts were observed in the sampled window.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function normalizeReview(array $item): ?array
    {
        // The customer's own words; the provider also returns a translation.
        $text = trim((string) (($item['original_review_text'] ?? null) ?: ($item['review_text'] ?? '')));

        $rating = data_get($item, 'rating.value', $item['rating'] ?? null);
        $timestamp = $this->parseDate($item['timestamp'] ?? null);
        $ownerTimestamp = $this->parseDate($item['owner_timestamp'] ?? null);

        if ($text === '' && ! is_numeric($rating) && $timestamp === null) {
            return null;
        }

        if ($timestamp !== null && $timestamp->isFuture()) {
            return null;
        }

        if ($ownerTimestamp !== null && $ownerTimestamp->isFuture()) {
            $ownerTimestamp = null;
        }

        $ownerReply = trim((string) (($item['original_owner_answer'] ?? null) ?: ($item['owner_answer'] ?? '')));

        return [
            'rating' => is_numeric($rating) ? (int) $rating : null,
            'text' => $text,
            'reviewer' => trim((string) ($item['profile_name'] ?? '')),
            'review_id' => trim((string) ($item['review_id'] ?? '')),
            'timestamp' => $timestamp,
            'owner_timestamp' => $ownerTimestamp,
            'owner_reply' => $ownerReply !== '' ? $ownerReply : null,
            'has_owner_reply' => $ownerReply !== '',
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    private function normalizePost(array $item): ?array
    {
        $text = trim((string) ($item['post_text'] ?? ''));
        $date = trim((string) ($item['post_date'] ?? ''));
        $timestamp = $this->parseDate($item['timestamp'] ?? null);

        if ($text === '' && $date === '' && $timestamp === null) {
            return null;
        }

        return [
            'type' => trim((string) ($item['type'] ?? 'google_business_post')),
            'text' => $text !== '' ? mb_substr($text, 0, 220) : null,
            'url' => trim((string) ($item['url'] ?? '')),
            'date' => $date !== '' ? $date : ($timestamp?->format('j F Y') ?? null),
            'timestamp' => $timestamp,
            'has_image' => filled($item['images_url'] ?? $item['images'] ?? null),
        ];
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value));
        } catch (Throwable) {
            return null;
        }
    }

    private function ageInDays(?Carbon $timestamp): ?int
    {
        if ($timestamp === null) {
            return null;
        }

        return max(0, (int) floor($timestamp->floatDiffInDays(now())));
    }

    private function daysBetween(?Carbon $from, ?Carbon $to): ?int
    {
        if ($from === null || $to === null) {
            return null;
        }

        return max(0, (int) floor($from->floatDiffInDays($to)));
    }
}
