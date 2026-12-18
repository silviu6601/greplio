<?php

namespace App\Services\Prospects;

use App\Services\DataForSeo\DataForSeoClient;

/**
 * Deterministic check that runs before any paid geographic measurement. A scan
 * bought with the wrong country or language cannot be corrected afterwards, so
 * nothing is purchased unless identity, market, language, query, area and device
 * agree with each other.
 */
class MeasurementPreflight
{
    /**
     * Supported markets: the languages customers search in, and coarse
     * [south, north, west, east] boxes used only to contradict a wrong country.
     *
     * @var array<string, array{name: string, languages: array<int, string>, boxes: array<int, array{float, float, float, float}>}>
     */
    private const MARKETS = [
        'US' => ['name' => 'United States', 'languages' => ['en', 'es'], 'boxes' => [[24.4, 49.5, -125.0, -66.9], [51.0, 71.6, -179.9, -129.9], [18.8, 22.4, -160.5, -154.6]]],
        'RO' => ['name' => 'Romania', 'languages' => ['ro'], 'boxes' => [[43.6, 48.3, 20.2, 29.8]]],
        'GB' => ['name' => 'United Kingdom', 'languages' => ['en'], 'boxes' => [[49.8, 60.9, -8.7, 1.8]]],
        'ES' => ['name' => 'Spain', 'languages' => ['es'], 'boxes' => [[27.6, 43.8, -18.2, 4.4]]],
        'DE' => ['name' => 'Germany', 'languages' => ['de'], 'boxes' => [[47.2, 55.1, 5.8, 15.1]]],
        'FR' => ['name' => 'France', 'languages' => ['fr'], 'boxes' => [[41.3, 51.2, -5.2, 9.6]]],
        'IT' => ['name' => 'Italy', 'languages' => ['it'], 'boxes' => [[35.4, 47.1, 6.6, 18.6]]],
        'PT' => ['name' => 'Portugal', 'languages' => ['pt'], 'boxes' => [[32.4, 42.2, -31.3, -6.1]]],
        'NL' => ['name' => 'Netherlands', 'languages' => ['nl'], 'boxes' => [[50.7, 53.6, 3.3, 7.3]]],
        'PL' => ['name' => 'Poland', 'languages' => ['pl'], 'boxes' => [[49.0, 54.9, 14.1, 24.2]]],
    ];

    public function countryCode(?string $countryNameOrCode): ?string
    {
        $value = mb_strtolower(trim((string) $countryNameOrCode));

        foreach (self::MARKETS as $code => $market) {
            if ($value === mb_strtolower($code) || $value === mb_strtolower($market['name'])) {
                return $code;
            }
        }

        return null;
    }

    public function countryName(string $code): ?string
    {
        return self::MARKETS[strtoupper($code)]['name'] ?? null;
    }

    /**
     * The one supported market whose box contains the point, or null when the
     * point matches none or several.
     */
    public function countryFromCoordinates(?float $latitude, ?float $longitude): ?string
    {
        if ($latitude === null || $longitude === null) {
            return null;
        }

        $matches = array_keys(array_filter(
            self::MARKETS,
            fn (array $market): bool => $this->inside($market['boxes'], $latitude, $longitude),
        ));

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function supportsLanguage(string $countryCode, string $language): bool
    {
        return in_array(mb_strtolower($language), self::MARKETS[strtoupper($countryCode)]['languages'] ?? [], true);
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array{0: float, 1: float}  $center
     * @return array<string, mixed> the frozen measurement configuration
     */
    public function assert(
        array $business,
        ?string $country,
        string $language,
        string $keyword,
        array $center,
        int $radiusMeters,
        int $points,
        int $depth,
        int $gridColumns = 0,
        int $gridRows = 0,
    ): array {
        [$latitude, $longitude] = [(float) $center[0], (float) $center[1]];
        $structured = $this->countryCode($business['country_code'] ?? null);
        $code = $this->countryCode($country) ?? $structured ?? $this->countryFromCoordinates($latitude, $longitude);
        $problems = [];

        if (blank($business['place_id'] ?? null) && blank($business['cid'] ?? null)
            && (blank($business['business_name'] ?? null) || blank($business['address'] ?? null))) {
            $problems[] = 'the exact business identity is missing';
        }

        if ($code === null) {
            $problems[] = 'the country cannot be established';
        } else {
            if ($structured !== null && $structured !== $code) {
                $problems[] = "the listing says {$structured} but the request says {$code}";
            }

            if (! $this->inside(self::MARKETS[$code]['boxes'], $latitude, $longitude)) {
                $problems[] = "the coordinates are not in {$code}";
            }

            if (! $this->supportsLanguage($code, $language)) {
                $problems[] = "the provider language \"{$language}\" does not match the {$code} market";
            }
        }

        if (trim($keyword) === '') {
            $problems[] = 'the search query is empty';
        }

        if ($points < 1 || $radiusMeters < 1) {
            $problems[] = 'the geographic area is empty';
        }

        if ($problems !== []) {
            throw new ProspectIntelligenceException('measurement_preflight_failed', 'Scan not started: '.implode('; ', $problems).'.');
        }

        $configuration = [
            'place_id' => $business['place_id'] ?? null,
            'cid' => $business['cid'] ?? null,
            'country' => $code,
            'language' => mb_strtolower($language),
            'keyword' => trim($keyword),
            'latitude' => round($latitude, 6),
            'longitude' => round($longitude, 6),
            'radius_meters' => $radiusMeters,
            'points' => $points,
            'depth' => $depth,
            'grid_columns' => $gridColumns,
            'grid_rows' => $gridRows,
            'device' => 'desktop',
            'os' => 'windows',
            'map_zoom' => DataForSeoClient::mapZoom(),
            'measurement_version' => GeographicRankingScanService::MEASUREMENT_VERSION,
            // Two measurements are comparable only when their fingerprints match.
            ...GeographicRankingScanService::REQUEST_RULES,
        ];

        return [...$configuration, 'fingerprint' => hash('sha256', (string) json_encode([
            ...$configuration,
            'keyword' => mb_strtolower($configuration['keyword']),
        ], JSON_UNESCAPED_UNICODE))];
    }

    /**
     * @param  array<int, array{float, float, float, float}>  $boxes
     */
    private function inside(array $boxes, float $latitude, float $longitude): bool
    {
        foreach ($boxes as [$south, $north, $west, $east]) {
            if ($latitude >= $south && $latitude <= $north && $longitude >= $west && $longitude <= $east) {
                return true;
            }
        }

        return false;
    }
}
