<?php

namespace App\Services\Prospects;

use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Str;
use Throwable;

/**
 * Bounded, coordinate-level Google Maps ranking scan.
 *
 * This samples a small grid of coordinates around a verified business and
 * records where the target listing was observed for one commercial query at
 * each point. Observations are sampled and never presented as a universal
 * ranking or fabricated market coverage.
 */
class GeographicRankingScanService
{
    public function __construct(private readonly DataForSeoClient $client) {}

    /**
     * @param  array{0: float, 1: float}  $center
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    public function scan(
        string $keyword,
        string $locationName,
        array $center,
        array $business,
        string $language = 'en',
        int $radiusMeters = 1500,
        int $perRing = 4,
        int $rings = 1,
        int $depth = 20,
    ): array {
        $points = $this->grid($center, $radiusMeters, $rings, $perRing);
        $observations = [];

        foreach ($points as $point) {
            $observations[] = $this->observe(
                $keyword,
                $locationName,
                $language,
                $depth,
                $point,
                $business,
            );
        }

        return [
            'keyword' => $keyword,
            'language_code' => $language,
            'observed_at' => now()->toIso8601String(),
            'radius_meters' => $radiusMeters,
            'scope' => 'Bounded DataForSEO Maps coordinate scan; sampled observations, not a universal ranking.',
            'points' => $observations,
        ];
    }

    /**
     * @param  array{0: float, 1: float}  $center
     * @return array<int, array{lat: float, lng: float}>
     */
    private function grid(array $center, int $radiusMeters, int $rings, int $perRing): array
    {
        $points = [['lat' => $center[0], 'lng' => $center[1]]];
        $latRad = deg2rad($center[0]);

        for ($ring = 1; $ring <= $rings; $ring++) {
            $distance = $radiusMeters * ($ring / max(1, $rings));

            for ($index = 0; $index < $perRing; $index++) {
                $angle = (2 * M_PI * $index) / $perRing;
                $deltaLat = (cos($angle) * $distance) / 111320;
                $deltaLng = (sin($angle) * $distance) / (111320 * max(0.001, cos($latRad)));
                $points[] = [
                    'lat' => round($center[0] + $deltaLat, 6),
                    'lng' => round($center[1] + $deltaLng, 6),
                ];
            }
        }

        return $points;
    }

    /**
     * @param  array{lat: float, lng: float}  $point
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function observe(
        string $keyword,
        string $locationName,
        string $language,
        int $depth,
        array $point,
        array $business,
    ): array {
        try {
            $response = $this->client->googleMapsLiveAdvanced(
                $keyword,
                $locationName,
                $language,
                $depth,
                [$point['lat'], $point['lng']],
            );
            $items = $this->flattenProviderItems($response['items']);
            $position = null;

            foreach ($items as $index => $item) {
                if ($this->matches($business, $item)) {
                    $position = (int) ($item['rank_group'] ?? $item['rank_absolute'] ?? $index + 1);
                    break;
                }
            }

            return [
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'query' => $keyword,
                'position' => $position,
                'status' => 'observed',
            ];
        } catch (Throwable $exception) {
            return [
                'lat' => $point['lat'],
                'lng' => $point['lng'],
                'query' => $keyword,
                'position' => null,
                'status' => 'provider_failure',
                'error' => mb_substr($exception->getMessage(), 0, 300),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $item
     */
    private function matches(array $business, array $item): bool
    {
        $businessPlaceId = filled($business['place_id'] ?? null) ? (string) $business['place_id'] : null;
        $businessCid = filled($business['cid'] ?? null) ? (string) $business['cid'] : null;
        $itemPlaceId = filled($item['place_id'] ?? null) ? (string) $item['place_id'] : null;
        $itemCid = filled($item['cid'] ?? null) ? (string) $item['cid'] : null;

        if ($businessPlaceId !== null && $itemPlaceId !== null) {
            return hash_equals($businessPlaceId, $itemPlaceId);
        }

        if ($businessCid !== null && $itemCid !== null) {
            return hash_equals($businessCid, $itemCid);
        }

        return $this->normalize((string) ($business['business_name'] ?? '')) === $this->normalize((string) ($item['title'] ?? ''))
            && $this->normalize((string) ($business['address'] ?? '')) === $this->normalize((string) ($item['address'] ?? ''));
    }

    private function normalize(string $value): string
    {
        return mb_strtolower((string) Str::ascii(trim($value)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function flattenProviderItems(array $items): array
    {
        return collect($items)
            ->flatMap(fn (array $item): array => (array) ($item['items'] ?? []))
            ->values()
            ->all();
    }
}
