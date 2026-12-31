<?php

namespace App\Services\DataForSeo;

use App\Models\ProviderPurchase;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\ProspectSettingsService;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

class DataForSeoClient
{
    private const OUT_OF_FUNDS = 'dataforseo:out-of-funds';

    /** Provider prices, used only to hold money for a request until its real cost is known. */
    private const ESTIMATES = ['maps/live' => 0.002, 'maps/task_post' => 0.0006, 'search_volume' => 0.09, 'keyword_ideas' => 0.02, 'keyword_suggestions' => 0.02, 'related_keywords' => 0.02, 'keywords_for_keywords' => 0.01, 'keywords_for_site' => 0.01, 'autocomplete' => 0.002, 'my_business_info' => 0.0054, 'business_listings' => 0.02, 'reviews' => 0.003, 'my_business_updates' => 0.003];

    public function __construct(private readonly PurchaseLedger $ledger = new PurchaseLedger) {}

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
     * Queue the newest reviews without waiting for them. The ledger answers an identical
     * request from its record, so a task is never bought twice.
     */
    public function startReviews(string $locationName, ?string $placeId, ?string $cid, string $languageCode = 'en', int $depth = 100, ?string $runId = null): ProviderPurchase
    {
        if (blank($placeId) && blank($cid)) {
            throw new ProfileOptimizationException('identity_missing', 'An exact public place identifier is required.');
        }
        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException('provider_not_configured', 'Public business observation is not configured.');
        }
        $this->assertSpendingAllowed();

        $path = 'v3/business_data/google/reviews/task_post';
        $payload = (filled($placeId) ? ['place_id' => $placeId] : ['cid' => $cid]) + ['language_code' => $languageCode, 'depth' => $depth, 'sort_by' => 'newest'];
        $locationCode = $this->resolveLocationCode($locationName);
        $payload += $locationCode !== null ? ['location_code' => $locationCode] : ['location_name' => $locationName];
        // Billed per ten reviews requested.
        $purchase = $this->ledger->claim($path, $payload, (int) ceil($depth / 10) * 0.00075);

        if (in_array($purchase->status, ['completed', 'submitted'], true)) {
            return $purchase;
        }

        try {
            $json = $this->request('post', $path, [$payload + ['tag' => mb_substr($this->ledger->tag().($runId === null ? '' : ':'.$runId), 0, 255)]]);
        } catch (ProfileOptimizationException $e) {
            if ($e->category === 'provider_unavailable') {
                $this->ledger->ambiguous($purchase, $e->getMessage());
            } else {
                $this->ledger->failed($purchase, $e->getMessage());
            }

            throw $e;
        }
        $task = (array) data_get($json, 'tasks.0', []);
        $status = (int) ($task['status_code'] ?? 0);
        $cost = is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : null;

        if (blank($task['id'] ?? null) || $status >= 40000) {
            $this->ledger->failed($purchase, (string) ($task['status_message'] ?? ''), $cost ?? 0.0);
            $this->noteRefusal($status);

            throw new ProfileOptimizationException('provider_task_error', 'The provider did not accept the review request.');
        }
        $this->ledger->submitted($purchase, (string) $task['id'], $cost);

