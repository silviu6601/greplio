<?php

namespace App\Services\Greplio;

use App\Models\BusinessProfileSnapshot;
use Illuminate\Support\Carbon;

/**
 * Step 20N.1 — dynamic numeric fact hygiene for Google Post copy.
 *
 * The Google Business Profile already displays current rating, review count,
 * hours and address. Exact dynamic numbers add little customer value in a
 * post and can become stale, so the default policy excludes them from copy
 * unless the post is explicitly about that fact, the source is fresh and the
 * fact is properly attributed internally (metadata only).
 */
final class GooglePostDynamicFactPolicy
{
    public const POLICY_DEFAULT = 'default_exclude_exact_dynamic_metrics';

    public const MAX_FRESHNESS_DAYS = 30;

    /**
     * @return array<string, mixed>|null
     */
    public function annotate(?BusinessProfileSnapshot $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }
        $sourceTimestamp = (string) ($snapshot->fetched_at ?? $snapshot->updated_at ?? $snapshot->created_at ?? '');

        return [
            'rating' => [
                'value' => $snapshot->rating,
                'dynamic_fact' => true,
                'source_timestamp' => $sourceTimestamp,
                'fact_freshness_days' => $this->freshnessDays($sourceTimestamp),
                'policy' => self::POLICY_DEFAULT,
            ],
            'review_count' => [
                'value' => $snapshot->review_count,
                'dynamic_fact' => true,
                'source_timestamp' => $sourceTimestamp,
                'fact_freshness_days' => $this->freshnessDays($sourceTimestamp),
                'policy' => self::POLICY_DEFAULT,
            ],
            'work_hours' => [
                'value' => $snapshot->work_hours,
                'dynamic_fact' => true,
                'source_timestamp' => $sourceTimestamp,
                'fact_freshness_days' => $this->freshnessDays($sourceTimestamp),
                'policy' => self::POLICY_DEFAULT,
            ],
        ];
    }

    public function sanitize(string $text, bool $allowExactDynamicMetrics = false): string
    {
        if ($allowExactDynamicMetrics) {
            return $text;
        }
        $patterns = [
            '/\b\d(?:\.\d)?-star rating\b/i' => 'feedback',
            '/\brating of\s+\d(?:\.\d)?\b/i' => 'feedback',
            '/\b\d(?:\.\d)? out of 5\b/i' => '',
            '/\bover\s+\d[\d,]*\s*(?:more\s+)?reviews?\b/i' => 'feedback',
            '/\bfrom over\s+\d[\d,]*\s*reviews?\b/i' => '',
            '/\b\d[\d,]*\s*reviews?\b/i' => 'feedback',
            '/\b\d[\d,]*\s*ratings?\b/i' => 'feedback',
            '/\b(?:4|5)\.\d-star\b/i' => 'feedback',
        ];

        return trim((string) preg_replace(array_keys($patterns), array_values($patterns), $text));
    }

    /**
     * Full postal addresses are already exposed on the profile; they are not
     * repeated automatically in post copy.
     *
     * @param  array<int, string>  $addresses
     */
    public function sanitizeAddresses(string $text, array $addresses, bool $allowRedundantAddress = false): string
    {
        if ($allowRedundantAddress) {
            return $text;
        }
        $clean = $text;
        foreach (array_values(array_filter(array_map('trim', $addresses))) as $address) {
            if ($address !== '') {
                $clean = str_replace($address, '', $clean);
                $clean = str_ireplace($address, '', $clean);
            }
        }

        return trim((string) preg_replace('/\s+/', ' ', $clean));
    }

    /**
     * @param  array<string, mixed>  $annotated
     */
    public function isFresh(array $annotated, string $fact): bool
    {
        $days = (int) ($annotated[$fact]['fact_freshness_days'] ?? PHP_INT_MAX);

        return $days <= self::MAX_FRESHNESS_DAYS;
    }

    public function freshHours(?BusinessProfileSnapshot $snapshot): bool
    {
        if ($snapshot === null || blank($snapshot->work_hours)) {
            return false;
        }
        $sourceTimestamp = (string) ($snapshot->fetched_at ?? $snapshot->updated_at ?? $snapshot->created_at ?? '');

        return $sourceTimestamp !== '' && $this->freshnessDays($sourceTimestamp) <= self::MAX_FRESHNESS_DAYS;
    }

    public function freshnessDays(string $sourceTimestamp): int
    {
        if ($sourceTimestamp === '') {
            return PHP_INT_MAX;
        }

        try {
            return (int) Carbon::parse($sourceTimestamp)->diffInDays(now());
        } catch (\Throwable) {
            return PHP_INT_MAX;
        }
    }
}
