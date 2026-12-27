<?php

namespace App\Services\DataForSeo;

use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class DataForSeoClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.dataforseo.login'))
            && filled(config('services.dataforseo.password'));
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function businessInfoLive(string $keyword, string $locationName, string $languageCode = 'en'): array
    {
        $payload = [[
            'keyword' => $keyword,
            'location_name' => $this->resolveBusinessLocationName($locationName) ?? $locationName,
            'language_code' => $languageCode,
        ]];

        return $this->post('v3/business_data/google/my_business_info/live', $payload);
    }

    /**
     * @param  array{0: float, 1: float}|null  $coordinates
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function businessListingsSearchLive(
        string $keyword,
        string $locationName,
        string $languageCode = 'en',
        int $limit = 8,
        ?array $coordinates = null,
    ): array {
        $payload = [[
            'keyword' => $keyword,
            'language_code' => $languageCode,
            'limit' => max(1, min(20, $limit)),
        ]];
        $locationCode = $this->resolveLocationCode($locationName);

        if ($coordinates !== null && count($coordinates) === 2) {
            $payload[0]['location_coordinate'] = $this->coordinate($coordinates);
        } elseif ($locationCode !== null) {
            $payload[0]['location_code'] = $locationCode;
        } else {
            throw new ProfileOptimizationException('location_unresolved', 'The public search location could not be resolved.');
        }

        return $this->post('v3/business_data/business_listings/search/live', $payload);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function businessInfoByIdentityLive(
        string $locationName,
        ?string $placeId,
        ?string $cid,
        string $languageCode = 'en',
    ): array {
        if (blank($placeId) && blank($cid)) {
            throw new ProfileOptimizationException('identity_missing', 'An exact public place identifier is required.');
        }

        $payload = [[
            'keyword' => filled($placeId) ? 'place_id:'.$placeId : 'cid:'.$cid,
            'location_name' => $this->resolveBusinessLocationName($locationName) ?? $locationName,
            'language_code' => $languageCode,
        ]];

        return $this->post('v3/business_data/google/my_business_info/live', $payload);
    }

    /**
     * Recent public Google reviews for an exact listing. Reviews are sampled
     * recent activity; the count is not the authoritative total review count.
     *
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function googleReviewsLive(
        string $locationName,
        ?string $placeId,
        ?string $cid,
        string $languageCode = 'en',
        int $depth = 50,
    ): array {
        $keyword = filled($placeId) ? 'place_id:'.$placeId : 'cid:'.(string) $cid;
        $payload = [[
            'keyword' => $keyword,
            'language_code' => $languageCode,
            'depth' => max(10, min(50, $depth)),
            'sort_by' => 'newest',
        ]];
        $locationCode = $this->resolveLocationCode($locationName);

        if ($locationCode !== null) {
            $payload[0]['location_code'] = $locationCode;
        }

        // Review tasks are queued at the provider and can take minutes.
        return $this->task(
            'v3/business_data/google/reviews/task_post',
            'v3/business_data/google/reviews/task_get',
            $payload,
            (int) config('services.prospect_intelligence.review_poll_attempts', 90),
        );
    }

    /**
     * Re-read a finished review task. Reading a result is not billed again.
     *
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float, raw_status: int, task_id: string}
     */
    public function googleReviewsTaskResult(string $taskId): array
    {
        $json = $this->request('get', 'v3/business_data/google/reviews/task_get/'.rawurlencode($taskId));

        return [
            'items' => array_values((array) data_get($json, 'tasks.0.result', [])),
            'cost_usd' => 0.0,
            'raw_status' => 200,
            'task_id' => $taskId,
        ];
    }

    /**
     * Publicly visible Google Business Profile posts for an exact listing.
     * A no-result response does not prove the business never posted.
     *
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function googleMyBusinessUpdatesLive(
        string $locationName,
        ?string $placeId,
        ?string $cid,
        string $languageCode = 'en',
        int $depth = 10,
    ): array {
        $keyword = filled($placeId) ? 'place_id:'.$placeId : 'cid:'.(string) $cid;
        $payload = [[
            'keyword' => $keyword,
            'language_code' => $languageCode,
            'depth' => max(1, min(50, $depth)),
        ]];
        $locationCode = $this->resolveLocationCode($locationName);

        if ($locationCode !== null) {
            $payload[0]['location_code'] = $locationCode;
        }

        return $this->task(
            'v3/business_data/google/my_business_updates/task_post',
            'v3/business_data/google/my_business_updates/task_get',
            $payload,
        );
    }

    /**
     * @param  array{0: float, 1: float}|null  $coordinates
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function googleMapsLiveAdvanced(
        string $keyword,
        string $locationName,
        string $languageCode = 'en',
        int $depth = 20,
        ?array $coordinates = null,
    ): array {
        $payload = [[
            'keyword' => $keyword,
            'language_code' => $languageCode,
            'depth' => max(10, min(100, $depth)),
            'device' => 'desktop',
            'os' => 'windows',
        ]];
        $locationCode = $this->resolveLocationCode($locationName);

        if ($coordinates !== null && count($coordinates) === 2) {
            $payload[0]['location_coordinate'] = $this->coordinate($coordinates);
        } elseif ($locationCode !== null) {
            $payload[0]['location_code'] = $locationCode;
        } else {
            throw new ProfileOptimizationException('location_unresolved', 'The Maps search location could not be resolved.');
        }

        return $this->post('v3/serp/google/maps/live/advanced', $payload);
    }

    /**
     * Run bounded concurrent Google Maps coordinate observations. Each element
     * describes one Maps query; the pool preserves input order and is capped by
     * the configured concurrency to avoid provider rate limits.
     *
     * @param  array<int, array{keyword: string, location_name: string, language: string, depth: int, coordinates: array{0: float, 1: float}}>  $searches
     * @return array<int, array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int, error: string|null}>
     */
    public function googleMapsLiveAdvancedBatch(array $searches, int $concurrency = 6): array
    {
        $this->assertSpendingAllowed();

        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException('provider_not_configured', 'Public business observation is not configured.');
        }

        $concurrency = max(1, min(10, $concurrency));
        $results = array_fill(0, count($searches), [
            'items' => [],
            'cost_usd' => null,
            'raw_status' => 0,
            'error' => null,
        ]);

        foreach (array_chunk($searches, $concurrency, true) as $chunk) {
            $pool = Http::pool(function (Pool $pool) use ($chunk): void {
                foreach ($chunk as $index => $search) {
                    $payload = [[
                        'keyword' => (string) $search['keyword'],
                        'language_code' => (string) ($search['language'] ?? 'en'),
                        'depth' => max(10, min(100, (int) ($search['depth'] ?? 20))),
                        'device' => 'desktop',
                        'os' => 'windows',
                    ]];
                    $coordinates = $search['coordinates'] ?? null;

                    if (is_array($coordinates) && count($coordinates) === 2) {
                        $payload[0]['location_coordinate'] = $this->coordinate([(float) $coordinates[0], (float) $coordinates[1]]);
                    } else {
                        $locationCode = $this->resolveLocationCode((string) ($search['location_name'] ?? ''));

                        if ($locationCode !== null) {
                            $payload[0]['location_code'] = $locationCode;
                        } else {
                            $results[$index]['error'] = 'location_unresolved';

                            continue;
                        }
                    }

                    $pool->as($index)->baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                        ->withBasicAuth(
                            (string) config('services.dataforseo.login'),
                            (string) config('services.dataforseo.password'),
                        )->acceptJson()->asJson()->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                        ->connectTimeout(max(1, (int) config('services.dataforseo.connect_timeout', 5)))
                        ->post('v3/serp/google/maps/live/advanced', $payload);
                }
            });

            foreach ($pool as $index => $response) {
                if ($response instanceof ConnectionException || $response->failed()) {
                    $results[$index]['error'] = 'provider_unavailable';

                    continue;
                }

                $json = $response->json();
                $task = (array) data_get($json, 'tasks.0', []);

                if (! is_array($json) || (int) ($json['status_code'] ?? 0) !== 20000 || (int) ($task['status_code'] ?? 0) !== 20000) {
                    $results[$index]['error'] = 'provider_task_error';

                    continue;
                }

                $results[$index] = [
                    'items' => array_values((array) ($task['result'] ?? [])),
                    'cost_usd' => is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : null,
                    'raw_status' => $response->status(),
                    'error' => null,
                ];
            }
        }

        return $results;
    }

    /**
     * Keyword Ideas is a country-scoped Google keyword dataset. Its volumes are
     * not GBP impressions, local Maps demand or guaranteed customer counts.
     *
     * @param  array<int, string>  $keywords
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function keywordIdeasLive(
        array $keywords,
        string $countryName = 'United States',
        string $languageCode = 'en',
        int $limit = 20,
        ?array $filters = null,
        ?array $orderBy = null,
    ): array {
        $keywords = collect($keywords)
            ->filter(fn ($keyword): bool => is_string($keyword) && trim($keyword) !== '')
            ->map(fn (string $keyword): string => mb_substr(trim($keyword), 0, 80))
            ->unique()
            ->take(200)
            ->values()
            ->all();

        if ($keywords === []) {
            throw new ProfileOptimizationException('keyword_missing', 'At least one seed keyword is required.');
        }

        $locationCode = $this->resolveLabsLocationCode($countryName);

        if ($locationCode === null) {
            throw new ProfileOptimizationException(
                'location_unresolved',
                'A DataForSEO Labs country location could not be resolved.',
            );
        }

        $payload = [
            'keywords' => $keywords,
            'location_code' => $locationCode,
            'language_code' => $languageCode,
            'include_serp_info' => false,
            'ignore_synonyms' => false,
            'limit' => max(1, min(100, $limit)),
        ];

        if (is_array($filters) && $filters !== []) {
            $payload['filters'] = $filters;
        }

        if (is_array($orderBy) && $orderBy !== []) {
            $payload['order_by'] = $orderBy;
        }

        return $this->post('v3/dataforseo_labs/google/keyword_ideas/live', [$payload]);
    }

    /**
     * Long-tail keyword suggestions containing the seed phrase.
     *
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function keywordSuggestionsLive(string $keyword, string $countryName, string $languageCode, int $limit = 30): array
    {
        $locationCode = $this->resolveLabsLocationCode($countryName);

        if ($locationCode === null) {
            throw new ProfileOptimizationException('location_unresolved', 'A DataForSEO Labs country location could not be resolved.');
        }

        return $this->post('v3/dataforseo_labs/google/keyword_suggestions/live', [[
            'keyword' => mb_substr(trim($keyword), 0, 80),
            'location_code' => $locationCode,
            'language_code' => $languageCode,
            'limit' => max(1, min(100, $limit)),
        ]]);
    }

    /**
     * Keywords Google shows under "searches related to" for a seed query.
     * This is a country-scoped Labs dataset, not local Maps demand.
     *
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function relatedKeywordsLive(
        string $keyword,
        string $countryName = 'United States',
        string $languageCode = 'en',
        int $depth = 1,
        int $limit = 40,
    ): array {
        $locationCode = $this->resolveLabsLocationCode($countryName);

        if ($locationCode === null) {
            throw new ProfileOptimizationException('location_unresolved', 'A DataForSEO Labs country location could not be resolved.');
        }

        return $this->post('v3/dataforseo_labs/google/related_keywords/live', [[
            'keyword' => mb_substr(trim($keyword), 0, 80),
            'location_code' => $locationCode,
            'language_code' => $languageCode,
            'depth' => max(1, min(4, $depth)),
            'limit' => max(1, min(100, $limit)),
        ]]);
    }

    /**
     * City-level Google Ads keyword search volume. This is the only supported
     * local (city) demand measurement and must be labelled separately from the
     * country-level Labs dataset.
     *
     * @param  array<int, string>  $keywords
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function keywordSearchVolumeLive(
        array $keywords,
        string $cityName,
        string $countryName = 'United States',
        string $languageCode = 'en',
        ?string $regionName = null,
    ): array {
        $keywords = collect($keywords)
            ->filter(fn ($keyword): bool => is_string($keyword) && trim($keyword) !== '')
            ->map(fn (string $keyword): string => mb_substr(trim($keyword), 0, 80))
            ->unique()
            ->take(200)
            ->values()
            ->all();

        if ($keywords === []) {
            throw new ProfileOptimizationException('keyword_missing', 'At least one keyword is required.');
        }

        $locationCode = $this->resolveAdsLocationCode($cityName, $countryName, $regionName);

        if ($locationCode === null) {
            throw new ProfileOptimizationException(
                'location_unresolved',
                'A DataForSEO Google Ads city location could not be resolved.',
            );
        }

        return $this->post('v3/keywords_data/google_ads/search_volume/live', [[
            'keywords' => $keywords,
            'location_code' => $locationCode,
            'language_code' => $languageCode,
            'sort_by' => 'search_volume',
        ]]);
    }

    public function resolveAdsLocationCode(string $cityName, string $countryName = 'United States', ?string $regionName = null): ?int
    {
        $normalizedCity = mb_strtolower(trim((string) Str::ascii(Str::before($cityName, ','))));
        $normalizedCountry = mb_strtolower(trim((string) Str::ascii($countryName)));
        $normalizedRegion = mb_strtolower(trim((string) Str::ascii((string) $regionName)));

        if ($normalizedCity === '') {
            return null;
        }

        return Cache::remember('dataforseo:ads-location:'.hash('sha256', $normalizedCity.'|'.$normalizedCountry.'|'.$normalizedRegion), now()->addDays(30), function () use ($normalizedCity, $normalizedCountry, $normalizedRegion): ?int {
            $response = $this->get('v3/keywords_data/google_ads/locations');
            $matches = collect((array) data_get($response, 'tasks.0.result', []))
                ->filter(function (mixed $location) use ($normalizedCity, $normalizedCountry, $normalizedRegion): bool {
                    if (! is_array($location) || ! is_numeric($location['location_code'] ?? null)) {
                        return false;
                    }

                    $candidate = mb_strtolower((string) Str::ascii(trim((string) ($location['location_name'] ?? ''))));
                    $type = mb_strtolower((string) ($location['location_type'] ?? ''));

                    return $type === 'city'
                        && $candidate !== ''
                        && ($candidate === $normalizedCity || str_starts_with($candidate, $normalizedCity.','))
                        && ($normalizedRegion === '' || str_contains($candidate, ','.$normalizedRegion.','))
                        && ($normalizedCountry === '' || str_contains($candidate, $normalizedCountry));
                })
                ->sortBy(fn (array $location): int => mb_strlen((string) ($location['location_name'] ?? '')))
                ->values();

            return $matches->isEmpty() ? null : (int) $matches->first()['location_code'];
        });
    }

    public function resolveLocationCode(string $locationName): ?int
    {
        $normalizedKey = mb_strtolower((string) Str::ascii($locationName));

        return Cache::remember('dataforseo:google-location:'.hash('sha256', $normalizedKey), now()->addDays(30), function () use ($normalizedKey): ?int {
            $response = $this->get('v3/serp/google/locations');
            $normalized = $normalizedKey;
            $matches = collect((array) data_get($response, 'tasks.0.result', []))
                ->filter(function (mixed $location) use ($normalized): bool {
                    if (! is_array($location) || ! is_numeric($location['location_code'] ?? null)) {
                        return false;
                    }

                    $candidate = mb_strtolower((string) Str::ascii(trim((string) ($location['location_name'] ?? ''))));

                    return $candidate === $normalized
                        || ($normalized !== '' && str_starts_with($candidate, $normalized.','));
                })
                ->sortBy(function (array $location) use ($normalized): int {
                    $candidate = mb_strtolower((string) Str::ascii(trim((string) ($location['location_name'] ?? ''))));
                    $type = mb_strtolower((string) ($location['location_type'] ?? ''));

                    return match (true) {
                        $candidate === $normalized => 0,
                        $type === 'city' => 10,
                        in_array($type, ['neighborhood', 'borough', 'suburb'], true) => 20,
                        default => 100,
                    };
                })
                ->values();

            return $matches->isEmpty() ? null : (int) $matches->first()['location_code'];
        });
    }

    public function resolveBusinessLocationName(string $locationName): ?string
    {
        $normalizedKey = $this->businessLocationKey($locationName);

        if ($normalizedKey === '') {
            return null;
        }

        return Cache::remember('dataforseo:business-location:'.hash('sha256', $normalizedKey), now()->addDays(30), function () use ($normalizedKey): ?string {
            $response = $this->get('v3/business_data/google/locations');
            $matches = collect((array) data_get($response, 'tasks.0.result', []))
                ->filter(function (mixed $location) use ($normalizedKey): bool {
                    if (! is_array($location) || blank($location['location_name'] ?? null)) {
                        return false;
                    }

                    $candidate = $this->businessLocationKey((string) $location['location_name']);

                    return $candidate === $normalizedKey
                        || str_starts_with($candidate, $normalizedKey.',');
                })
                ->sortBy(fn (array $location): int => mb_strlen((string) ($location['location_name'] ?? '')))
                ->values();

            return $matches->isEmpty() ? null : (string) $matches->first()['location_name'];
        });
    }

    private function businessLocationKey(string $locationName): string
    {
        return preg_replace('/,\s+/', ',', mb_strtolower((string) Str::ascii(trim($locationName)))) ?? '';
    }

    public function resolveLabsLocationCode(string $countryName): ?int
    {
        return Cache::remember('dataforseo:labs-location:'.hash('sha256', mb_strtolower($countryName)), now()->addDays(30), function () use ($countryName): ?int {
            $response = $this->get('v3/dataforseo_labs/locations_and_languages');
            $normalized = mb_strtolower(trim($countryName));
            $location = collect((array) data_get($response, 'tasks.0.result', []))
                ->first(fn ($item): bool => is_array($item)
                    && mb_strtolower(trim((string) ($item['location_name'] ?? ''))) === $normalized
                    && ($item['location_type'] ?? null) === 'Country');

            return is_array($location) && is_numeric($location['location_code'] ?? null)
                ? (int) $location['location_code']
                : null;
        });
    }

    /**
     * @param  array{0: float, 1: float}  $coordinates
     */
    private function coordinate(array $coordinates): string
    {
        return number_format((float) $coordinates[0], 6, '.', '')
            .','.number_format((float) $coordinates[1], 6, '.', '').','.self::mapZoom().'z';
    }

    /** The map viewport of every coordinate search; part of the measurement configuration. */
    public static function mapZoom(): int
    {
        return max(3, min(21, (int) config('services.prospect_intelligence.maps_zoom', 10)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $payload
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    /**
     * The emergency stop for provider spending. Every request that can be charged
     * passes through here; reading a finished task or a location list does not.
     */
    private function assertSpendingAllowed(): void
    {
        if (config('services.dataforseo.spending_paused')) {
            throw new ProfileOptimizationException('provider_paused', 'Public business observation is paused.');
        }
    }

    private function post(string $path, array $payload): array
    {
        $this->assertSpendingAllowed();

        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException(
                'provider_not_configured',
                'Public business observation is not configured.',
            );
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                ->withBasicAuth(
                    (string) config('services.dataforseo.login'),
                    (string) config('services.dataforseo.password'),
                )
                ->acceptJson()
                ->asJson()
                ->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                ->connectTimeout(max(1, (int) config('services.dataforseo.connect_timeout', 5)))
                ->post($path, $payload);
        } catch (ConnectionException) {
            throw new ProfileOptimizationException(
                'provider_unavailable',
                'Public business observation is temporarily unavailable.',
            );
        } catch (Throwable) {
            throw new ProfileOptimizationException(
                'provider_unavailable',
                'Public business observation is temporarily unavailable.',
            );
        }

        $json = $response->json();

        if (! is_array($json) || (int) ($json['status_code'] ?? 0) !== 20000) {
            throw new ProfileOptimizationException(
                'provider_error',
                'Public business observation could not be completed: '.mb_substr((string) ($json['status_message'] ?? 'Unknown provider response'), 0, 300),
                $response->status(),
            );
        }

        $task = (array) data_get($json, 'tasks.0', []);

        if ((int) ($task['status_code'] ?? 0) !== 20000) {
            throw new ProfileOptimizationException(
                'provider_task_error',
                'Public business observation could not be completed: '.mb_substr((string) ($task['status_message'] ?? 'Unknown task response'), 0, 300),
                $response->status(),
            );
        }

        return [
            'items' => array_values((array) ($task['result'] ?? [])),
            'cost_usd' => is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : null,
            'raw_status' => $response->status(),
        ];
    }

    /**
     * Set an asynchronous DataForSEO task and poll for its result. Bounded so a
     * slow task can never stall report generation for more than a few seconds.
     *
     * @param  array<int, array<string, mixed>>  $payload
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    private function task(string $postPath, string $getPath, array $payload, int $maxAttempts = 24): array
    {
        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException('provider_not_configured', 'Public business observation is not configured.');
        }

        $postJson = $this->request('post', $postPath, $payload);
        $taskId = (string) data_get($postJson, 'tasks.0.id', '');
        $cost = is_numeric(data_get($postJson, 'tasks.0.cost')) ? (float) data_get($postJson, 'tasks.0.cost') : null;

        if ($taskId === '') {
            throw new ProfileOptimizationException(
                'provider_task_error',
                'Public business observation did not return a task identifier: '.mb_substr((string) data_get($postJson, 'status_message', ''), 0, 300),
            );
        }

        $items = [];

        for ($attempt = 0; $attempt < max(1, $maxAttempts); $attempt++) {
            $getJson = $this->request('get', $getPath.'/'.$taskId);
            $task = (array) data_get($getJson, 'tasks.0', []);
            $statusCode = (int) ($task['status_code'] ?? 0);

            if (is_numeric($task['cost'] ?? null) && $cost === null) {
                $cost = (float) $task['cost'];
            }

            $result = (array) ($task['result'] ?? []);

            if ($statusCode === 20000) {
                $items = array_values($result);

                break;
            }

            if ($statusCode === 40102) {
                $items = [];

                break;
            }

            $transient = in_array($statusCode, [20100, 20101, 20200, 40201, 40601, 40602], true);

            if ($statusCode >= 40000 && ! $transient) {
                throw new ProfileOptimizationException(
                    'provider_task_error',
                    'Public business observation task failed: '.mb_substr((string) ($task['status_message'] ?? 'Unknown task error'), 0, 300),
                );
            }

            if ($attempt < max(1, $maxAttempts) - 1) {
                usleep(2_000_000);
            }
        }

        return [
            'items' => $items,
            'cost_usd' => $cost,
            'raw_status' => 200,
            'task_id' => $taskId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload = null): array
    {
        if (strtolower($method) === 'post') {
            $this->assertSpendingAllowed();
        }

        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException('provider_not_configured', 'Public business observation is not configured.');
        }

        try {
            $http = Http::baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                ->withBasicAuth(
                    (string) config('services.dataforseo.login'),
                    (string) config('services.dataforseo.password'),
                )
                ->acceptJson()
                ->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                ->connectTimeout(max(1, (int) config('services.dataforseo.connect_timeout', 5)));
            $response = strtolower($method) === 'post'
                ? $http->asJson()->post($path, $payload ?? [])
                : $http->get($path);
        } catch (ConnectionException) {
            throw new ProfileOptimizationException('provider_unavailable', 'Public business observation is temporarily unavailable.');
        } catch (Throwable) {
            throw new ProfileOptimizationException('provider_unavailable', 'Public business observation is temporarily unavailable.');
        }

        $json = $response->json();

        if (! is_array($json) || (int) ($json['status_code'] ?? 0) !== 20000) {
            throw new ProfileOptimizationException(
                'provider_error',
                'Public business observation could not be completed: '.mb_substr((string) ($json['status_message'] ?? 'Unknown provider response'), 0, 300),
                $response->status(),
            );
        }

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException(
                'provider_not_configured',
                'Public business observation is not configured.',
            );
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                ->withBasicAuth(
                    (string) config('services.dataforseo.login'),
                    (string) config('services.dataforseo.password'),
                )
                ->acceptJson()
                ->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                ->connectTimeout(max(1, (int) config('services.dataforseo.connect_timeout', 5)))
                ->retry(2, 300, throw: false)
                ->get($path);
        } catch (Throwable) {
            throw new ProfileOptimizationException('provider_unavailable', 'Public business observation is temporarily unavailable.');
        }

        $json = $response->json();

        if (! is_array($json) || (int) ($json['status_code'] ?? 0) !== 20000) {
            throw new ProfileOptimizationException(
                'provider_error',
                'Public business observation could not resolve its location: '.mb_substr((string) ($json['status_message'] ?? 'Unknown provider response'), 0, 300),
                $response->status(),
            );
        }

        return $json;
    }
}
