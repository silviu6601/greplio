<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Dto\LocalVisibilityOrigin;
use App\Dto\LocalVisibilityResultData;
use App\Dto\LocalVisibilitySearchData;
use App\Services\Greplio\LocalVisibility\Contracts\LocalVisibilityProvider;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * DataForSEO Google Maps SERP Live Advanced adapter (Step 4A).
 *
 * Endpoint: POST /v3/serp/google/maps/live/advanced. One synchronous call
 * returns up to 100 Google Maps local results for a keyword around a
 * location coordinate ("search this area" semantics), which is the correct
 * deterministic origin for a physical business.
 *
 * Canonical rank: rank_absolute — provider result position in the selected
 * Google Maps local result set. rank_group is preserved in metadata. This is
 * never organic/local-pack rank and never the GBP profile health score.
 *
 * NOT FOUND is real data: when the target is absent from the returned result
 * window the snapshot stores TARGET_FOUND = NO with no fabricated position.
 */
class DataForSeoLocalVisibilityProvider implements LocalVisibilityProvider
{
    private const ENDPOINT = '/v3/serp/google/maps/live/advanced';

    public function __construct(
        private readonly DataForSeoClient $client,
    ) {}

    public function providerSlug(): string
    {
        return 'dataforseo';
    }

    /**
     * Origin selection (Step 4A.1): a search is measured from exactly one
     * deterministic origin. Default = near-premises location coordinate.
     * Market-reference scans use the provider's documented location_name /
     * location_code mechanism instead of a coordinate.
     *
     * @param  array<string, mixed>  $options
     */
    public function search(string $term, float $latitude, float $longitude, array $options = []): LocalVisibilitySearchData
    {
        $zoom = (string) ($options['zoom'] ?? config('services.greplio.local_visibility.maps_live_zoom', '17z'));
        $depth = max(1, (int) ($options['depth'] ?? config('services.greplio.local_visibility.maps_live_depth', 100)));
        $originRole = (string) ($options['origin_role'] ?? 'near_premises');
        $originType = (string) ($options['origin_type'] ?? 'location_coordinate');
        $originLabel = isset($options['origin_label']) && is_string($options['origin_label'])
            ? $options['origin_label']
            : null;
        $locationName = isset($options['location_name']) && is_string($options['location_name'])
            ? $options['location_name']
            : null;
        $locationCode = isset($options['location_code']) && is_numeric($options['location_code'])
            ? (int) $options['location_code']
            : null;
        $isCoordinateOrigin = $locationName === null && $locationCode === null;
        $originLatitude = $isCoordinateOrigin ? $latitude : null;
        $originLongitude = $isCoordinateOrigin ? $longitude : null;

        $payload = [
            'keyword' => $term,
            'search_this_area' => (bool) ($options['search_this_area'] ?? config('services.greplio.local_visibility.search_this_area', true)),
            // Google Maps "search places" mode turns local-intent queries into
            // a single-place lookup; DataForSEO docs recommend disabling it
            // for local-intent keywords so the full local result set returns.
            'search_places' => (bool) ($options['search_places'] ?? config('services.greplio.local_visibility.search_places', false)),
            'depth' => $depth,
            'language_name' => (string) ($options['language_name'] ?? config('services.greplio.local_visibility.language_name', 'English')),
        ];

        if ($locationName !== null) {
            $payload['location_name'] = $locationName;
            $originType = LocalVisibilityOrigin::TYPE_LOCATION_NAME;
        } elseif ($locationCode !== null) {
            $payload['location_code'] = $locationCode;
            $originType = LocalVisibilityOrigin::TYPE_LOCATION_CODE;
        } else {
            $payload['location_coordinate'] = $this->coordinate($latitude, $longitude, $zoom);
            $originType = LocalVisibilityOrigin::TYPE_COORDINATE;
        }

        if (filled($options['tag'] ?? null)) {
            $payload['tag'] = Str::limit((string) $options['tag'], 255);
        }

        try {
            $response = $this->client->postGoogleMapsSerpLiveAdvanced([$payload]);
        } catch (DataForSeoException $exception) {
            throw LocalVisibilityProviderException::provider($exception->getMessage());
        }

        return $this->normalize($response, $term, $originLatitude, $originLongitude, $payload, $originRole, $originType, $originLabel, $locationName, $locationCode);
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $payload
     */
    private function normalize(
        array $response,
        string $term,
        ?float $latitude,
        ?float $longitude,
        array $payload,
        string $originRole,
        string $originType,
        ?string $originLabel,
        ?string $locationName,
        ?int $locationCode,
    ): LocalVisibilitySearchData {
        $task = $this->task($response);
        $result = $this->result($task);
        $items = $this->items($result);
        $searchedAt = $this->dateTime(data_get($result, 'datetime'));

        $results = [];
        foreach ($items as $item) {
            $normalized = $this->normalizeItem($item);
            if ($normalized !== null) {
                $results[] = $normalized;
            }
        }

        usort($results, fn (LocalVisibilityResultData $a, LocalVisibilityResultData $b): int => $a->position <=> $b->position);

        $taskId = data_get($task, 'id');
        $cost = $this->rawFloatOrNull(data_get($task, 'cost') ?? data_get($response, 'cost'));
        $checkUrl = data_get($result, 'check_url');

        return new LocalVisibilitySearchData(
            term: $term,
            originLatitude: $latitude,
            originLongitude: $longitude,
            provider: $this->providerSlug(),
            results: $results,
            originRole: $originRole,
            originType: $originType,
            originLabel: $originLabel,
            originLocationName: $locationName,
            originLocationCode: $locationCode,
            taskId: is_string($taskId) && filled($taskId) ? $taskId : null,
            checkUrl: is_string($checkUrl) && filled($checkUrl) ? $checkUrl : null,
            cost: $cost,
            searchedAt: $searchedAt,
            status: 'success',
        );
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function task(array $response): array
    {
        $tasks = data_get($response, 'tasks');
        if (! is_array($tasks) || $tasks === []) {
            throw LocalVisibilityProviderException::malformed('Provider returned no task for the local visibility request.');
        }

        /** @var array<string, mixed> $task */
        $task = $tasks[0];
        $statusCode = (int) data_get($task, 'status_code', 0);

        if ($statusCode !== 20000) {
            $message = (string) data_get($task, 'status_message', 'Provider did not complete the request.');

            throw LocalVisibilityProviderException::provider($this->safeMessage($message));
        }

        return $task;
    }

    /**
     * @param  array<string, mixed>  $task
     * @return array<string, mixed>
     */
    private function result(array $task): array
    {
        $result = data_get($task, 'result.0');
        if (! is_array($result)) {
            throw LocalVisibilityProviderException::malformed('Provider returned no result block for the local visibility request.');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array<string, mixed>>
     */
    private function items(array $result): array
    {
        $items = data_get($result, 'items');
        if ($items === null) {
            return [];
        }

        if (! is_array($items)) {
            throw LocalVisibilityProviderException::malformed('Provider returned an invalid result items shape.');
        }

        return array_values(array_filter(
            $items,
            fn (mixed $item): bool => is_array($item),
        ));
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function normalizeItem(array $item): ?LocalVisibilityResultData
    {
        $type = (string) data_get($item, 'type', '');
        if (! in_array($type, ['maps_search', 'maps_paid_item'], true)) {
            return null;
        }

        $position = $this->intOrNull(data_get($item, 'rank_absolute') ?? data_get($item, 'rank_group'));
        $title = data_get($item, 'title');

        if ($position === null || ! is_string($title) || blank($title)) {
            return null;
        }

        $rating = data_get($item, 'rating');
        $ratingValue = $this->floatOrNull(is_array($rating) ? data_get($rating, 'value') : $rating);
        $votesCount = $this->intOrNull(is_array($rating) ? data_get($rating, 'votes_count') : null);
        $ratingMax = $this->intOrNull(is_array($rating) ? data_get($rating, 'rating_max') : null);
        $address = $this->address($item);

        return new LocalVisibilityResultData(
            position: $position,
            businessName: $title,
            placeId: $this->stringOrNull(data_get($item, 'place_id')),
            featureId: $this->stringOrNull(data_get($item, 'feature_id')),
            address: $address,
            latitude: $this->floatOrNull(data_get($item, 'latitude')),
            longitude: $this->floatOrNull(data_get($item, 'longitude')),
            ratingValue: $ratingValue,
            ratingMax: $ratingMax,
            votesCount: $votesCount,
            isTarget: false,
            resultType: $type === 'maps_search' ? 'local_search_result' : 'maps_paid_item',
        );
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function address(array $item): ?string
    {
        $address = data_get($item, 'address');
        if (is_string($address) && filled($address)) {
            return $address;
        }

        $info = data_get($item, 'address_info');
        if (is_array($info)) {
            $parts = array_values(array_filter([
                data_get($info, 'address'),
                data_get($info, 'city'),
                data_get($info, 'zip'),
                data_get($info, 'region'),
                data_get($info, 'country_code'),
            ], fn (mixed $value): bool => is_string($value) && filled($value)));

            return $parts === [] ? null : implode(', ', $parts);
        }

        return null;
    }

    private function dateTime(mixed $value): ?string
    {
        if (! is_string($value) || blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function coordinate(float $latitude, float $longitude, string $zoom): string
    {
        $zoomValue = Str::of($zoom)->trim()->lower()->toString();
        if ($zoomValue === '' || is_numeric($zoomValue)) {
            $zoomValue = '17z';
        }

        return $this->formatCoordinate($latitude).','.$this->formatCoordinate($longitude).','.$zoomValue;
    }

    private function formatCoordinate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 7, '.', ''), '0'), '.');
    }

    private function safeMessage(string $message): string
    {
        $login = (string) config('services.dataforseo.login');
        $password = (string) config('services.dataforseo.password');

        return Str::of($message)
            ->replace($login, '[redacted]')
            ->replace($password, '[redacted]')
            ->limit(300)
            ->toString();
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && filled($value) ? $value : null;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private function rawFloatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 6) : null;
    }
}
