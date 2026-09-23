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

    /**
     * @return array{calls: int, reuses: int, success: int, failures: int, cost_usd: float, latency_ms: int}
     */
    public function enrichLocation(
        Location $location,
        int $maxCalls = self::MAX_CALLS_PER_LOCATION,
        bool $force = false,
    ): array {
        $metrics = ['calls' => 0, 'reuses' => 0, 'success' => 0, 'failures' => 0, 'cost_usd' => 0.0, 'latency_ms' => 0];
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

                if (! is_array($item)) {
                    throw new \RuntimeException('empty_provider_item');
                }

                $facts = $provider->seoFacts($item, [], $cost);
                $verdict = $trust->forCompetitorMatch($location, $competitor['name'], $facts);

                $this->persist($location, $competitor, $facts, $verdict, $response);
                $metrics['success']++;
            } catch (Throwable $exception) {
                $metrics['calls']++;
                $metrics['failures']++;

                /* Last-good snapshot stays in place; only freshness/status change. */
                if ($existing !== null) {
                    $existing->update([
                        'provider_status' => 'stale',
                        'failure_reason' => $this->safeReason($exception),
                    ]);
                } else {
                    $this->persistFailure($location, $competitor, $this->safeReason($exception));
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
            'cid' => $facts['identity']['cid'] ?? null,
            'place_id' => $facts['identity']['place_id'] ?? null,
            'recurrence' => $competitor['recurrence'],
            'search_support' => $competitor['search_support'],
            'best_observed_position' => $competitor['best_observed_position'],
            'source' => 'local_visibility',
            'identity_trust' => $verdict['state'],
            'provider_slug' => 'dataforseo',
            'provider_status' => $verdict['state'] === LocalSeoIdentityTrustService::CONFLICT ? 'conflict' : 'ok',
            'failure_reason' => $verdict['reason'],
            'provider_cost_usd' => $this->providerCost($response),
            'facts' => $facts,
            'primary_category' => $facts['profile']['primary_category'] ?? null,
            'additional_categories' => $facts['profile']['additional_categories'] ?? [],
            'phone' => $facts['contact']['phone'] ?? null,
            'website' => $facts['contact']['website'] ?? null,
            'booking_url' => $facts['contact']['booking_url'] ?? null,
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
    private function persistFailure(Location $location, array $competitor, string $reason): void
    {
        LocalSeoCompetitorSnapshot::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'competitor_key' => $competitor['competitor_key'],
        ], [
            'name' => $competitor['name'],
            'recurrence' => $competitor['recurrence'],
            'search_support' => $competitor['search_support'],
            'best_observed_position' => $competitor['best_observed_position'],
            'source' => 'local_visibility',
            'identity_trust' => LocalSeoIdentityTrustService::INSUFFICIENT,
            'provider_status' => 'failed',
            'failure_reason' => $reason,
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

    private function safeReason(Throwable $exception): string
    {
        return (string) str($exception->getMessage())->limit(120, '')->toString();
    }
}
