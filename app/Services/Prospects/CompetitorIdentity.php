<?php

namespace App\Services\Prospects;

use Illuminate\Support\Str;

/**
 * Stable public-listing identity for competitor intelligence.
 *
 * A listing can be observed with a Google place ID on one sampled point and a
 * CID on another. The strongest available identifier wins, and rows that share
 * an identifier are merged transitively. Name-and-address matching is used
 * only when neither stable identifier is present, and a name-only observation
 * is merged only when it cannot be confused with several same-name branches.
 */
class CompetitorIdentity
{
    /**
     * @param  array<string, mixed>  $row
     */
    public static function key(array $row): string
    {
        if (filled($row['place_id'] ?? null)) {
            return 'p:'.$row['place_id'];
        }

        if (filled($row['cid'] ?? null)) {
            return 'c:'.$row['cid'];
        }

        return 'n:'.self::normalize((string) ($row['name'] ?? '')).'|'.self::normalize((string) ($row['address'] ?? ''));
    }

    /**
     * Merge rows that describe the same public listing.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function deduplicate(array $rows): array
    {
        $parents = array_keys($rows);
        $parents = array_combine($parents, $parents);

        $find = function (string $key) use (&$parents): string {
            while (($parents[$key] ?? $key) !== $key) {
                $parents[$key] = $parents[$parents[$key] ?? $key] ?? $key;
                $key = $parents[$key] ?? $key;
            }

            return $key;
        };
        $union = function (string $a, string $b) use (&$parents, $find): void {
            $rootA = $find($a);
            $rootB = $find($b);

            if ($rootA !== $rootB) {
                $parents[$rootB] = $rootA;
            }
        };

        $byPlace = [];
        $byCid = [];
        $byNameAndAddress = [];
        $byDomainAndAddress = [];
        $byNameOnly = [];

        foreach ($rows as $key => $row) {
            $placeId = filled($row['place_id'] ?? null) ? (string) $row['place_id'] : null;
            $cid = filled($row['cid'] ?? null) ? (string) $row['cid'] : null;
            $name = self::normalize((string) ($row['name'] ?? ''));
            $address = self::normalize((string) ($row['address'] ?? ''));

            if ($placeId !== null) {
                if (isset($byPlace[$placeId])) {
                    $union($key, $byPlace[$placeId]);
                }
                $byPlace[$placeId] = $key;
            }

            if ($cid !== null) {
                if (isset($byCid[$cid])) {
                    $union($key, $byCid[$cid]);
                }
                $byCid[$cid] = $key;
            }

            if ($name !== '' && $address !== '') {
                $nameAddress = $name.'|'.$address;

                if (isset($byNameAndAddress[$nameAddress])) {
                    $union($key, $byNameAndAddress[$nameAddress]);
                }
                $byNameAndAddress[$nameAddress] = $key;
            } elseif ($name !== '') {
                $byNameOnly[$name][] = $key;
            }

            $domain = self::websiteDomain((string) ($row['website'] ?? ''))
                ?? (filled($row['domain'] ?? null) ? self::websiteDomain((string) $row['domain']) : null);

            if ($domain !== null && $address !== '') {
                $domainAddress = $domain.'|'.$address;

                if (isset($byDomainAndAddress[$domainAddress])) {
                    $union($key, $byDomainAndAddress[$domainAddress]);
                }
                $byDomainAndAddress[$domainAddress] = $key;
            }
        }

        // Name-only observations are weak evidence. They merge with a
        // same-name row only when that name maps to exactly one address in the
        // collected evidence, otherwise they remain separate and uncertain.
        $addressesByName = [];

        foreach ($byNameAndAddress as $nameAddress => $key) {
            $name = Str::before($nameAddress, '|');
            $addressesByName[$name][Str::after($nameAddress, '|')] = $key;
        }

        foreach ($byNameOnly as $name => $keys) {
            $addressKeys = array_values($addressesByName[$name] ?? []);

            if (count($addressKeys) !== 1) {
                continue;
            }

            foreach ($keys as $key) {
                $union($key, $addressKeys[0]);
            }
        }

        $merged = [];

        foreach ($rows as $key => $row) {
            $root = $find($key);

            if (! isset($merged[$root])) {
                $merged[$root] = $row;

                continue;
            }

            $base = $merged[$root];
            $merged[$root] = [
                ...$base,
                'name' => (string) ($base['name'] ?? $row['name'] ?? ''),
                'address' => filled($base['address'] ?? null) ? $base['address'] : ($row['address'] ?? ''),
                'place_id' => $base['place_id'] ?? $row['place_id'] ?? null,
                'cid' => $base['cid'] ?? $row['cid'] ?? null,
                'category' => (string) ($base['category'] ?? $row['category'] ?? ''),
                'rating' => $base['rating'] ?? $row['rating'] ?? null,
                'review_count' => $base['review_count'] ?? $row['review_count'] ?? null,
                'website' => filled($base['website'] ?? null) ? $base['website'] : ($row['website'] ?? null),
                'domain' => filled($base['domain'] ?? null) ? $base['domain'] : ($row['domain'] ?? null),
                'latitude' => $base['latitude'] ?? $row['latitude'] ?? null,
                'longitude' => $base['longitude'] ?? $row['longitude'] ?? null,
                'top_three_cells' => (int) ($base['top_three_cells'] ?? 0) + (int) ($row['top_three_cells'] ?? 0),
                'top_ten_cells' => (int) ($base['top_ten_cells'] ?? 0) + (int) ($row['top_ten_cells'] ?? 0),
                'keywords' => array_values(array_unique([...($base['keywords'] ?? []), ...($row['keywords'] ?? [])])),
                'relationship' => ($base['relationship'] ?? null) === 'branch' || ($row['relationship'] ?? null) === 'branch'
                    ? 'branch'
                    : ($base['relationship'] ?? $row['relationship'] ?? null),
                'distance_meters' => $base['distance_meters'] ?? $row['distance_meters'] ?? null,
            ];
        }

        return $merged;
    }

    /**
     * Normalize a business website to a comparable host with no scheme, path,
     * www prefix, port, trailing slash or query string.
     */
    public static function websiteDomain(string $website): ?string
    {
        $website = trim((string) $website);

        if ($website === '') {
            return null;
        }

        if (! str_contains($website, '://')) {
            $website = 'https://'.$website;
        }

        $host = (string) parse_url($website, PHP_URL_HOST);
        $host = mb_strtolower(trim($host));
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $host = rtrim($host, '.');

        return $host === '' ? null : $host;
    }

    public static function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^\pL\pN]+/u', ' ', Str::ascii($value)) ?? ''));
    }
}
