<?php

namespace App\Services\Prospects;

use Illuminate\Support\Str;

/**
 * Stable public-listing identity for competitor intelligence.
 *
 * A listing can be observed with a Google place ID on one sampled point and a
 * CID on another. Stable identifiers are strong identity evidence. Name,
 * address, domain and proximity are supporting signals and must never
 * silently collapse two listings that already carry different stable
 * identifiers.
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

        $name = self::normalize((string) ($row['name'] ?? ''));
        $address = self::normalize((string) ($row['address'] ?? ''));

        if ($name === '' && $address === '') {
            return 'u:'.hash('sha256', (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return 'n:'.$name.'|'.$address;
    }

    /**
     * Merge rows that describe the same public listing.
     *
     * Strong evidence (place ID, CID) is merged transitively first. Weaker
     * evidence (name plus address, domain plus address, or a unique name) may
     * merge only when it does not join two groups that already contain
     * conflicting stable identifiers. Conflicts are preserved as separate,
     * unresolved rows.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    public static function deduplicate(array $rows): array
    {
        $keys = array_keys($rows);
        $parents = array_combine($keys, $keys);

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

        $placeGroups = [];
        $cidGroups = [];
        $nameAddressGroups = [];
        $domainAddressGroups = [];
        $nameOnly = [];
        $weakEdges = [];

        foreach ($rows as $key => $row) {
            $placeId = self::stableIdentifier($row['place_id'] ?? null);
            $cid = self::stableIdentifier($row['cid'] ?? null);
            $name = self::normalize((string) ($row['name'] ?? ''));
            $address = self::normalize((string) ($row['address'] ?? ''));
            $domain = self::websiteDomain((string) ($row['website'] ?? ''))
                ?? (filled($row['domain'] ?? null) ? self::websiteDomain((string) $row['domain']) : null);

            if ($placeId !== null) {
                if (isset($placeGroups[$placeId])) {
                    $union($key, $placeGroups[$placeId]);
                }
                $placeGroups[$placeId] = $key;
            }

            if ($cid !== null) {
                if (isset($cidGroups[$cid])) {
                    $union($key, $cidGroups[$cid]);
                }
                $cidGroups[$cid] = $key;
            }

            if ($name !== '' && $address !== '') {
                $nameAddress = $name.'|'.$address;
                if (isset($nameAddressGroups[$nameAddress])) {
                    $weakEdges[] = [$key, $nameAddressGroups[$nameAddress]];
                }
                $nameAddressGroups[$nameAddress] = $key;
            } elseif ($name !== '') {
                $nameOnly[$name][] = $key;
            }

            if ($domain !== null && $address !== '') {
                $domainAddress = $domain.'|'.$address;
                if (isset($domainAddressGroups[$domainAddress])) {
                    $weakEdges[] = [$key, $domainAddressGroups[$domainAddress]];
                }
                $domainAddressGroups[$domainAddress] = $key;
            }
        }

        // Name-only observations merge with a same-name row only when that
        // name maps to exactly one address in the collected evidence, and the
        // merge must still respect stable-identifier conflicts.
        $addressesByName = [];
        foreach ($nameAddressGroups as $nameAddress => $key) {
            $name = Str::before($nameAddress, '|');
            $addressesByName[$name][Str::after($nameAddress, '|')] = $key;
        }

        foreach ($nameOnly as $name => $keys) {
            $addressKeys = array_values($addressesByName[$name] ?? []);
            if (count($addressKeys) !== 1) {
                continue;
            }

            foreach ($keys as $key) {
                $weakEdges[] = [$key, $addressKeys[0]];
            }
        }

        foreach ($weakEdges as [$a, $b]) {
            if ($a === $b) {
                continue;
            }

            if (! self::wouldConflict($rows, $a, $b, $find)) {
                $union($a, $b);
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
            $merged[$root] = self::mergeRows($base, $row);
        }

        return $merged;
    }

    /**
     * Two weak-evidence candidates must not be merged when their current
     * groups already carry different, non-null stable identifiers.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @param  callable(string): string  $find
     */
    private static function wouldConflict(array $rows, string $a, string $b, callable $find): bool
    {
        $rootA = $find($a);
        $rootB = $find($b);

        if ($rootA === $rootB) {
            return false;
        }

        $stable = fn (string $root): array => collect($rows)
            ->filter(fn (array $row, string $key): bool => $find($key) === $root)
            ->flatMap(fn (array $row): array => array_values(array_filter([
                self::stableIdentifier($row['place_id'] ?? null),
                self::stableIdentifier($row['cid'] ?? null),
            ])))
            ->unique()
            ->values()
            ->all();

        $stableA = $stable($rootA);
        $stableB = $stable($rootB);

        return $stableA !== []
            && $stableB !== []
            && array_intersect($stableA, $stableB) === [];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private static function mergeRows(array $base, array $incoming): array
    {
        return [
            ...$base,
            'name' => (string) ($base['name'] ?? $incoming['name'] ?? ''),
            'address' => filled($base['address'] ?? null) ? $base['address'] : ($incoming['address'] ?? ''),
            'place_id' => $base['place_id'] ?? $incoming['place_id'] ?? null,
            'cid' => $base['cid'] ?? $incoming['cid'] ?? null,
            'category' => (string) ($base['category'] ?? $incoming['category'] ?? ''),
            'rating' => $base['rating'] ?? $incoming['rating'] ?? null,
            'review_count' => $base['review_count'] ?? $incoming['review_count'] ?? null,
            'website' => filled($base['website'] ?? null) ? $base['website'] : ($incoming['website'] ?? null),
            'domain' => filled($base['domain'] ?? null) ? $base['domain'] : ($incoming['domain'] ?? null),
            'latitude' => $base['latitude'] ?? $incoming['latitude'] ?? null,
            'longitude' => $base['longitude'] ?? $incoming['longitude'] ?? null,
            'top_three_cells' => (int) ($base['top_three_cells'] ?? 0) + (int) ($incoming['top_three_cells'] ?? 0),
            'top_ten_cells' => (int) ($base['top_ten_cells'] ?? 0) + (int) ($incoming['top_ten_cells'] ?? 0),
            'keywords' => array_values(array_unique([...($base['keywords'] ?? []), ...($incoming['keywords'] ?? [])])),
            'observation_keys' => array_values(array_unique([...($base['observation_keys'] ?? []), ...($incoming['observation_keys'] ?? [])])),
            'relationship' => ($base['relationship'] ?? null) === 'branch' || ($incoming['relationship'] ?? null) === 'branch'
                ? 'branch'
                : ($base['relationship'] ?? $incoming['relationship'] ?? null),
            'distance_meters' => $base['distance_meters'] ?? $incoming['distance_meters'] ?? null,
        ];
    }

    private static function stableIdentifier(mixed $identifier): ?string
    {
        return filled($identifier) ? trim((string) $identifier) : null;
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
