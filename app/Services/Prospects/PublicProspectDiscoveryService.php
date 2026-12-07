<?php

namespace App\Services\Prospects;

use App\Models\ProspectEvent;
use App\Models\ProspectSearch;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Str;
use Throwable;

class PublicProspectDiscoveryService
{
    public function __construct(
        private readonly DataForSeoClient $client,
        private readonly MapsUrlParser $maps,
        private readonly ProspectBudgetService $budgets,
        private readonly ProspectProviderCheckpointService $checkpoints,
    ) {}

    public function search(
        ?string $query,
        ?string $city,
        ?string $mapsUrl = null,
        ?string $anonymousSessionId = null,
        bool $internalValidation = false,
        ?string $placeId = null,
    ): ProspectSearch {
        if ($internalValidation) {
            $this->budgets->assertInternalValidationEnabled();
        } else {
            $this->budgets->assertEnabled();
        }
        $parsed = filled($mapsUrl) ? $this->maps->parse((string) $mapsUrl) : null;
        $placeId = trim((string) ($placeId ?: data_get($parsed, 'place_id'))) ?: null;
        $cid = data_get($parsed, 'cid');
        $query = trim((string) ($query ?: data_get($parsed, 'query')));
        $city = trim((string) ($city ?: data_get($parsed, 'city')));
        $identityOnly = $query === ''
            && (filled($placeId) || filled($cid));

        if (! $identityOnly && ($query === '' || ($city === '' && $placeId === null && $cid === null))) {
            throw new ProspectIntelligenceException(
                'search_context_missing',
                'Select a business from the suggestions, or paste a full supported Google Maps listing link.',
            );
        }

        $search = ProspectSearch::query()->create([
            'uuid' => (string) Str::uuid(),
            'query' => $query === '' ? null : mb_substr($query, 0, 200),
            'city' => $city === '' ? null : mb_substr($city, 0, 120),
            'maps_url' => filled($mapsUrl) ? mb_substr((string) $mapsUrl, 0, 2000) : null,
            'anonymous_session_hash' => $anonymousSessionId === null
                ? null
                : hash('sha256', $anonymousSessionId),
            'status' => 'searching',
            'expires_at' => now()->addMinutes(30),
        ]);
        $reference = 'search:'.$search->uuid;

        try {
            $response = $this->checkpoints->run(
                $search,
                null,
                'business_discovery',
                function () use ($identityOnly, $city, $parsed, $placeId, $cid, $query, $reference, $internalValidation): array {
                    $this->budgets->reserve(
                        (float) config('services.prospect_intelligence.estimated_search_cost_usd', 0.012),
                        $reference,
                        internalValidation: $internalValidation,
                    );

                    try {
                        $response = $identityOnly
                            ? $this->client->businessInfoByIdentityLive(
                                $city !== '' ? $city : 'Google Maps listing',
                                $placeId,
                                $cid,
                            )
                            : $this->client->googleMapsLiveAdvanced(
                                $query,
                                $city !== '' ? $city : $query,
                                depth: (int) config('services.prospect_intelligence.search_limit', 8),
                                coordinates: data_get($parsed, 'coordinates'),
                            );
                        $this->budgets->settle($reference, $response['cost_usd'] ?? null);

                        return $response;
                    } catch (Throwable $exception) {
                        $this->budgets->settle($reference, null);

                        throw $exception;
                    }
                },
            );
            $candidates = $identityOnly
                ? $this->identityCandidates(
                    $response['items'],
                    $city,
                    $placeId,
                    $cid,
                )
                : $this->candidates($response['items'], $query, $city);

            if ($candidates === []) {
                $search->forceFill([
                    'status' => 'unresolved',
                    'error_code' => 'no_public_match',
                    'error_message' => 'No public businesses matched that search.',
                ])->save();
            } else {
                $search->forceFill([
                    'status' => 'completed',
                    'candidates' => $candidates,
                    'source_metadata' => [
                        'provider' => 'dataforseo',
                        'operation' => $identityOnly ? 'my_business_info_live' : 'google_maps_live_advanced',
                        'observed_at' => now()->toIso8601String(),
                        'result_count' => count($candidates),
                        'cost_usd' => $response['cost_usd'],
                    ],
                    'expires_at' => now()->addHours(1),
                ])->save();
            }
        } catch (Throwable $exception) {
            $search->forceFill([
                'status' => 'failed',
                'error_code' => $exception instanceof ProspectIntelligenceException
                    ? $exception->category
                    : ($exception instanceof ProfileOptimizationException ? $exception->category : 'provider_unavailable'),
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
            ])->save();
            throw new ProspectIntelligenceException(
                $search->error_code,
                $search->error_message ?? 'The business search could not be completed.',
            );
        }

        ProspectEvent::query()->create([
            'prospect_search_id' => $search->getKey(),
            'event' => 'search_completed',
            'metadata' => ['candidate_count' => count((array) $search->candidates)],
        ]);

        return $search->refresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function identityCandidates(
        array $items,
        string $city,
        ?string $expectedPlaceId,
        ?string $expectedCid,
    ): array {
        $item = collect($this->flattenCandidates($items))
            ->first(fn (array $result): bool => filled($result['title'] ?? null));

        if (! is_array($item)) {
            return [];
        }

        $placeMatches = filled($expectedPlaceId)
            && hash_equals((string) $expectedPlaceId, (string) ($item['place_id'] ?? ''));
        $cidMatches = filled($expectedCid)
            && hash_equals((string) $expectedCid, (string) ($item['cid'] ?? ''));

        if (! $placeMatches && ! $cidMatches) {
            return [];
        }

        $key = $this->listingKey($item, (string) $item['title'], (string) ($item['address'] ?? ''));
        $rating = is_array($item['rating'] ?? null) ? $item['rating'] : [];

        return [[
            'key' => $key,
            'name' => mb_substr((string) $item['title'], 0, 200),
            'address' => mb_substr((string) ($item['address'] ?? ''), 0, 300),
            'category' => mb_substr((string) ($item['category'] ?? ''), 0, 120),
            'rating' => is_numeric($rating['value'] ?? null) ? (float) $rating['value'] : null,
            'review_count' => is_numeric($rating['votes_count'] ?? null) ? (int) $rating['votes_count'] : null,
            'place_id' => filled($item['place_id'] ?? null) ? (string) $item['place_id'] : null,
            'cid' => filled($item['cid'] ?? null) ? (string) $item['cid'] : null,
            'location' => $this->location($item),
            'search_context' => ['query' => null, 'city' => $city],
        ]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function candidates(array $items, string $query, string $city): array
    {
        $normalized = [];

        foreach ($this->flattenCandidates($items) as $candidate) {
            if (blank($candidate['title'] ?? null)) {
                continue;
            }

            $key = $this->listingKey(
                $candidate,
                (string) ($candidate['title'] ?? ''),
                (string) ($candidate['address'] ?? ''),
            );
            $rating = is_array($candidate['rating'] ?? null) ? $candidate['rating'] : [];
            $normalized[$key] = [
                'key' => $key,
                'name' => mb_substr((string) $candidate['title'], 0, 200),
                'address' => mb_substr((string) ($candidate['address'] ?? ''), 0, 300),
                'category' => mb_substr((string) ($candidate['category'] ?? ''), 0, 120),
                'rating' => is_numeric($rating['value'] ?? $candidate['rating'] ?? null) ? (float) ($rating['value'] ?? $candidate['rating']) : null,
                'review_count' => is_numeric($rating['votes_count'] ?? $candidate['votes_count'] ?? null)
                    ? (int) ($rating['votes_count'] ?? $candidate['votes_count'])
                    : null,
                'place_id' => filled($candidate['place_id'] ?? null) ? (string) $candidate['place_id'] : null,
                'cid' => filled($candidate['cid'] ?? null) ? (string) $candidate['cid'] : null,
                'location' => $this->location($candidate),
                'search_context' => ['query' => $query, 'city' => $city],
            ];
        }

        return array_slice(array_values($normalized), 0, (int) config('services.prospect_intelligence.search_limit', 8));
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array{latitude: float, longitude: float}|null
     */
    private function location(array $candidate): ?array
    {
        $latitude = data_get($candidate, 'latitude', data_get($candidate, 'location.latitude', data_get($candidate, 'location.lat')));
        $longitude = data_get($candidate, 'longitude', data_get($candidate, 'location.longitude', data_get($candidate, 'location.lng')));

        return is_numeric($latitude) && is_numeric($longitude)
            ? ['latitude' => (float) $latitude, 'longitude' => (float) $longitude]
            : null;
    }

    /**
     * @param  array<int|string, mixed>  $items
     * @return array<int, array<string, mixed>>
     */
    private function flattenCandidates(array $items, int $depth = 0): array
    {
        $candidates = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (filled($item['title'] ?? null)) {
                $candidates[] = $item;

                continue;
            }

            if ($depth < 3) {
                $nested = is_array($item['items'] ?? null)
                    ? (array) $item['items']
                    : (array_is_list($item) ? $item : []);
                $candidates = [...$candidates, ...$this->flattenCandidates($nested, $depth + 1)];
            }
        }

        return $candidates;
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    public function listingKey(array $candidate, string $name, string $address): string
    {
        $identity = filled($candidate['place_id'] ?? null)
            ? 'place:'.(string) $candidate['place_id']
            : (filled($candidate['cid'] ?? null)
                ? 'cid:'.(string) $candidate['cid']
                : 'name:'.$this->normalize($name).'|'.$this->normalize($address));

        return hash('sha256', $identity);
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? ''));
    }
}
