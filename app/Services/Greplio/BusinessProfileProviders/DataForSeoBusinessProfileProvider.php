<?php

namespace App\Services\Greplio\BusinessProfileProviders;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\BusinessProfileProviders\Contracts\BusinessProfileProviderInterface;
use App\Services\Greplio\BusinessProfileProviders\Contracts\ProvidesBusinessProfileSyncMetadata;
use App\Services\Greplio\DataForSeoBusinessProfilePingbackUrlService;
use App\Services\Greplio\GoogleMapsCidService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class DataForSeoBusinessProfileProvider implements BusinessProfileProviderInterface, ProvidesBusinessProfileSyncMetadata
{
    private ?string $latestTaskId = null;

    private ?string $latestPingbackUrl = null;

    private ?int $latestStatusCode = null;

    /**
     * @var array<string, mixed>
     */
    private array $latestRequestMetadata = [];

    public function __construct(
        private DataForSeoClient $client,
        private DataForSeoBusinessProfilePingbackUrlService $pingbackUrlService,
        private GoogleMapsCidService $googleMapsCidService,
    ) {}

    public function providerSlug(): string
    {
        return 'dataforseo';
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function fetchProfile(Location $location, ?ExternalLocationIdentity $identity = null, array $options = []): array
    {
        $this->latestTaskId = null;
        $this->latestPingbackUrl = null;
        $this->latestStatusCode = null;
        $this->latestRequestMetadata = [];

        if (filled($options['task_id'] ?? null)) {
            $this->latestTaskId = (string) $options['task_id'];

            $taskResultResponse = $this->client->getGoogleMyBusinessInfoTask($this->latestTaskId);

            if (! $this->taskIsReady($taskResultResponse)) {
                throw new ReviewProviderNotReadyException($this->latestTaskId, 'DataForSEO business profile task is not ready yet.');
            }
        } else {
            $payload = $this->taskPayload($location, $identity, $options);
            $pingbackUrl = $this->pingbackUrlService->pingbackUrl();

            if ($pingbackUrl !== null) {
                $payload['pingback_url'] = $pingbackUrl;
                $this->latestPingbackUrl = $pingbackUrl;
            }

            $taskResponse = $this->client->postGoogleMyBusinessInfoTask([$payload]);
            $this->latestTaskId = $this->extractTaskId($taskResponse);

            if ($this->latestTaskId === null) {
                throw new DataForSeoException('DataForSEO did not return a business profile task id.');
            }

            throw new ReviewProviderNotReadyException($this->latestTaskId, 'DataForSEO business profile task was created and will be fetched asynchronously.');
        }

        $item = $this->extractProfileItem($taskResultResponse);

        if ($item === null) {
            throw new DataForSeoException('DataForSEO did not return business profile data for this location. Check the Google Place ID/CID.');
        }

        return $this->normalizeProfile($item);
    }

    /**
     * @return array<string, mixed>
     */
    public function syncMetadata(): array
    {
        $metadata = $this->latestRequestMetadata;
        $metadata['pingback_configured'] = $this->latestPingbackUrl !== null;

        if ($this->latestPingbackUrl !== null) {
            $metadata['endpoint'] = '/api/greplio/dataforseo/business-profiles/pingback';
            $metadata['pingback_host'] = parse_url($this->latestPingbackUrl, PHP_URL_HOST);
        }

        if ($this->latestStatusCode !== null) {
            $metadata['last_dataforseo_status_code'] = $this->latestStatusCode;
        }

        return [
            'raw_task_id' => $this->latestTaskId,
            'metadata' => $metadata,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function taskPayload(Location $location, ?ExternalLocationIdentity $identity, array $options): array
    {
        $payload = [
            'language_name' => (string) ($options['language_name'] ?? $options['language'] ?? 'English'),
            'location_name' => (string) ($options['location_name'] ?? $this->defaultLocationName($location)),
        ];

        $cid = $identity instanceof ExternalLocationIdentity
            ? $this->googleMapsCidService->numericCidOrNull($identity->cid)
                ?? $this->googleMapsCidService->numericCidOrNull(data_get($identity->metadata, 'cid'))
            : null;

        if ($cid !== null) {
            $this->latestRequestMetadata = [
                'identifier_type' => 'cid',
                'has_cid' => true,
                'has_place_id' => filled($identity?->place_id),
                'location_name' => $payload['location_name'],
            ];

            return $payload + ['keyword' => 'cid:'.$cid];
        }

        if ($identity !== null && filled($identity->place_id)) {
            $this->latestRequestMetadata = [
                'identifier_type' => 'place_id',
                'has_cid' => false,
                'has_place_id' => true,
                'location_name' => $payload['location_name'],
            ];

            return $payload + ['keyword' => 'place_id:'.$identity->place_id];
        }

        if (filled($options['keyword'] ?? null)) {
            $this->latestRequestMetadata = [
                'identifier_type' => 'keyword',
                'has_cid' => false,
                'has_place_id' => false,
                'location_name' => $payload['location_name'],
            ];

            return $payload + ['keyword' => (string) $options['keyword']];
        }

        $this->latestRequestMetadata = [
            'identifier_type' => 'keyword',
            'has_cid' => false,
            'has_place_id' => false,
            'location_name' => $payload['location_name'],
        ];

        return $payload + ['keyword' => $this->keywordForLocation($location)];
    }

    private function defaultLocationName(Location $location): string
    {
        $parts = array_filter([
            $location->city,
            $location->state,
            $location->country,
        ]);

        return $parts === [] ? 'United States' : implode(', ', $parts);
    }

    private function keywordForLocation(Location $location): string
    {
        return implode(' ', array_filter([
            $location->name,
            $location->city,
            $location->state,
        ]));
    }

    private function extractTaskId(array $response): ?string
    {
        $taskId = data_get($response, 'tasks.0.id') ?? data_get($response, 'tasks.0.task_id');

        return filled($taskId) ? (string) $taskId : null;
    }

    private function taskIsReady(array $response): bool
    {
        $topLevelStatusCode = (int) data_get($response, 'status_code', 0);
        $this->latestStatusCode = $topLevelStatusCode;

        if ($topLevelStatusCode === 40401) {
            return false;
        }

        $taskStatusCode = (int) data_get($response, 'tasks.0.status_code', 0);
        $this->latestStatusCode = $taskStatusCode ?: $topLevelStatusCode;

        if ($taskStatusCode === 20000) {
            return true;
        }

        if (in_array($taskStatusCode, [20100, 40401, 40601, 40602], true)) {
            return false;
        }

        throw new DataForSeoException('DataForSEO business profile task failed with status code '.$taskStatusCode.'.');
    }

    private function extractProfileItem(array $response): ?array
    {
        $items = data_get($response, 'tasks.0.result.0.items')
            ?? data_get($response, 'tasks.0.result.items')
            ?? data_get($response, 'tasks.0.result.0')
            ?? null;

        if (is_array($items) && array_is_list($items)) {
            $item = collect($items)->first(fn (mixed $item): bool => is_array($item));

            return is_array($item) ? $item : null;
        }

        return is_array($items) ? $items : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function normalizeProfile(array $item): array
    {
        $categories = $this->categories($item);
        $website = $this->firstFilled($item, ['url', 'website', 'site', 'domain_info.url']);

        return [
            'provider_slug' => $this->providerSlug(),
            'business_name' => $this->firstFilled($item, ['title', 'name', 'business_name']),
            'rating' => $this->floatOrNull($this->firstFilled($item, ['rating.value', 'rating', 'rating_value'])),
            'review_count' => $this->intOrNull($this->firstFilled($item, ['rating.votes_count', 'reviews_count', 'review_count', 'rating_count'])),
            'rating_distribution' => $this->arrayOrNull($this->firstFilled($item, ['rating_distribution', 'rating.distribution', 'rating.rating_distribution'])),
            'primary_category' => $categories[0] ?? $this->firstFilled($item, ['category', 'primary_category']),
            'additional_categories' => array_values(array_slice($categories, 1)),
            'address' => $this->firstFilled($item, ['address', 'full_address', 'location.address']),
            'phone' => $this->firstFilled($item, ['phone', 'phone_number', 'contact.phone']),
            'website' => $website,
            'domain' => $this->domainFromWebsite($website),
            'work_hours' => $this->arrayOrNull($this->firstFilled($item, ['work_hours', 'working_hours', 'hours'])),
            'description' => $this->firstFilled($item, ['description', 'about', 'snippet']),
            'main_image_url' => $this->firstFilled($item, ['main_image', 'main_image_url', 'logo', 'image_url']),
            'total_photos' => $this->intOrNull($this->firstFilled($item, ['total_photos', 'photos_count', 'images_count'])),
            'is_claimed' => $this->boolOrNull($this->firstFilled($item, ['is_claimed', 'claimed', 'is_verified'])),
            'latitude' => $this->coordinateOrNull($this->firstFilled($item, ['latitude', 'gps_coordinates.latitude', 'coordinates.latitude'])),
            'longitude' => $this->coordinateOrNull($this->firstFilled($item, ['longitude', 'gps_coordinates.longitude', 'coordinates.longitude'])),
            'raw_payload' => $item,
            'synced_at' => now(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function categories(array $item): array
    {
        $categories = $this->firstFilled($item, ['categories', 'additional_categories', 'category_ids']);

        if (! is_array($categories)) {
            return [];
        }

        return collect($categories)
            ->map(function (mixed $category): ?string {
                if (is_string($category)) {
                    return $category;
                }

                if (is_array($category)) {
                    return Arr::first([
                        data_get($category, 'title'),
                        data_get($category, 'name'),
                        data_get($category, 'category'),
                    ], fn (mixed $value): bool => filled($value));
                }

                return null;
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $paths
     */
    private function firstFilled(array $item, array $paths): mixed
    {
        foreach ($paths as $path) {
            $value = data_get($item, $path);

            if (filled($value)) {
                return $value;
            }
        }

        return null;
    }

    private function arrayOrNull(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private function coordinateOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function boolOrNull(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    private function domainFromWebsite(mixed $website): ?string
    {
        if (! is_string($website) || blank($website)) {
            return null;
        }

        $host = parse_url($website, PHP_URL_HOST) ?: $website;

        return Str::of((string) $host)->remove('www.')->lower()->toString();
    }
}
