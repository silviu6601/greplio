<?php

namespace App\Services\LocalSeo;

use App\Models\LocalSeoCompetitorSnapshot;
use App\Models\Location;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\DataForSeoLocationParameterBuilder;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 36B — bounded competitor profile enrichment.
 *
 * Weekly freshness, last-good snapshots on failure, no uncontrolled retries and
 * a hard call budget. Uses the existing DataForSEO client
 * (/v3/business_data/google/my_business_info/live).
 */
class LocalSeoCompetitorEnrichmentService
{
    public const FRESHNESS_DAYS = 7;

    public const MAX_CALLS_PER_LOCATION = 3;

    /** Step 36B.1 — truthful fetch outcomes. */
    public const RESULT_SUCCESS = 'success';

    public const RESULT_NO_MATCH = 'no_match';

    public const RESULT_IDENTITY_REJECTED = 'identity_rejected';

    public const RESULT_PROVIDER_ERROR = 'provider_error';

    public const RESULT_TIMEOUT = 'timeout';

    public const RESULT_RATE_LIMITED = 'rate_limited';

    public const RESULT_STORAGE_ERROR = 'storage_error';

    /** A no-match or rejected identity is not retried unless the input changes. */
    public const RETRYABLE_RESULTS = [self::RESULT_PROVIDER_ERROR, self::RESULT_TIMEOUT, self::RESULT_RATE_LIMITED, self::RESULT_STORAGE_ERROR];

    /**
     * @return array{calls: int, reuses: int, success: int, failures: int, cost_usd: float, latency_ms: int}
     */
    public function enrichLocation(
        Location $location,
        int $maxCalls = self::MAX_CALLS_PER_LOCATION,
        bool $force = false,
    ): array {
        $metrics = [
            'calls' => 0, 'reuses' => 0, 'success' => 0, 'failures' => 0,
            'cost_usd' => 0.0, 'latency_ms' => 0,
            'results' => [],
        ];
        $competitors = app(LocalSeoCompetitorResolver::class)->recurringFor($location);

        if ($competitors === []) {
            return $metrics;
        }

        $trust = app(LocalSeoIdentityTrustService::class);
        $provider = app(DataForSeoBusinessProfileProvider::class);
        $client = app(DataForSeoClient::class);
        $language = (string) config('services.greplio.local_seo.language', 'English');

        foreach ($competitors as $competitor) {
            if ($metrics['calls'] >= $maxCalls) {
                break;
            }

            $existing = LocalSeoCompetitorSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('competitor_key', $competitor['competitor_key'])
                ->first();

            $fresh = $existing !== null
                && $existing->expires_at !== null
                && Carbon::parse((string) $existing->expires_at)->isFuture()
                && $existing->provider_status === 'ok';

            if ($fresh && ! $force) {
                $metrics['reuses']++;
                $this->touchRecurrence($existing, $competitor);

                continue;
            }

            $started = microtime(true);

            try {
                $response = $client->postGoogleMyBusinessInfoLive([array_merge(
                    app(DataForSeoLocationParameterBuilder::class)->payload($location, []),
                    [
                        'keyword' => trim($competitor['name'].' '.$location->city),
                        'language_name' => $language,
                    ],
                )]);

                $metrics['calls']++;
                $metrics['latency_ms'] += (int) round((microtime(true) - $started) * 1000);

                $cost = $this->providerCost($response);
                $metrics['cost_usd'] += $cost ?? 0.0;

                $item = data_get($response, 'tasks.0.result.0.items.0');
                $taskStatus = (int) (data_get($response, 'tasks.0.status_code') ?? 0);

                if (! is_array($item)) {
                    /* Provider answered successfully but no trusted business resolved. */
                    $metrics['results'][self::classifyNoResult($taskStatus)] = ($metrics['results'][self::classifyNoResult($taskStatus)] ?? 0) + 1;
                    $this->persistOutcome($location, $competitor, self::classifyNoResult($taskStatus), 'no_provider_result', $cost);

                    continue;
                }

                $facts = $provider->seoFacts($item, [], $cost);
                $verdict = $trust->forCompetitorMatch($location, $competitor['name'], $facts);

                if ($verdict['state'] === LocalSeoIdentityTrustService::CONFLICT) {
                    /* A result existed but failed identity/geography trust. */
                    $metrics['results'][self::RESULT_IDENTITY_REJECTED] = ($metrics['results'][self::RESULT_IDENTITY_REJECTED] ?? 0) + 1;
                    $this->persistOutcome($location, $competitor, self::RESULT_IDENTITY_REJECTED, $verdict['reason'], $cost, $facts);

                    continue;
                }

                $this->persist($location, $competitor, $facts, $verdict, $response);
                $metrics['success']++;
            } catch (Throwable $exception) {
                $metrics['calls']++;
                $metrics['failures']++;

                $result = self::classifyException($exception);
                $metrics['results'][$result] = ($metrics['results'][$result] ?? 0) + 1;

                /* Last-good snapshot stays in place; only freshness/status change. */
                if ($existing !== null) {
                    $existing->update([
                        'provider_status' => 'stale',
                        'failure_reason' => $this->safeReason($exception),
                        'result_class' => $result,
                    ]);
                } else {
                    $this->persistOutcome($location, $competitor, $result, $this->safeReason($exception));
                }

                Log::warning('greplio.local_seo.competitor_enrichment_failed', [
                    'location_id' => $location->id,
                    'competitor' => $competitor['name'],
                    'reason' => $this->safeReason($exception),
                ]);
            }
        }

        return $metrics;
    }

