<?php

namespace App\Console\Commands;

use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\LocalSeoCompetitorSnapshot;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\DataForSeoLocationParameterBuilder;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\LocalSeo\LocalSeoCompetitorEnrichmentService;
use App\Services\LocalSeo\LocalSeoIdentityTrustService;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Throwable;

/**
 * Step 36B — bounded Local SEO enrichment (owner profile + recurring
 * competitors). Live provider calls only; no AI, hard call budget, cost logged.
 */
class GreplioLocalSeoEnrichCommand extends Command
{
    protected $signature = 'greplio:local-seo:enrich
        {--tenant-id=2 : Tenant to enrich}
        {--max-owner-calls=5 : Maximum owner profile live calls}
        {--max-competitor-calls=15 : Maximum competitor profile live calls}
        {--location-id= : Limit to one location}
        {--force : Refresh even when a fresh snapshot exists}
        {--json : Print the machine-readable result}';

    protected $description = 'Enrich owner + recurring competitor profiles through the existing DataForSEO provider. Bounded, cost-logged, read-only for manager state.';

    public function handle(): int
    {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));

        if ($tenant === null) {
            $this->error('Tenant not found.');

            return self::FAILURE;
        }

        $maxOwner = max(0, (int) $this->option('max-owner-calls'));
        $maxCompetitor = max(0, (int) $this->option('max-competitor-calls'));
        $force = (bool) $this->option('force');

        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when(filled($this->option('location-id')), fn ($query) => $query->whereKey((int) $this->option('location-id')))
            ->orderBy('id')
            ->get();

        $client = app(DataForSeoClient::class);
        $provider = app(DataForSeoBusinessProfileProvider::class);
        $trust = app(LocalSeoIdentityTrustService::class);
        $competitors = app(LocalSeoCompetitorEnrichmentService::class);

        $result = [
            'tenant' => $tenant->uuid,
            'owner_calls' => 0,
            'owner_success' => 0,
            'owner_failures' => 0,
            'owner_reuses' => 0,
            'competitor_calls' => 0,
            'competitor_reuses' => 0,
            'competitor_success' => 0,
            'competitor_failures' => 0,
            'competitor_results' => [],
            'cost_usd' => 0.0,
            'latency_ms' => 0,
            'locations' => [],
        ];

        foreach ($locations as $location) {
            $identity = ExternalLocationIdentity::query()
                ->where('location_id', $location->id)
                ->whereNotNull('place_id')
                ->first();

            $locationResult = [
                'location_id' => $location->id,
                'location' => $location->name,
                'identity' => $identity === null ? 'missing' : 'place_id',
                'owner_status' => 'skipped',
                'owner_trust' => null,
                'competitors' => [],
            ];

            if ($identity !== null && $result['owner_calls'] < $maxOwner) {
                $existing = BusinessProfileSnapshot::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('location_id', $location->id)
                    ->whereNotNull('seo_facts')
                    ->latest('synced_at')
                    ->first();

                $fresh = $existing !== null
                    && $existing->synced_at !== null
                    && $existing->synced_at->greaterThan(now()->subDays(LocalSeoCompetitorEnrichmentService::FRESHNESS_DAYS));

                if ($fresh && ! $force) {
                    $result['owner_reuses']++;
                    $locationResult['owner_status'] = 'reused';
                } else {
                    $started = microtime(true);

                    try {
                        $response = $client->postGoogleMyBusinessInfoLive([array_merge(
                            app(DataForSeoLocationParameterBuilder::class)->payload($location, []),
                            [
                                'keyword' => 'place_id:'.$identity->place_id,
                                'language_name' => (string) config('services.greplio.local_seo.language', 'English'),
                            ],
                        )]);

                        $result['owner_calls']++;
                        $result['latency_ms'] += (int) round((microtime(true) - $started) * 1000);

                        $cost = $competitors->providerCost($response);
                        $result['cost_usd'] += $cost ?? 0.0;

                        $item = data_get($response, 'tasks.0.result.0.items.0');

                        if (! is_array($item)) {
                            throw new \RuntimeException('empty_provider_item');
                        }

                        $normalized = $provider->normalizeProfile($item);
                        $facts = (array) ($normalized['seo_facts'] ?? []);
                        $verdict = $trust->forOwnerProfile($location, $facts);

                        $locationResult['owner_trust'] = $verdict['state'];

                        if ($verdict['state'] === LocalSeoIdentityTrustService::CONFLICT) {
                            /* Conflicting identity: keep the previous facts, spend nothing more. */
                            $locationResult['owner_status'] = 'conflict_blocked';
                        } else {
                            BusinessProfileSnapshot::query()->create(array_merge(
                                Arr::only($normalized, [
                                    'business_name', 'rating', 'review_count', 'rating_distribution',
                                    'primary_category', 'additional_categories', 'address', 'phone',
                                    'website', 'domain', 'work_hours', 'description', 'main_image_url',
                                    'total_photos', 'is_claimed', 'latitude', 'longitude', 'raw_payload', 'seo_facts',
                                ]),
                                [
                                    'tenant_id' => $tenant->id,
                                    'location_id' => $location->id,
                                    'external_location_identity_id' => $identity->id,
                                    'provider_slug' => 'dataforseo',
                                    'synced_at' => now(),
                                ],
                            ));

                            $locationResult['owner_status'] = 'updated';
                            $result['owner_success']++;
                        }
                    } catch (Throwable $exception) {
                        $result['owner_calls']++;
                        $result['owner_failures']++;
                        $locationResult['owner_status'] = 'failed';
                        $locationResult['owner_error'] = (string) str($exception->getMessage())->limit(120, '')->toString();
                    }
                }
            }

            $remaining = max(0, $maxCompetitor - $result['competitor_calls']);

            if ($remaining > 0) {
                $metrics = $competitors->enrichLocation($location, min(3, $remaining), $force);

                $result['competitor_calls'] += $metrics['calls'];
                $result['competitor_reuses'] += $metrics['reuses'];
                $result['competitor_success'] += $metrics['success'];
                $result['competitor_failures'] += $metrics['failures'];

                foreach ((array) ($metrics['results'] ?? []) as $class => $count) {
                    $result['competitor_results'][$class] = ($result['competitor_results'][$class] ?? 0) + $count;
                }
                $result['cost_usd'] += $metrics['cost_usd'];
                $result['latency_ms'] += $metrics['latency_ms'];

                $locationResult['competitors'] = LocalSeoCompetitorSnapshot::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('location_id', $location->id)
                    ->orderByDesc('recurrence')
                    ->get()
                    ->map(fn ($row): array => [
                        'name' => $row->name,
                        'trust' => $row->identity_trust,
                        'recurrence' => $row->recurrence,
                        'rating' => $row->rating,
                        'review_count' => $row->review_count,
                        'photos' => $row->total_photos,
                        'status' => $row->provider_status,
                    ])
                    ->all();
            }

            $result['locations'][] = $locationResult;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->info('owner calls: '.$result['owner_calls'].' (reused: '.$result['owner_reuses'].', success: '.$result['owner_success'].', failed: '.$result['owner_failures'].')');
            $this->info('competitor calls: '.$result['competitor_calls'].' (reused: '.$result['competitor_reuses'].', success: '.$result['competitor_success'].', failed: '.$result['competitor_failures'].')');
            $this->info('provider cost (reported): $'.number_format($result['cost_usd'], 6));
            $this->info('latency: '.$result['latency_ms'].' ms');
        }

        return self::SUCCESS;
    }
}
