<?php

namespace App\Services\Prospects;

use App\Services\DataForSeo\DataForSeoClient;
use App\Services\DataForSeo\PurchaseLedger;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Facades\Cache;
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
    /**
     * What is measured: the business's rank_group among ordinary (maps_search)
     * results of one desktop Google Maps search per coordinate. Version 2
     * leaves paid placements out of the competitor counts; they are numbered
     * in their own rank_group sequence, so positions are not affected.
     */
    public const MEASUREMENT_VERSION = 2;

    /** Request and counting settings that are not varied but decide the result. */
    public const REQUEST_RULES = [
        'search_this_area' => true,
        'search_places' => true,
        'results' => 'organic only',
        'rank_field' => 'rank_group',
        'identity_match' => 'place_id, then cid, then exact name and address',
    ];

    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly ProspectBudgetService $budgets,
        private readonly MeasurementPreflight $preflight,
    ) {}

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
        bool $internalValidation = false,
        ?string $reference = null,
        ?int $gridColumns = null,
        ?int $gridRows = null,
        ?string $country = null,
    ): array {
        $radiusMeters = max(250, min((int) config('services.prospect_intelligence.geo_scan_max_radius_meters', 5000), $radiusMeters));
        $perRing = max(1, min((int) config('services.prospect_intelligence.geo_scan_max_per_ring', 8), $perRing));
        $rings = max(1, min((int) config('services.prospect_intelligence.geo_scan_max_rings', 3), $rings));
        $depth = max(10, min((int) config('services.prospect_intelligence.geo_scan_max_depth', 20), $depth));
        // Omitted dimensions use the canonical audit grid; explicit zero keeps lightweight radial sampling.
        $defaultGridSize = max(1, min(21, (int) config('services.prospect_intelligence.geo_scan_grid_size', 10)));
        $gridColumns = $gridColumns === null ? $defaultGridSize : max(0, min(21, $gridColumns));
        $gridRows = $gridRows === null ? $defaultGridSize : max(0, min(21, $gridRows));
        $points = $gridColumns > 0 && $gridRows > 0
            ? $this->rectangularGrid($center, $radiusMeters, $gridColumns, $gridRows)
            : $this->grid($center, $radiusMeters, $rings, $perRing);

        if (count($points) > (int) config('services.prospect_intelligence.geo_scan_max_points', 100)) {
            throw new ProspectIntelligenceException('geo_scan_too_large', 'The requested geographic scan exceeds the maximum point budget.');
        }

        // Nothing is reserved or bought unless the whole configuration agrees.
        $configuration = $this->preflight->assert(
            $business,
            $country,
            $language,
            $keyword,
            $center,
            $radiusMeters,
            count($points),
            $depth,
            $gridColumns,
            $gridRows,
        );
        $cacheKey = 'prospect:geo-scan:'.$configuration['fingerprint'];
        $ttl = (int) config('services.prospect_intelligence.geo_scan_cache_ttl_seconds', 86400);
        $lock = Cache::lock($cacheKey.':lock', 600);

        if (! $lock->get()) {
            throw new ProspectIntelligenceException('geo_scan_in_progress', 'This exact scan is already running.');
        }

        try {
            if ($ttl > 0 && is_array($cached = Cache::get($cacheKey))) {
                return [...$cached, 'cost_usd' => 0.0, 'reused_from_cache' => true];
            }

            $result = $this->purchase($keyword, $locationName, $business, $language, $points, $radiusMeters, $perRing, $rings, $depth, $gridColumns, $gridRows, $internalValidation, $reference);
            $result['configuration'] = $configuration;

            // A scan with failed points may be bought again; a complete one may not.
            if ($ttl > 0 && ! collect($result['points'])->contains('status', 'provider_failure')) {
                Cache::put($cacheKey, $result, $ttl);
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<int, array{lat: float, lng: float}>  $points
     * @return array<string, mixed>
     */
    private function purchase(
        string $keyword,
        string $locationName,
        array $business,
        string $language,
        array $points,
        int $radiusMeters,
        int $perRing,
        int $rings,
        int $depth,
        int $gridColumns,
        int $gridRows,
        bool $internalValidation,
        ?string $reference,
    ): array {
        $estimate = (float) config('services.prospect_intelligence.estimated_geo_scan_cost_usd', 0.0134);
        $reservation = (string) ($reference ?? 'geo-scan:'.hash('sha256', $keyword.'|'.$locationName.'|'.count($points)));
        $this->budgets->reserve($estimate * count($points), $reservation, 'geo_scan', $internalValidation);
        $actualCost = 0.0;
        $observations = [];
        $competitorCells = [];
        $sample = [];

        try {
            $searches = array_map(
                fn (array $point): array => [
                    'keyword' => $keyword,
                    'location_name' => $locationName,
                    'language' => $language,
                    'depth' => $depth,
                    'coordinates' => [(float) $point['lat'], (float) $point['lng']],
                ],
                $points,
            );
            $responses = $this->client->googleMapsLiveAdvancedBatch(
                $searches,
                (int) config('services.prospect_intelligence.geo_scan_concurrency', 6),
            );

            foreach ($points as $index => $point) {
                $response = $responses[$index] ?? ['items' => [], 'cost_usd' => 0.0, 'error' => 'provider_failure'];

                if (filled($response['error'] ?? null)) {
                    $observations[] = [
                        'lat' => $point['lat'],
                        'lng' => $point['lng'],
                        'row' => $point['row'] ?? null,
                        'column' => $point['column'] ?? null,
                        'query' => $keyword,
                        'position' => null,
                        'status' => 'provider_failure',
                        'error' => mb_substr((string) $response['error'], 0, 300),
                    ];

                    continue;
                }

                $position = null;
                $cost = is_numeric($response['cost_usd'] ?? null) ? (float) $response['cost_usd'] : 0.0;
                $flattened = $this->flattenProviderItems((array) ($response['items'] ?? []));

                foreach ($flattened as $item) {
                    $rank = $item['rank_group'] ?? $item['rank_absolute'] ?? null;

                    if (! is_numeric($rank) || (int) $rank > 10 || $this->matches($business, $item)) {
                        continue;
                    }

                    $key = CompetitorIdentity::key([
                        'name' => (string) ($item['title'] ?? ''),
                        'place_id' => $item['place_id'] ?? null,
                        'cid' => $item['cid'] ?? null,
                        'address' => (string) ($item['address'] ?? ''),
                    ]);
                    $competitorCells[$key] ??= [
                        'name' => (string) ($item['title'] ?? ''),
                        'place_id' => $item['place_id'] ?? null,
                        'cid' => $item['cid'] ?? null,
                        'address' => (string) ($item['address'] ?? ''),
                        'website' => (string) ($item['url'] ?? ''),
                        'domain' => (string) ($item['domain'] ?? ''),
                        'latitude' => is_numeric($item['latitude'] ?? null) ? (float) $item['latitude'] : null,
                        'longitude' => is_numeric($item['longitude'] ?? null) ? (float) $item['longitude'] : null,
                        'category' => (string) ($item['category'] ?? ''),
                        'additional_categories' => array_values(array_filter(array_map('strval', (array) ($item['additional_categories'] ?? [])))),
                        'category_ids' => array_values(array_filter(array_map('strval', (array) ($item['category_ids'] ?? [])))),
                        'rating' => is_numeric(data_get($item, 'rating.value')) ? (float) data_get($item, 'rating.value') : null,
                        'review_count' => is_numeric(data_get($item, 'rating.votes_count')) ? (int) data_get($item, 'rating.votes_count') : null,
                        'top_three_cells' => 0,
                        'top_ten_cells' => 0,
                    ];
                    $competitorCells[$key]['top_ten_cells']++;
                    $competitorCells[$key]['top_three_cells'] += (int) $rank <= 3 ? 1 : 0;
                }

                foreach ($flattened as $item) {
                    if ($this->matches($business, $item)) {
                        $position = is_numeric($item['rank_group'] ?? null)
                            ? (int) $item['rank_group']
                            : (is_numeric($item['rank_absolute'] ?? null) ? (int) $item['rank_absolute'] : null);

                        break;
                    }
                }

                $observations[] = [
                    'lat' => $point['lat'],
                    'lng' => $point['lng'],
                    'row' => $point['row'] ?? null,
                    'column' => $point['column'] ?? null,
                    'query' => $keyword,
                    'position' => $position,
                    'status' => 'observed',
                ];
                $actualCost += $cost;

                if ($index === 0) {
                    $sample = array_map(fn (array $item): array => [
                        'position' => $item['rank_group'] ?? $item['rank_absolute'] ?? null,
                        'name' => (string) ($item['title'] ?? ''),
                        'category' => (string) ($item['category'] ?? ''),
                        'is_this_business' => $this->matches($business, $item),
                    ], array_slice($flattened, 0, 10));
                }
            }

            // A scan answered wholly from retained results cost nothing.
            $reused = collect($responses)->where('reused', true);
            $this->budgets->settle($reservation, $actualCost > 0 || $reused->count() === count($points) ? $actualCost : null);
        } catch (Throwable $exception) {
            $unsent = $exception instanceof ProfileOptimizationException && in_array($exception->category, PurchaseLedger::NOT_SENT, true);
            $this->budgets->settle($reservation, $unsent ? 0.0 : null);

            throw $exception;
        }

        return [
            'keyword' => $keyword,
            'language_code' => $language,
            // Reused results keep the date they were measured.
            'observed_at' => $reused->min('fetched_at') ?? now()->toIso8601String(),
            'reused_points' => $reused->count(),
            'radius_meters' => $radiusMeters,
            'grid' => [
                'columns' => $gridColumns > 0 ? $gridColumns : null,
                'rows' => $gridRows > 0 ? $gridRows : null,
                'ring_points_per_ring' => $gridColumns > 0 && $gridRows > 0 ? null : $perRing,
                'rings' => $gridColumns > 0 && $gridRows > 0 ? null : $rings,
            ],
            'scope' => 'Bounded DataForSEO Maps coordinate scan; sampled observations, not a universal ranking.',
            // What was actually sent, so a measurement can be compared only with a like one.
            'request' => [
                'endpoint' => 'serp/google/maps/live/advanced',
                'keyword' => $keyword,
                'language_code' => $language,
                'location' => 'one coordinate per grid point',
                'centre' => ['lat' => round((float) collect($points)->avg('lat'), 6), 'lng' => round((float) collect($points)->avg('lng'), 6)],
                'map_zoom' => DataForSeoClient::mapZoom(),
                'measurement_version' => self::MEASUREMENT_VERSION,
                // Provider defaults that are not overridden.
                ...self::REQUEST_RULES,
                'points' => count($points),
                'radius_meters' => $radiusMeters,
                'depth' => $depth,
                'device' => 'desktop',
                'os' => 'windows',
            ],
            'first_point_results' => $sample,
            'points' => $observations,
            'competitors' => collect(CompetitorIdentity::deduplicate($competitorCells))
                ->sortByDesc(fn (array $competitor): int => $competitor['top_three_cells'] * 100 + $competitor['top_ten_cells'])
                ->take(20)
                ->values()
                ->all(),
            'cost_usd' => round($actualCost, 6),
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
     * A rectangular coordinate grid centred on the business. The first row is
     * the most northerly latitude and the first column is the most westerly
     * longitude, producing a stable, readable heatmap.
     *
     * @param  array{0: float, 1: float}  $center
     * @return array<int, array{lat: float, lng: float}>
     */
    private function rectangularGrid(array $center, int $radiusMeters, int $columns, int $rows): array
    {
        $latRad = deg2rad($center[0]);
        $halfLat = $radiusMeters / 111320;
        $halfLng = $radiusMeters / (111320 * max(0.001, cos($latRad)));
        $points = [];

        for ($row = 0; $row < $rows; $row++) {
            $rowRatio = $rows === 1 ? 0.0 : $row / ($rows - 1);
            $lat = $center[0] + $halfLat - (2 * $halfLat * $rowRatio);

            for ($column = 0; $column < $columns; $column++) {
                $columnRatio = $columns === 1 ? 0.0 : $column / ($columns - 1);
                $lng = $center[1] - $halfLng + (2 * $halfLng * $columnRatio);
                $points[] = [
                    'lat' => round($lat, 6),
                    'lng' => round($lng, 6),
                    'row' => $row,
                    'column' => $column,
                ];
            }
        }

        return $points;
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

        if ($businessCid !== null && $itemCid !== null) {
            return hash_equals($businessCid, $itemCid);
        }
        if ($businessPlaceId !== null && $itemPlaceId !== null) {
            return hash_equals($businessPlaceId, $itemPlaceId);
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
            // Paid placements are ranked separately and are not a position.
            ->reject(fn (mixed $item): bool => ($item['type'] ?? null) === 'maps_paid_item')
            ->values()
            ->all();
    }
}
