<?php

namespace App\Services\ProfileOptimization;

use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProviderCostEvent;
use App\Services\DataForSeo\DataForSeoClient;
use Illuminate\Support\Str;
use Throwable;

class PublicBusinessObservationService
{
    public function __construct(
        private readonly DataForSeoClient $client,
    ) {}

    public function observe(Location $location, ProfileSnapshot $authorized): ProfileSnapshot
    {
        $fresh = $location->profileSnapshots()
            ->where('provider', 'dataforseo')
            ->where('expires_at', '>', now())
            ->latest('captured_at')
            ->first();

        if ($fresh instanceof ProfileSnapshot) {
            return $fresh;
        }

        if (! config('services.profile_optimization.public_observation_enabled', true)) {
            return $this->unresolved($location, 'public_observation_disabled', 'Public observation is disabled.');
        }

        if (! $this->client->isConfigured()) {
            return $this->unresolved($location, 'provider_not_configured', 'DataForSEO credentials are not configured.');
        }

        $name = (string) data_get($authorized->normalized, 'business_name');
        $locality = (string) data_get($authorized->normalized, 'address.locality');
        $region = (string) data_get($authorized->normalized, 'address.administrativeArea');
        $country = (string) data_get($authorized->normalized, 'address.regionCode');
        $locationQuery = $this->dataForSeoLocationName($locality, $region, $country);

        if ($name === '' || $locationQuery === '') {
            return $this->unresolved($location, 'identity_context_missing', 'A reliable public identity search cannot be formed.');
        }

        try {
            $response = $this->client->businessInfoLive($name, $locationQuery);
            $candidates = collect($response['items'])
                ->flatMap(fn (array $item): array => (array) ($item['items'] ?? []))
                ->values()
                ->all();
            $match = $this->match($authorized, $candidates);

            if ($match['status'] !== 'matched') {
                return $this->unresolved(
                    $location,
                    $match['status'],
                    $match['message'],
                    $response['cost_usd'],
                    count($candidates),
                );
            }

            $item = $match['item'];
            $normalized = [
                'business_name' => $item['title'] ?? null,
                'address' => $item['address'] ?? null,
                'address_info' => $item['address_info'] ?? null,
                'category' => $item['category'] ?? null,
                'category_ids' => $item['category_ids'] ?? [],
                'phone' => $item['phone'] ?? null,
                'website' => $item['url'] ?? null,
                'description' => $item['description'] ?? null,
                'work_hours' => data_get($item, 'work_time.work_hours.timetable'),
                'rating' => $item['rating'] ?? null,
                'rating_distribution' => $item['rating_distribution'] ?? null,
                'place_id' => $item['place_id'] ?? null,
                'cid' => $item['cid'] ?? null,
                'feature_id' => $item['feature_id'] ?? null,
                'is_claimed' => $item['is_claimed'] ?? null,
                'total_photos' => $item['total_photos'] ?? null,
                'services' => $item['services'] ?? [],
                'contact_url' => $item['contact_url'] ?? null,
                'book_online_url' => $item['book_online_url'] ?? null,
                'logo' => $item['logo'] ?? null,
                'main_image' => $item['main_image'] ?? null,
                'snippet' => $item['snippet'] ?? null,
                'attributes' => $item['attributes'] ?? null,
                'place_topics' => $item['place_topics'] ?? null,
                'people_also_search' => $item['people_also_search'] ?? null,
                'popular_times' => $item['popular_times'] ?? null,
                'local_business_links' => $item['local_business_links'] ?? null,
                'price_level' => $item['price_level'] ?? null,
                'hotel_rating' => $item['hotel_rating'] ?? null,
                'observed_at' => $item['datetime'] ?? null,
            ];
            $snapshot = $location->profileSnapshots()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'provider' => 'dataforseo',
                'status' => 'completed',
                'identity_match_status' => 'matched',
                'normalized' => $normalized,
                'capability_matrix' => [
                    'business_info_live' => 'available',
                    'identity_match' => $match['method'],
                ],
                'provider_metadata' => [
                    'candidate_count' => count($candidates),
                    'matched_place_id' => $normalized['place_id'],
                    'matched_cid' => $normalized['cid'],
                ],
                'content_hash' => hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR)),
                'captured_at' => now(),
                'expires_at' => now()->addHours(max(1, (int) config('services.profile_optimization.snapshot_ttl_hours', 24))),
                'cost_usd' => $response['cost_usd'],
                'cost_basis' => $response['cost_usd'] === null ? 'price_unknown' : 'provider_reported',
            ]);
            $this->recordCost($location, $snapshot, $response['cost_usd']);

            return $snapshot;
        } catch (ProfileOptimizationException $exception) {
            return $this->unresolved(
                $location,
                $exception->category,
                $exception->getMessage(),
                (float) config('services.dataforseo.business_info_live_cost_usd', 0.0054),
            );
        } catch (Throwable) {
            return $this->unresolved($location, 'provider_unavailable', 'Public observation is temporarily unavailable.');
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array{status: string, message: string, method?: string, item?: array<string, mixed>}
     */
    private function match(ProfileSnapshot $authorized, array $candidates): array
    {
        $knownPlaceId = data_get($authorized->provider_metadata, 'place_id');

        if (filled($knownPlaceId)) {
            $placeMatches = array_values(array_filter(
                $candidates,
                fn (array $item): bool => hash_equals((string) $knownPlaceId, (string) ($item['place_id'] ?? '')),
            ));

            if (count($placeMatches) === 1) {
                return ['status' => 'matched', 'method' => 'place_id', 'message' => '', 'item' => $placeMatches[0]];
            }
        }

        $name = $this->normalizeText((string) data_get($authorized->normalized, 'business_name'));
        $address = $this->normalizeAddress($this->authorizedAddress($authorized));
        $phone = $this->normalizePhone((string) data_get($authorized->normalized, 'primary_phone'));
        $websiteDomain = $this->websiteDomain(data_get($authorized->normalized, 'website'));
        $matches = array_values(array_filter($candidates, function (array $item) use ($name, $address, $phone, $websiteDomain): bool {
            if ($name === '' || $address === '' || $this->normalizeText((string) ($item['title'] ?? '')) !== $name) {
                return false;
            }

            if ($this->normalizeAddress((string) ($item['address'] ?? '')) !== $address) {
                return false;
            }

            $itemPhone = $this->normalizePhone((string) ($item['phone'] ?? ''));
            $itemDomain = $this->websiteDomain($item['url'] ?? null);

            return ($phone !== '' && $itemPhone === $phone)
                || ($websiteDomain !== '' && $itemDomain === $websiteDomain);
        }));

        if (count($matches) === 1) {
            return ['status' => 'matched', 'method' => 'name_address_corroborated', 'message' => '', 'item' => $matches[0]];
        }

        return $matches === []
            ? ['status' => 'unresolved', 'message' => 'No public business matched the authorized identity with corroborating evidence.']
            : ['status' => 'ambiguous', 'message' => 'More than one public business matched the authorized identity.'];
    }

    private function unresolved(
        Location $location,
        string $status,
        string $message,
        ?float $cost = null,
        int $candidateCount = 0,
    ): ProfileSnapshot {
        $snapshot = $location->profileSnapshots()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'provider' => 'dataforseo',
            'status' => 'unavailable',
            'identity_match_status' => $status,
            'normalized' => [],
            'capability_matrix' => ['business_info_live' => $status],
            'provider_metadata' => ['candidate_count' => $candidateCount],
            'content_hash' => hash('sha256', $status.'|'.$message),
            'captured_at' => now(),
            'expires_at' => now()->addHours(6),
            'cost_usd' => $cost,
            'cost_basis' => $cost === null ? 'not_charged' : 'provider_reported',
            'error_code' => $status,
            'error_message' => $message,
        ]);

        if ($cost !== null) {
            $this->recordCost($location, $snapshot, $cost);
        }

        return $snapshot;
    }

    private function recordCost(Location $location, ProfileSnapshot $snapshot, ?float $cost): void
    {
        ProviderCostEvent::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'dataforseo',
            'operation' => 'business_info_live',
            'cost_type' => $cost === null ? 'unknown' : 'provider_reported',
            'amount_usd' => $cost ?? 0,
            'currency' => 'USD',
            'reference' => $snapshot->uuid,
            'metadata' => ['identity_match_status' => $snapshot->identity_match_status],
            'occurred_at' => now(),
        ]);
    }

    private function normalizeText(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? ''));
    }

    private function normalizeAddress(string $value): string
    {
        return $this->normalizeText(str_replace(['USA', 'US'], '', $value));
    }

    private function normalizePhone(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    private function websiteDomain(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        $host = parse_url($value, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower(preg_replace('/^www\./', '', $host) ?? '') : '';
    }

    private function authorizedAddress(ProfileSnapshot $snapshot): string
    {
        $address = (array) data_get($snapshot->normalized, 'address', []);

        return collect([
            implode(' ', (array) ($address['addressLines'] ?? [])),
            $address['locality'] ?? null,
            $address['administrativeArea'] ?? null,
            $address['postalCode'] ?? null,
            $address['regionCode'] ?? null,
        ])->filter()->implode(' ');
    }

    public function countryName(string $country): string
    {
        return mb_strlen($country) === 2 ? \Locale::getDisplayRegion('-'.mb_strtoupper($country), 'en') : $country;
    }

    public function dataForSeoLocationName(string $locality, string $region, string $country): string
    {
        if ($locality === '' || $region === '' || $country === '') {
            return '';
        }

        if (mb_strtoupper($country) !== 'US') {
            // The provider knows countries by name, not by their two-letter code.
            return "{$locality},{$region},{$this->countryName($country)}";
        }

        $states = [
            'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas',
            'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware',
            'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho',
            'IL' => 'Illinois', 'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas',
            'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland',
            'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi',
            'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada',
            'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
            'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma',
            'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina',
            'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah',
            'VT' => 'Vermont', 'VA' => 'Virginia', 'WA' => 'Washington', 'WV' => 'West Virginia',
            'WI' => 'Wisconsin', 'WY' => 'Wyoming', 'DC' => 'District of Columbia',
        ];
        $state = $states[mb_strtoupper($region)] ?? $region;

        return "{$locality},{$state},United States";
    }
}
