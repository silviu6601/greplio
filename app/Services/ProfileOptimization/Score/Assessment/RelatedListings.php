<?php

namespace App\Services\ProfileOptimization\Score\Assessment;

/**
 * Listings that share the business's website or street address are not competitors. They are
 * reported separately and ownership is never assumed.
 */
class RelatedListings
{
    /** Domains many unrelated businesses share. */
    private const SHARED = ['facebook.com', 'instagram.com', 'square.site', 'yelp.com', 'google.com', 'business.site', 'linktr.ee', 'wixsite.com'];

    /** Words that say what or where a business is, not which business it is. */
    private const GENERIC = ['the', 'and', 'hotel', 'dental', 'dentist', 'restaurant', 'store', 'shop', 'center', 'centre', 'plumbing', 'plumber', 'handyman',
        'services', 'service', 'group', 'company', 'downtown', 'midtown', 'east', 'west', 'north', 'south', 'park', 'loop', 'river', 'city', 'chicago', 'austin', 'york'];

    /** Categories that name the same work in other words. */
    private const SAME_WORK = ['/\b(auto repair|car repair|mechanic|transmission shop|brake shop)\b/i', '/\b(florist|flower)\b/i', '/\b(barbecue|bbq)\b/i', '/\b(bakery|bake shop)\b/i'];

    /**
     * A shared street address alone is not enough: medical and office buildings hold unrelated businesses.
     *
     * @param  array{name?: ?string, place_id?: ?string, address?: ?string, website?: ?string}  $target
     * @param  array<int, array<string, mixed>>  $listings
     * @return array{related: array<int, array<string, mixed>>, others: array<int, array<string, mixed>>}
     */
    public function split(array $target, array $listings): array
    {
        $related = $others = [];
        $street = $this->street($target['address'] ?? null);
        $domain = $this->domain($target['website'] ?? null);
        foreach ($listings as $listing) {
            if (($listing['place_id'] ?? null) !== null && ($listing['place_id'] ?? null) === ($target['place_id'] ?? null)) {
                continue;
            }
            $website = $domain !== '' && $this->domain($listing['website'] ?? $listing['domain'] ?? null) === $domain;
            $here = $street !== '' && $this->street($listing['address'] ?? null) === $street
                && array_intersect($this->words($target['name'] ?? null), $this->words($listing['name'] ?? null)) !== [];
            $shares = $here ? 'address' : ($website ? 'website' : null);
            $shares === null ? $others[] = $listing : $related[] = [...$listing, 'shares' => $shares, ...($here && $website ? ['same_website' => true] : [])];
        }

        return compact('related', 'others');
    }

    /**
     * A direct competitor does the same kind of work. A bar with a rooftop appears in a hotel's
     * search results without competing for its rooms.
     *
     * @param  array<int, string>  $categories  the business's primary and additional categories
     */
    public function isDirectCompetitor(?string $category, array $categories, ?string $family = null, ?string $ownFamily = null): bool
    {
        if (blank($category)) {
            return false;
        }

        foreach (self::SAME_WORK as $pattern) {
            if (preg_match($pattern, $category) === 1 && preg_grep($pattern, $categories) !== []) {
                return true;
            }
        }

        return in_array(mb_strtolower($category), array_map(mb_strtolower(...), $categories), true)
            || (in_array($ownFamily, ['dental_health', 'veterinary', 'hotel'], true) && $family === $ownFamily);
    }

    /** @return array<int, string> */
    private function words(?string $name): array
    {
        return array_values(array_diff(preg_split('/\W+/u', mb_strtolower((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [], self::GENERIC));
    }

    private function street(?string $address): string
    {
        $first = mb_strtolower(explode(',', (string) $address)[0]);

        return preg_match('/^\s*\d/', $first) === 1 ? (string) preg_replace('/\b(suite|ste|apt|unit|floor|fl)\b.*$|#.*$|\W/', '', $first) : '';
    }

    private function domain(?string $url): string
    {
        $host = mb_strtolower((string) preg_replace('#^https?://#i', '', trim((string) $url)));
        $host = (string) preg_replace(['/^www\./', '#[/?].*$#'], '', $host);

        return in_array($host, self::SHARED, true) ? '' : $host;
    }
}
