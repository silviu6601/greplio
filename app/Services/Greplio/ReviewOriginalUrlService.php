<?php

namespace App\Services\Greplio;

use App\Models\ExternalLocationIdentity;
use App\Models\Review;

class ReviewOriginalUrlService
{
    /**
     * @var array<int, string>
     */
    private const ALLOWED_HOSTS = [
        'google.com',
        'www.google.com',
        'maps.google.com',
        'g.page',
        'search.google.com',
        'business.google.com',
    ];

    public function safeUrlForReview(Review $review): ?string
    {
        $review->loadMissing(['location', 'externalLocationIdentity']);

        $reviewUrl = $this->safeUrl($review->review_url);

        if ($reviewUrl !== null) {
            return $reviewUrl;
        }

        $locationUrl = $this->safeUrl($review->location?->google_maps_url);

        if ($locationUrl !== null) {
            return $locationUrl;
        }

        $identity = $review->externalLocationIdentity;

        if ($identity === null && $review->location !== null) {
            $identity = ExternalLocationIdentity::query()
                ->where('tenant_id', $review->tenant_id)
                ->where('location_id', $review->location_id)
                ->where('provider_slug', 'google')
                ->orderByRaw('CASE WHEN cid IS NOT NULL THEN 0 WHEN place_id IS NOT NULL THEN 1 ELSE 2 END')
                ->latest('id')
                ->first();
        }

        $identityUrl = $this->safeUrl($identity?->maps_url);

        if ($identityUrl !== null) {
            return $identityUrl;
        }

        $cid = $this->numericCid($identity?->cid ?? data_get($identity?->metadata, 'cid'));

        if ($cid !== null) {
            return 'https://www.google.com/maps?cid='.$cid;
        }

        return null;
    }

    public function hasSafeUrl(Review $review): bool
    {
        return $this->safeUrlForReview($review) !== null;
    }

    private function safeUrl(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        $url = trim((string) $url);
        $parts = parse_url($url);

        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || ! in_array($host, self::ALLOWED_HOSTS, true)) {
            return null;
        }

        return $url;
    }

    private function numericCid(mixed $cid): ?string
    {
        $cid = trim((string) $cid);

        return preg_match('/^[1-9][0-9]{9,24}$/', $cid) === 1 ? $cid : null;
    }
}