        return $purchase;
    }

    /**
     * One free read of a queued review task.
     *
     * @return array{state: string, code: int, items: array<int, mixed>}
     */
    public function readReviews(ProviderPurchase $purchase): array
    {
        if ($purchase->status === 'completed') {
            return ['state' => 'completed', 'code' => 20000, 'items' => $purchase->items()];
        }
        $json = $this->request('get', 'v3/business_data/google/reviews/task_get/'.rawurlencode((string) $purchase->task_id));
        $task = (array) data_get($json, 'tasks.0', []);
        $status = (int) ($task['status_code'] ?? 0);

        if (in_array($status, [20000, 40102], true)) {
            $items = $status === 40102 ? [] : array_values((array) ($task['result'] ?? []));
            $this->ledger->completed($purchase, $items, null, null, $json);

            return ['state' => 'completed', 'code' => $status, 'items' => $items];
        }
        if ($status >= 40000 && ! in_array($status, [40201, 40202, 40601, 40602], true)) {
            $this->ledger->failed($purchase, (string) ($task['status_message'] ?? ''));

            return ['state' => 'failed', 'code' => $status, 'items' => []];
        }

        return ['state' => $this->ledger->abandonIfStale($purchase) ? 'abandoned' : 'pending', 'code' => $status, 'items' => []];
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

        $standard = (Context::get('maps_mode') ?? config('services.dataforseo.maps_mode')) === 'standard';
        $path = $standard ? 'v3/serp/google/maps/task_post' : 'v3/serp/google/maps/live/advanced';
        $waiting = [];

        foreach (array_chunk($searches, $standard ? 100 : $concurrency, true) as $chunk) {
            if (Cache::has(self::OUT_OF_FUNDS)) {
                foreach ($chunk as $index => $search) {
                    $results[$index]['error'] = 'provider_out_of_funds';
                }

                continue;
            }
            $buying = [];

            foreach ($chunk as $index => $search) {
                $payload = [
                    'keyword' => (string) $search['keyword'],
                    'language_code' => (string) ($search['language'] ?? 'en'),
                    'depth' => max(10, min(100, (int) ($search['depth'] ?? 20))),
                    'device' => 'desktop',
                    'os' => 'windows',
                ];
                $coordinates = $search['coordinates'] ?? null;

                if (is_array($coordinates) && count($coordinates) === 2) {
                    $payload['location_coordinate'] = $this->coordinate([(float) $coordinates[0], (float) $coordinates[1]]);
                } else {
                    $locationCode = $this->resolveLocationCode((string) ($search['location_name'] ?? ''));

                    if ($locationCode === null) {
                        $results[$index]['error'] = 'location_unresolved';

                        continue;
                    }
                    $payload['location_code'] = $locationCode;
                }

                try {
                    $purchase = $this->ledger->claim($path, $payload, $this->estimate($path));
                } catch (ProfileOptimizationException $e) {
                    $results[$index]['error'] = $e->getMessage();

                    continue;
                }

                if ($purchase->status === 'completed') {
                    $results[$index] = ['items' => $purchase->items(), 'cost_usd' => 0.0, 'raw_status' => 200, 'error' => null, 'reused' => true, 'fetched_at' => $purchase->fetched_at->toIso8601String()];
                } elseif ($purchase->status === 'submitted') {
                    // Already paid for and queued at the provider: only fetch it.
                    $waiting[$index] = [$purchase, 0.0];
                } else {
                    $buying[$index] = [$purchase, $payload + ['tag' => $this->ledger->tag()]];
                }
            }
            if ($buying === []) {
                continue;
            }
            if ($standard) {
                $this->assertSpendingAllowed();
                $waiting += $this->queueSearches($path, $buying, $results);

                continue;
            }

            $this->assertSpendingAllowed();
            $startedAt = microtime(true);
            $pool = Http::pool(function (Pool $pool) use ($buying, $path): void {
                foreach ($buying as $index => [$purchase, $payload]) {
                    $pool->as($index)->baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                        ->withBasicAuth(
                            (string) config('services.dataforseo.login'),
                            (string) config('services.dataforseo.password'),
                        )->acceptJson()->asJson()->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                        ->connectTimeout(max(1, (int) config('services.dataforseo.connect_timeout', 5)))
                        ->post($path, [$payload]);
                }
            });

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            foreach ($buying as $index => [$purchase, $payload]) {
                $response = $pool[$index] ?? null;
                $json = $response instanceof Response ? $response->json() : null;

                if (! is_array($json) || ! isset($json['status_code'])) {
                    $this->ledger->ambiguous($purchase, $response instanceof Response ? 'HTTP '.$response->status() : 'No response.');
                    $results[$index]['error'] = 'provider_unavailable';

                    continue;
                }

                $task = (array) data_get($json, 'tasks.0', []);
                $status = (int) $json['status_code'] === 20000 ? (int) ($task['status_code'] ?? 0) : (int) $json['status_code'];
                $cost = is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : null;

                // "No results" is an answer that was paid for, not a failure to buy again.
                if (! in_array($status, [20000, 40102], true)) {
                    $this->ledger->failed($purchase, (string) ($task['status_message'] ?? $json['status_message'] ?? ''), $cost ?? 0.0);
                    $this->noteRefusal($status);
                    $results[$index]['error'] = 'provider_task_error';

                    continue;
                }

                $items = $status === 40102 ? [] : array_values((array) ($task['result'] ?? []));
                $this->ledger->completed($purchase, $items, $cost, $task['id'] ?? null, null, [
                    'duration_ms' => $durationMs,
                    'country_code' => Context::get('provider_country'),
                    'language_code' => $payload['language_code'] ?? Context::get('provider_language'),
                ]);
                $results[$index] = ['items' => $items, 'cost_usd' => $cost, 'raw_status' => $response->status(), 'error' => null];
            }
        }

        $this->collectSearches($waiting, $results);

        return $results;
    }

    /**
     * @param  array<int, array{0: ProviderPurchase, 1: array<string, mixed>}>  $buying
     * @param  array<int, array<string, mixed>>  $results
     * @return array<int, array{0: ProviderPurchase, 1: float}>
     */
    private function queueSearches(string $path, array $buying, array &$results): array
    {
        $indexes = array_keys($buying);

        try {
            $response = Http::baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                ->withBasicAuth((string) config('services.dataforseo.login'), (string) config('services.dataforseo.password'))
                ->acceptJson()->asJson()->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                ->post($path, array_column($buying, 1));
            $json = $response->json();
        } catch (Throwable) {
            $json = null;
        }
        $waiting = [];
        $status = (int) ($json['status_code'] ?? 0);

        foreach ($indexes as $position => $index) {
            [$purchase] = $buying[$index];
            $task = (array) data_get($json, "tasks.{$position}", []);
            $taskStatus = (int) ($task['status_code'] ?? 0);
            $taskMessage = (string) ($task['status_message'] ?? $json['status_message'] ?? '');

            if (! is_array($json) || $status === 0 || ($status === 20000 && $task === [])) {
                $this->ledger->ambiguous($purchase, 'No answer to the submission.', $status === 0 ? null : $status);
                $results[$index]['error'] = 'provider_unavailable';
            } elseif (filled($task['id'] ?? null)) {
                // Any task id is recoverable by a free read. A submission reported as an internal
                // error (50000) has been observed to complete anyway, so it is never written off here.
                $cost = is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : null;
                $this->ledger->submitted($purchase, (string) $task['id'], $cost);
                if ($taskStatus !== 20100 && $taskStatus !== 0) {
                    ProviderPurchase::query()->whereKey($purchase->id)->update([
                        'provider_status_code' => $taskStatus,
                        'provider_status_message' => mb_substr($taskMessage, 0, 300),
                    ]);
                }
                $waiting[$index] = [$purchase, (float) $cost];
            } else {
                $this->ledger->failed($purchase, $taskMessage !== '' ? $taskMessage : 'Unknown task response', (float) ($task['cost'] ?? 0), $taskStatus, $taskMessage);
                $this->noteRefusal($taskStatus !== 0 ? $taskStatus : $status);
                $results[$index]['error'] = 'provider_task_error';
            }
        }

        return $waiting;
    }

    /**
     * Reading a finished task is free. What is not ready in time stays on record and is
     * fetched by its identifier the next time it is asked for.
     *
     * @param  array<int, array{0: ProviderPurchase, 1: float}>  $waiting
     * @param  array<int, array<string, mixed>>  $results
     */
    private function collectSearches(array $waiting, array &$results): void
    {
        // Recurring intelligence can release its worker immediately and let the scheduled
        // recovery command finish the reads; the ordinary report path keeps a bounded wait.
        $waitSeconds = Context::get('maps_wait_seconds');
        $waitSeconds = $waitSeconds === null ? (int) config('services.dataforseo.standard_wait_seconds', 600) : (int) $waitSeconds;
        $deadline = now()->addSeconds($waitSeconds);

        $unready = [];

        while ($waiting !== []) {
            foreach ($waiting as $index => [$purchase, $cost]) {
                try {
                    $json = $this->request('get', 'v3/serp/google/maps/task_get/advanced/'.rawurlencode((string) $purchase->task_id));
                } catch (ProfileOptimizationException) {
                    continue;
                }
                $task = (array) data_get($json, 'tasks.0', []);
                $status = (int) ($task['status_code'] ?? 0);

                if (in_array($status, [20000, 40102], true)) {
                    $items = $status === 40102 ? [] : array_values((array) ($task['result'] ?? []));
                    $this->ledger->completed($purchase, $items, null, null, null, [
                        'duration_ms' => (int) $purchase->created_at->diffInMilliseconds(now()),
                        'country_code' => Context::get('provider_country'),
                        'language_code' => $purchase->params['language_code'] ?? Context::get('provider_language'),
                    ]);
                    $results[$index] = ['items' => $items, 'cost_usd' => $cost, 'raw_status' => 200, 'error' => null];
                    unset($waiting[$index]);
                } elseif ($status >= 40000 && ! in_array($status, [40201, 40202, 40601, 40602], true)) {
                    $this->ledger->failed($purchase, (string) ($task['status_message'] ?? 'Unknown task error'), $cost, $status, (string) ($task['status_message'] ?? ''));
                    $results[$index]['error'] = 'provider_task_error';
                    unset($waiting[$index]);
                } elseif (in_array($status, [40601, 40602], true)) {
                    $unready[$index] = true;
                }
            }
            if ($waiting === [] || now()->greaterThanOrEqualTo($deadline)) {
                break;
            }
            Sleep::for((int) config('services.dataforseo.standard_poll_seconds', 15))->seconds();
        }
        foreach ($waiting as $index => [$purchase]) {
            $results[$index]['error'] = isset($unready[$index]) && $this->ledger->abandonIfStale($purchase) ? 'abandoned_at_provider' : 'pending_at_provider';
        }
    }

    /** Free account information: balance and limits. */
    public function account(): array
    {
        return (array) data_get($this->request('get', 'v3/appendix/user_data'), 'tasks.0.result.0', []);
    }

    /**
     * The provider's own record of what it was sent. Free, so it is read even while spending is paused.
     *
     * @return array<int, array<string, mixed>>
     */
    public function history(string $api, CarbonInterface $from, CarbonInterface $to): array
    {
        $response = Http::baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
            ->withBasicAuth((string) config('services.dataforseo.login'), (string) config('services.dataforseo.password'))
            ->acceptJson()->asJson()->timeout(120)
            ->post("v3/{$api}/id_list", [['datetime_from' => $from->utc()->format('Y-m-d H:i:s P'), 'datetime_to' => $to->utc()->min(now('UTC')->subSeconds(30))->format('Y-m-d H:i:s P'), 'limit' => 1000, 'include_metadata' => true]]);

        if ((int) $response->json('tasks.0.status_code') !== 20000) {
            throw new ProfileOptimizationException('provider_error', 'The provider history could not be read.');
        }

        return array_values(array_filter((array) $response->json('tasks.0.result', [])));
    }

    /**
     * One free read of a queued task by its identifier. Completes the ledger row when the provider
     * has an answer, records a definitive failure, or leaves it pending for a later pass.
     *
     * @return array{state: string, code: int, items: array<int, mixed>, cost_usd: float|null}
     */
    public function recoverTask(ProviderPurchase $row): array
    {
        $getPath = $this->taskGetPath($row->endpoint);
        if ($getPath === null) {
            return ['state' => 'unsupported', 'code' => 0, 'items' => [], 'cost_usd' => null];
        }

        try {
            $json = $this->request('get', $getPath.'/'.rawurlencode((string) $row->task_id));
        } catch (ProfileOptimizationException) {
            if ($this->ledger->abandonIfStale($row)) {
                return ['state' => 'abandoned', 'code' => 0, 'items' => [], 'cost_usd' => null];
            }

            return ['state' => 'pending', 'code' => 0, 'items' => [], 'cost_usd' => null];
        }
        $task = (array) data_get($json, 'tasks.0', []);
        $status = (int) ($task['status_code'] ?? 0);

        if (in_array($status, [20000, 40102], true)) {
            $items = $status === 40102 ? [] : array_values((array) ($task['result'] ?? []));
            $cost = is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : (float) $row->cost_usd;
            $this->ledger->completed($row, $items, $cost, $row->task_id, str_contains($row->endpoint, 'business_data/google/') ? $json : null, [
                'country_code' => $row->country_code,
                'language_code' => $row->language_code,
            ]);

            return ['state' => 'completed', 'code' => $status, 'items' => $items, 'cost_usd' => $cost];
        }
        if ($status >= 40000 && ! in_array($status, [40201, 40202, 40601, 40602], true)) {
            $this->ledger->failed($row, (string) ($task['status_message'] ?? 'Unknown task error'), (float) $row->cost_usd, $status, (string) ($task['status_message'] ?? ''));

            return ['state' => 'failed', 'code' => $status, 'items' => [], 'cost_usd' => $row->cost_usd];
        }

        return ['state' => 'pending', 'code' => $status, 'items' => [], 'cost_usd' => null];
    }

    private function taskGetPath(string $endpoint): ?string
    {
        return match ($endpoint) {
            'v3/serp/google/maps/task_post' => 'v3/serp/google/maps/task_get/advanced',
            'v3/business_data/google/reviews/task_post' => 'v3/business_data/google/reviews/task_get',
            'v3/business_data/google/my_business_updates/task_post' => 'v3/business_data/google/my_business_updates/task_get',
            default => null,
        };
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

        $path = 'v3/keywords_data/google_ads/search_volume/live';
        // The provider's own limits: one keyword it rejects would fail the whole batch.
        $keywords = array_values(array_unique(array_filter(
            array_map(fn (string $k): string => mb_strtolower(Str::squish($k)), $keywords),
            fn (string $k): bool => $k !== '' && mb_strlen($k) <= 80 && count(explode(' ', $k)) <= 10,
        )));
        $known = $this->ledger->volumes($path, $keywords, $locationCode, $languageCode);

        if ($known['missing'] === []) {
            return ['items' => $known['items'], 'cost_usd' => 0.0, 'raw_status' => 200, 'reused' => true];
        }
        // One flat fee covers up to 1,000 keywords.
        $items = $known['items'];
        $cost = 0.0;
        foreach (array_chunk($known['missing'], 1000) as $batch) {
            $bought = $this->post($path, [[
                'keywords' => $batch,
                'location_code' => $locationCode,
                'language_code' => $languageCode,
                'sort_by' => 'search_volume',
            ]]);
            $items = [...$items, ...$bought['items']];
            $cost += (float) ($bought['cost_usd'] ?? 0);
        }

        return ['items' => $items, 'cost_usd' => $cost, 'raw_status' => 200];
    }

    /**
     * Google Ads keyword suggestions for up to 20 seed terms, in a supported
     * geography and language. The result is a flat array of keyword ideas; the
     * charge is per request, not per returned keyword.
     *
     * @param  array<int, string>  $keywords
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function keywordsForKeywordsLive(
        array $keywords,
        string $countryName,
        string $languageCode,
        ?string $cityName = null,
        ?string $regionName = null,
        ?string $sortBy = null,
    ): array {
        $keywords = collect($keywords)
            ->filter(fn ($keyword): bool => is_string($keyword) && trim($keyword) !== '')
            ->map(fn (string $keyword): string => mb_substr(trim($keyword), 0, 80))
            ->unique()
            ->take(20)
            ->values()
            ->all();

        if ($keywords === []) {
            throw new ProfileOptimizationException('keyword_missing', 'At least one seed keyword is required.');
        }

        $payload = [[
            'keywords' => $keywords,
            'location_code' => $cityName !== null
                ? $this->resolveAdsLocationCode($cityName, $countryName, $regionName)
                : $this->resolveAdsCountryLocationCode($countryName),
            'language_code' => $languageCode,
            'sort_by' => in_array($sortBy, ['relevance', 'search_volume', 'competition_index', 'low_top_of_page_bid', 'high_top_of_page_bid'], true)
                ? $sortBy
                : 'relevance',
        ]];

        if ($payload[0]['location_code'] === null) {
            throw new ProfileOptimizationException('location_unresolved', 'A DataForSEO Google Ads location could not be resolved.');
        }

        return $this->post('v3/keywords_data/google_ads/keywords_for_keywords/live', $payload);
    }

    /**
     * Keyword suggestions for a domain or page, useful for website enrichment.
     *
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function keywordsForSiteLive(
        string $target,
        string $countryName,
        string $languageCode,
        string $targetType = 'site',
        ?string $cityName = null,
        ?string $regionName = null,
        ?string $sortBy = null,
    ): array {
        $target = trim($target);
        if ($target === '') {
            throw new ProfileOptimizationException('keyword_missing', 'A website target is required.');
        }

        $payload = [[
            'target' => $target,
            'target_type' => in_array($targetType, ['site', 'page'], true) ? $targetType : 'site',
            'location_code' => $cityName !== null
                ? $this->resolveAdsLocationCode($cityName, $countryName, $regionName)
                : $this->resolveAdsCountryLocationCode($countryName),
            'language_code' => $languageCode,
            'sort_by' => in_array($sortBy, ['relevance', 'search_volume', 'competition_index', 'low_top_of_page_bid', 'high_top_of_page_bid'], true)
                ? $sortBy
                : 'relevance',
        ]];

        if ($payload[0]['location_code'] === null) {
            throw new ProfileOptimizationException('location_unresolved', 'A DataForSEO Google Ads location could not be resolved.');
        }

        return $this->post('v3/keywords_data/google_ads/keywords_for_site/live', $payload);
    }

    /**
     * Natural Google Autocomplete suggestions in the customer's language and
     * geography. Each returned item is one autocomplete suggestion record.
     *
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function autocompleteLive(
        string $keyword,
        string $locationName,
        string $languageCode,
        string $client = 'gws-wiz-serp',
        ?string $country = null,
    ): array {
        $keyword = trim($keyword);
        if ($keyword === '') {
            throw new ProfileOptimizationException('keyword_missing', 'An autocomplete seed keyword is required.');
        }

        $locationCode = $this->resolveLocationCode($locationName, $country);
        if ($locationCode === null) {
            throw new ProfileOptimizationException('location_unresolved', 'The autocomplete search location could not be resolved.');
        }

        $response = $this->post('v3/serp/google/autocomplete/live/advanced', [[
            'keyword' => mb_substr($keyword, 0, 700),
            'location_code' => $locationCode,
            'language_code' => $languageCode,
            'client' => in_array($client, ['chrome', 'chrome-omni', 'gws-wiz', 'gws-wiz-serp', 'safari', 'firefox', 'psy-ab', 'gws-wiz-local', 'img', 'products-cc'], true) ? $client : 'gws-wiz-serp',
        ]]);

        $suggestions = collect((array) ($response['items'] ?? []))
            ->flatMap(fn (array $result): array => array_values((array) ($result['items'] ?? [])))
            ->values()
            ->all();

        return ['items' => $suggestions, 'cost_usd' => $response['cost_usd'] ?? null, 'raw_status' => $response['raw_status'] ?? 200];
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

    /**
     * The country-level Google Ads location code. Used when a keyword dataset is
     * requested for a whole market rather than one city.
     */
    public function resolveAdsCountryLocationCode(string $countryName): ?int
    {
        $normalized = mb_strtolower((string) Str::ascii(trim($countryName)));

        return Cache::remember('dataforseo:ads-country-location:'.hash('sha256', $normalized), now()->addDays(30), function () use ($normalized): ?int {
            $response = $this->get('v3/keywords_data/google_ads/locations');
            $match = collect((array) data_get($response, 'tasks.0.result', []))
                ->first(function (mixed $location) use ($normalized): bool {
                    if (! is_array($location) || ! is_numeric($location['location_code'] ?? null)) {
                        return false;
                    }

                    return mb_strtolower((string) ($location['location_type'] ?? '')) === 'country'
                        && mb_strtolower((string) Str::ascii(trim((string) ($location['location_name'] ?? '')))) === $normalized;
                });

            return $match === null ? null : (int) $match['location_code'];
        });
    }

    public function resolveLocationCode(string $locationName, ?string $country = null): ?int
    {
        $normalizedKey = mb_strtolower((string) Str::ascii($locationName));
        $normalizedCountry = $country === null ? '' : mb_strtolower((string) Str::ascii(trim($country)));

        return Cache::remember('dataforseo:google-location:'.hash('sha256', $normalizedKey.'|'.$normalizedCountry), now()->addDays(30), function () use ($normalizedKey, $normalizedCountry): ?int {
            $response = $this->get('v3/serp/google/locations');
            $normalized = $normalizedKey;
            $matches = collect((array) data_get($response, 'tasks.0.result', []))
                ->filter(function (mixed $location) use ($normalized, $normalizedCountry): bool {
                    if (! is_array($location) || ! is_numeric($location['location_code'] ?? null)) {
                        return false;
                    }

                    $candidate = mb_strtolower((string) Str::ascii(trim((string) ($location['location_name'] ?? ''))));

                    $matches = $candidate === $normalized
                        || ($normalized !== '' && str_starts_with($candidate, $normalized.','));
                    // A city-only name may exist in several countries; the market country disambiguates it.
                    if ($matches && $normalizedCountry !== '') {
                        $matches = str_contains($candidate, $normalizedCountry);
                    }

                    return $matches;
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
        // The environment switch, or the administrator's "Pause new scans".
        if (config('services.dataforseo.spending_paused') || app(ProspectSettingsService::class)->paused()) {
            throw new ProfileOptimizationException('provider_paused', 'Public business observation is paused.');
        }
        if (Cache::has(self::OUT_OF_FUNDS)) {
            throw new ProfileOptimizationException('provider_out_of_funds', 'Public business observation is paused: the provider balance is too low.');
        }
    }

    private function estimate(string $path): float
    {
        foreach (self::ESTIMATES as $needle => $price) {
            if (str_contains($path, $needle)) {
                return $price;
            }
        }

        return 0.01;
    }

    private function noteRefusal(int $status): void
    {
        // Payment required: stop asking until someone has had time to add funds.
        if (in_array($status, [40200, 40210], true)) {
            Cache::put(self::OUT_OF_FUNDS, true, now()->addHour());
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

        $purchase = $this->ledger->claim($path, $payload[0], $this->estimate($path));

        if ($purchase->status === 'completed') {
            return ['items' => $purchase->items(), 'cost_usd' => 0.0, 'raw_status' => 200, 'reused' => true, 'task_id' => (string) $purchase->task_id];
        }

        if ($purchase->status === 'submitted') {
            throw new ProfileOptimizationException('provider_held', 'This request is already queued with the provider.');
        }

        $started = microtime(true);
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
                ->post($path, [$payload[0] + ['tag' => $this->ledger->tag()]]);
        } catch (Throwable $e) {
            $this->ledger->ambiguous($purchase, $e->getMessage());

            throw new ProfileOptimizationException(
                'provider_unavailable',
                'Public business observation is temporarily unavailable.',
            );
        }
        $durationMs = (int) round((microtime(true) - $started) * 1000);

        $json = $response->json();

        if (! is_array($json) || ! isset($json['status_code'])) {
            $this->ledger->ambiguous($purchase, 'HTTP '.$response->status(), $response->status());

            throw new ProfileOptimizationException('provider_unavailable', 'Public business observation is temporarily unavailable.', $response->status());
        }

        if ((int) $json['status_code'] !== 20000) {
            $this->ledger->failed($purchase, (string) ($json['status_message'] ?? 'Unknown provider response'), null, (int) $json['status_code'], (string) ($json['status_message'] ?? ''));
            $this->noteRefusal((int) $json['status_code']);

            throw new ProfileOptimizationException(
                'provider_error',
                'Public business observation could not be completed: '.mb_substr((string) ($json['status_message'] ?? 'Unknown provider response'), 0, 300),
                $response->status(),
            );
        }

        $task = (array) data_get($json, 'tasks.0', []);
        $cost = is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : null;

        if ((int) ($task['status_code'] ?? 0) !== 20000) {
            $this->ledger->failed($purchase, (string) ($task['status_message'] ?? 'Unknown task response'), $cost ?? 0.0, (int) ($task['status_code'] ?? 0), (string) ($task['status_message'] ?? ''));
            $this->noteRefusal((int) ($task['status_code'] ?? 0));

            throw new ProfileOptimizationException(
                'provider_task_error',
                'Public business observation could not be completed: '.mb_substr((string) ($task['status_message'] ?? 'Unknown task response'), 0, 300),
                $response->status(),
            );
        }

        $items = array_values((array) ($task['result'] ?? []));
        $this->ledger->completed($purchase, $items, $cost, $task['id'] ?? null, str_contains($path, 'business_data/google/') ? $json : null, [
            'duration_ms' => $durationMs,
            'country_code' => Context::get('provider_country'),
            'language_code' => $payload[0]['language_code'] ?? Context::get('provider_language'),
        ]);

        return [
            'items' => $items,
            'cost_usd' => $cost,
            'raw_status' => $response->status(),
            'task_id' => (string) ($task['id'] ?? ''),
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

        $this->assertSpendingAllowed();
        $purchase = $this->ledger->claim($postPath, $payload[0], $this->estimate($postPath));

        if ($purchase->status === 'completed') {
            return ['items' => $purchase->items(), 'cost_usd' => 0.0, 'raw_status' => 200, 'task_id' => (string) $purchase->task_id, 'reused' => true];
        }

        if ($purchase->status === 'submitted') {
            // Paid for already: only its result is fetched.
            $taskId = (string) $purchase->task_id;
            $cost = 0.0;
        } else {
            try {
                $postJson = $this->request('post', $postPath, [$payload[0] + ['tag' => $this->ledger->tag()]]);
            } catch (ProfileOptimizationException $e) {
                str_contains($e->getMessage(), 'temporarily unavailable') ? $this->ledger->ambiguous($purchase, $e->getMessage()) : $this->ledger->failed($purchase, $e->getMessage());

                throw $e;
            }
            $taskId = (string) data_get($postJson, 'tasks.0.id', '');
            $cost = is_numeric(data_get($postJson, 'tasks.0.cost')) ? (float) data_get($postJson, 'tasks.0.cost') : null;
            $created = (int) data_get($postJson, 'tasks.0.status_code', 0);

            if ($taskId === '' || $created >= 40000) {
                $this->ledger->failed($purchase, (string) data_get($postJson, 'tasks.0.status_message', ''), $cost ?? 0.0);
                $this->noteRefusal($created);

                throw new ProfileOptimizationException(
                    'provider_task_error',
                    'Public business observation did not return a task identifier: '.mb_substr((string) data_get($postJson, 'status_message', ''), 0, 300),
                );
            }
            $this->ledger->submitted($purchase, $taskId, $cost);
        }

        $items = [];
        $finished = false;

        for ($attempt = 0; $attempt < max(1, $maxAttempts); $attempt++) {
            try {
                $getJson = $this->request('get', $getPath.'/'.$taskId);
            } catch (ProfileOptimizationException) {
                // The task is paid for: a failure to read it is waiting, not an answer.
                break;
            }
            $task = (array) data_get($getJson, 'tasks.0', []);
            $statusCode = (int) ($task['status_code'] ?? 0);

            if (is_numeric($task['cost'] ?? null) && $cost === null) {
                $cost = (float) $task['cost'];
            }

            $result = (array) ($task['result'] ?? []);

            if ($statusCode === 20000) {
                $items = array_values($result);
                $finished = true;

                break;
            }

            if ($statusCode === 40102) {
                $items = [];
                $finished = true;

                break;
            }

            $transient = in_array($statusCode, [20100, 20101, 20200, 40201, 40601, 40602], true);

            if ($statusCode >= 40000 && ! $transient) {
                $this->ledger->failed($purchase, (string) ($task['status_message'] ?? 'Unknown task error'), $cost, $statusCode, (string) ($task['status_message'] ?? ''));

                throw new ProfileOptimizationException(
                    'provider_task_error',
                    'Public business observation task failed: '.mb_substr((string) ($task['status_message'] ?? 'Unknown task error'), 0, 300),
                );
            }

            if ($attempt < max(1, $maxAttempts) - 1) {
                usleep(2_000_000);
            }
        }

        // Not ready is not empty: the paid task stays on record and is fetched next time.
        if (! $finished) {
            // An outage is not an answer: only a task reported unfinished is given up.
            if (isset($task['status_code']) && $this->ledger->abandonIfStale($purchase)) {
                throw new ProfileOptimizationException('provider_abandoned', 'The provider did not finish this request.');
            }
            throw new ProfileOptimizationException('provider_pending', 'The provider has not finished this request yet.');
        }
        $this->ledger->completed($purchase, $items, $cost ?: null);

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

        // A gateway page is no answer at all: what was sent may have been accepted.
        if (! is_array($json) || ! isset($json['status_code'])) {
            throw new ProfileOptimizationException('provider_unavailable', 'Public business observation is temporarily unavailable.', $response->status());
        }

        if ((int) $json['status_code'] !== 20000) {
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