    /**
     * @param  array<string, mixed>  $competitor
     * @param  array<string, mixed>  $facts
     * @param  array{state: string, identifier: string|null, reason: string|null}  $verdict
     * @param  array<string, mixed>  $response
     */
    private function persist(Location $location, array $competitor, array $facts, array $verdict, array $response): void
    {
        LocalSeoCompetitorSnapshot::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'competitor_key' => $competitor['competitor_key'],
        ], [
            'name' => $competitor['name'],
            'cid' => $this->limit($facts['identity']['cid'] ?? null, 255),
            'place_id' => $this->limit($facts['identity']['place_id'] ?? null, 255),
            'recurrence' => $competitor['recurrence'],
            'search_support' => $competitor['search_support'],
            'best_observed_position' => $competitor['best_observed_position'],
            'source' => 'local_visibility',
            'identity_trust' => $verdict['state'],
            'provider_slug' => 'dataforseo',
            'provider_status' => $verdict['state'] === LocalSeoIdentityTrustService::CONFLICT ? 'conflict' : 'ok',
            'result_class' => self::RESULT_SUCCESS,
            'failure_reason' => $verdict['reason'],
            'provider_cost_usd' => $this->providerCost($response),
            'facts' => $facts,
            'primary_category' => $facts['profile']['primary_category'] ?? null,
            'additional_categories' => $facts['profile']['additional_categories'] ?? [],
            'phone' => $this->limit($facts['contact']['phone'] ?? null, 255),
            'website' => $this->limit($facts['contact']['website'] ?? null, 255),
            'booking_url' => $this->limit($facts['contact']['booking_url'] ?? null, 255),
            'description' => $facts['profile']['description'] ?? null,
            'is_claimed' => $facts['profile']['is_claimed'] ?? null,
            'logo_present' => $facts['visual']['logo_present'] ?? null,
            'main_image_present' => $facts['visual']['main_image_present'] ?? null,
            'total_photos' => $facts['visual']['total_photos'] ?? null,
            'rating' => $facts['reputation']['rating'] ?? null,
            'review_count' => $facts['reputation']['review_count'] ?? null,
            'rating_distribution' => $facts['reputation']['rating_distribution'] ?? null,
            'services' => $facts['capabilities']['services'] ?? [],
            'attributes' => $facts['capabilities']['available_attributes'] ?? [],
            'work_hours' => $facts['hours']['work_hours'] ?? null,
            'place_topics' => $facts['customer_language']['place_topics'] ?? [],
            'observed_at' => now(),
            'expires_at' => now()->addDays(self::FRESHNESS_DAYS),
        ]);
    }

    /**
     * @param  array<string, mixed>  $competitor
     */
    private function touchRecurrence(LocalSeoCompetitorSnapshot $snapshot, array $competitor): void
    {
        $snapshot->update([
            'recurrence' => $competitor['recurrence'],
            'search_support' => $competitor['search_support'],
            'best_observed_position' => $competitor['best_observed_position'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    public function providerCost(array $response): ?float
    {
        $cost = data_get($response, 'tasks.0.cost')
            ?? data_get($response, 'cost')
            ?? data_get($response, 'tasks.0.result.0.cost');

        return is_numeric($cost) ? (float) $cost : null;
    }

    /**
     * Provider answered but no usable business: 40102 No Search Results is a
     * truthful NO_MATCH, not a failure.
     */
    private static function classifyNoResult(int $taskStatus): string
    {
        return match ($taskStatus) {
            40102, 40104, 20000 => self::RESULT_NO_MATCH,
            40200, 40201, 40202 => self::RESULT_RATE_LIMITED,
            default => self::RESULT_NO_MATCH,
        };
    }

    private static function classifyException(Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());

        return match (true) {
            str_contains($message, 'no search results') => self::RESULT_NO_MATCH,
            str_contains($message, 'timeout') || str_contains($message, 'timed out') => self::RESULT_TIMEOUT,
            str_contains($message, 'rate limit') || str_contains($message, '402') => self::RESULT_RATE_LIMITED,
            str_contains($message, 'data too long') || str_contains($message, 'sqlstate') => self::RESULT_STORAGE_ERROR,
            default => self::RESULT_PROVIDER_ERROR,
        };
    }

    /**
     * Persist an outcome row without touching last-good metrics.
     *
     * @param  array<string, mixed>  $competitor
     * @param  array<string, mixed>|null  $facts
     */
    private function persistOutcome(Location $location, array $competitor, string $result, ?string $reason, ?float $cost = null, ?array $facts = null): void
    {
        LocalSeoCompetitorSnapshot::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'competitor_key' => $competitor['competitor_key'],
        ], array_filter([
            'name' => $competitor['name'],
            'recurrence' => $competitor['recurrence'],
            'search_support' => $competitor['search_support'],
            'best_observed_position' => $competitor['best_observed_position'],
            'source' => 'local_visibility',
            'identity_trust' => $result === self::RESULT_IDENTITY_REJECTED
                ? LocalSeoIdentityTrustService::CONFLICT
                : LocalSeoIdentityTrustService::INSUFFICIENT,
            'provider_status' => $result,
            'result_class' => $result,
            'failure_reason' => $reason,
            'provider_cost_usd' => $cost,
            'cid' => $this->limit($facts['identity']['cid'] ?? null, 255),
            'place_id' => $this->limit($facts['identity']['place_id'] ?? null, 255),
            'phone' => $this->limit($facts['contact']['phone'] ?? null, 255),
            'website' => $this->limit($facts['contact']['website'] ?? null, 255),
            'booking_url' => $this->limit($facts['contact']['booking_url'] ?? null, 255),
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * Column-width guard: provider URLs can exceed varchar(255); store the
     * truthful prefix instead of losing the whole snapshot.
     */
    private function limit(?string $value, int $length): ?string
    {
        return $value === null ? null : (string) str($value)->limit($length, '');
    }

    private function safeReason(Throwable $exception): string
    {
        return (string) str($exception->getMessage())->limit(120, '')->toString();
    }
}
