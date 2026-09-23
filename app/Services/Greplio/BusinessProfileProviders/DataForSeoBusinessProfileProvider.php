<?php

namespace App\Services\Greplio\BusinessProfileProviders;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\BusinessProfileProviders\Contracts\BusinessProfileProviderInterface;
use App\Services\Greplio\BusinessProfileProviders\Contracts\ProvidesBusinessProfileRawPayloads;
use App\Services\Greplio\BusinessProfileProviders\Contracts\ProvidesBusinessProfileSyncMetadata;
use App\Services\Greplio\DataForSeoBusinessProfilePingbackUrlService;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\DataForSeoLocationParameterBuilder;
use App\Services\Greplio\GoogleMapsCidService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class DataForSeoBusinessProfileProvider implements BusinessProfileProviderInterface, ProvidesBusinessProfileRawPayloads, ProvidesBusinessProfileSyncMetadata
{
    private ?string $latestTaskId = null;

    private ?string $latestPingbackUrl = null;

    private ?int $latestStatusCode = null;

    private ?string $latestTaskIdSource = null;

    private bool $latestTaskWasCreated = false;

    /**
     * @var array<int, string>
     */
    private array $latestTaskIds = [];

    /**
     * @var array<string, mixed>
     */
    private array $latestRequestMetadata = [];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $latestTaskGetResponse = null;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $latestBusinessProfileResult = null;

    public function __construct(
        private DataForSeoClient $client,
        private DataForSeoBusinessProfilePingbackUrlService $pingbackUrlService,
        private GoogleMapsCidService $googleMapsCidService,
        private DataForSeoDiagnosticsLogger $diagnosticsLogger,
        private DataForSeoLocationParameterBuilder $locationParameterBuilder,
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
        $this->latestTaskIdSource = null;
        $this->latestTaskWasCreated = false;
        $this->latestTaskIds = [];
        $this->latestRequestMetadata = [];
        $this->latestTaskGetResponse = null;
        $this->latestBusinessProfileResult = null;

        if (filled($options['task_id'] ?? null)) {
            $this->latestTaskId = (string) $options['task_id'];

            $taskResultResponse = $this->client->getGoogleMyBusinessInfoTask($this->latestTaskId);
            $this->latestTaskGetResponse = $taskResultResponse;
            $ready = $this->taskIsReady($taskResultResponse);

            $this->diagnosticsLogger->debug('dataforseo.business_profile.task_get.response', [
                'provider_slug' => $this->providerSlug(),
                'endpoint' => '/v3/business_data/google/my_business_info/task_get/'.$this->latestTaskId,
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'sync_run_id' => $options['business_profile_sync_run_id'] ?? null,
                'task_id' => $this->latestTaskId,
                'status_code' => data_get($taskResultResponse, 'status_code'),
                'status_message' => data_get($taskResultResponse, 'status_message'),
                'task_status_code' => data_get($taskResultResponse, 'tasks.0.status_code'),
                'task_status_message' => data_get($taskResultResponse, 'tasks.0.status_message'),
                'result_count' => data_get($taskResultResponse, 'tasks.0.result_count') ?? count((array) data_get($taskResultResponse, 'tasks.0.result', [])),
                'decision' => $ready ? 'completed' : 'not_ready',
            ]);

            if (! $ready) {
                throw new ReviewProviderNotReadyException($this->latestTaskId, 'DataForSEO business profile task is not ready yet.');
            }
        } else {
            $payload = $this->taskPayload($location, $identity, $options);

            if (filled($options['business_profile_sync_run_id'] ?? null)) {
                $payload['tag'] = 'business_profile_sync_run:'.$options['business_profile_sync_run_id'];
            }

            $pingbackUrl = $this->pingbackUrlService->pingbackUrl();

            if ($pingbackUrl !== null) {
                $payload['pingback_url'] = $pingbackUrl;
                $this->latestPingbackUrl = $pingbackUrl;
            }

            $this->diagnosticsLogger->debug('dataforseo.business_profile.task_post.request', [
                'provider_slug' => $this->providerSlug(),
                'endpoint' => '/v3/business_data/google/my_business_info/task_post',
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'identity_id' => $identity?->id,
                'identifier_type' => $this->latestRequestMetadata['identifier_type'] ?? null,
                'has_cid' => (bool) ($this->latestRequestMetadata['has_cid'] ?? false),
                'has_place_id' => (bool) ($this->latestRequestMetadata['has_place_id'] ?? false),
                'uses_pingback' => $pingbackUrl !== null,
                'pingback_configured' => $pingbackUrl !== null,
                'pingback_url' => $this->diagnosticsLogger->pingbackUrlSummary($pingbackUrl),
                'payload' => $this->payloadSummary($payload),
            ]);

            $taskResponse = $this->client->postGoogleMyBusinessInfoTask([$payload]);
            $this->latestTaskWasCreated = true;
            $this->latestTaskIds = $this->extractTaskIds($taskResponse);
            $extractedTaskId = $this->extractTaskId($taskResponse);
            $extractedTaskIdSource = $extractedTaskId === null ? null : 'tasks.0.id';

            $this->diagnosticsLogger->debug('dataforseo.business_profile.task_post.response', [
                'provider_slug' => $this->providerSlug(),
                'endpoint' => '/v3/business_data/google/my_business_info/task_post',
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'response_summary' => $this->diagnosticsLogger->taskPostResponseSummary(
                    $taskResponse,
                    $extractedTaskId,
                    $extractedTaskIdSource,
                ),
                'decision' => $this->taskPostAccepted($taskResponse) ? 'created' : 'rejected',
            ]);

            if (! $this->taskPostAccepted($taskResponse)) {
                $this->latestTaskId = null;
                $this->latestTaskIdSource = null;
                $this->latestStatusCode = (int) data_get($taskResponse, 'tasks.0.status_code', data_get($taskResponse, 'status_code', 0));

                throw new DataForSeoException($this->safeTaskRejectedMessage($taskResponse));
            }

            $this->latestTaskId = $extractedTaskId;
            $this->latestTaskIdSource = $extractedTaskIdSource;

            if ($this->latestTaskId === null) {
                throw new DataForSeoException('DataForSEO did not return a business profile task id.');
            }

            throw new ReviewProviderNotReadyException($this->latestTaskId, 'DataForSEO business profile task was created and will be fetched asynchronously.');
        }

        $item = $this->extractProfileItem($taskResultResponse);
        $this->latestBusinessProfileResult = $item;

        if ($item === null) {
            throw new DataForSeoException('DataForSEO did not return business profile data for this location. Check the Google Place ID/CID.');
        }

        return $this->normalizeProfile($item);
    }

    public function latestBusinessProfileTaskGetResponse(): ?array
    {
        return $this->latestTaskGetResponse;
    }

    public function latestBusinessProfileResult(): ?array
    {
        return $this->latestBusinessProfileResult;
    }

    /**
     * @return array<string, mixed>
     */
    public function syncMetadata(): array
    {
        $metadata = $this->latestRequestMetadata;

        if ($this->latestTaskWasCreated) {
            $metadata['pingback_configured'] = $this->latestPingbackUrl !== null;
            $metadata['task_ids'] = $this->latestTaskIds;
            $metadata['extracted_task_id_source'] = $this->latestTaskIdSource;
        }

        if ($this->latestTaskWasCreated && $this->latestPingbackUrl !== null) {
            $metadata['uses_pingback'] = true;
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
        $locationPayload = $this->locationParameterBuilder->payload($location, $options);
        $locationMetadata = $this->locationParameterBuilder->metadata($locationPayload);
        $payload = $locationPayload + [
            'language_name' => (string) ($options['language_name'] ?? $options['language'] ?? 'English'),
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
            ] + $locationMetadata;

            return $payload + ['keyword' => 'cid:'.$cid];
        }

        if ($identity !== null && filled($identity->place_id)) {
            $this->latestRequestMetadata = [
                'identifier_type' => 'place_id',
                'has_cid' => false,
                'has_place_id' => true,
            ] + $locationMetadata;

            return $payload + ['keyword' => 'place_id:'.$identity->place_id];
        }

        if (filled($options['keyword'] ?? null)) {
            $this->latestRequestMetadata = [
                'identifier_type' => 'keyword',
                'has_cid' => false,
                'has_place_id' => false,
            ] + $locationMetadata;

            return $payload + ['keyword' => (string) $options['keyword']];
        }

        $this->latestRequestMetadata = [
            'identifier_type' => 'keyword',
            'has_cid' => false,
            'has_place_id' => false,
        ] + $locationMetadata;

        return $payload + ['keyword' => $this->keywordForLocation($location)];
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
        $taskId = data_get($response, 'tasks.0.id');

        return filled($taskId) ? (string) $taskId : null;
    }

    /**
     * @return array<int, string>
     */
    private function extractTaskIds(array $response): array
    {
        return collect(data_get($response, 'tasks', []))
            ->filter(fn (mixed $task): bool => is_array($task) && filled(data_get($task, 'id')))
            ->map(fn (array $task): string => (string) data_get($task, 'id'))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payloadSummary(array $payload): array
    {
        return [
            'language_name' => $payload['language_name'] ?? null,
            'location_name' => $payload['location_name'] ?? null,
            'location_parameter_type' => $this->locationParameterBuilder->metadata($payload)['location_parameter_type'],
            'location_coordinate_present' => array_key_exists('location_coordinate', $payload),
            'keyword_prefix' => is_string($payload['keyword'] ?? null) && str_contains((string) $payload['keyword'], ':')
                ? Str::before((string) $payload['keyword'], ':')
                : 'keyword',
            'has_pingback_url' => array_key_exists('pingback_url', $payload),
            'has_tag' => array_key_exists('tag', $payload),
        ];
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

    private function taskPostAccepted(array $response): bool
    {
        return (int) data_get($response, 'tasks.0.status_code', 0) === 20100;
    }

    private function safeTaskRejectedMessage(array $response): string
    {
        $statusCode = (int) data_get($response, 'tasks.0.status_code', 0);
        $statusMessage = (string) data_get($response, 'tasks.0.status_message', '');

        if ($statusCode === 40501 || str($statusMessage)->lower()->contains('location')) {
            return 'DataForSEO rejected the task: Invalid location parameter.';
        }

        return 'DataForSEO rejected the task.';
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
            'work_hours' => $this->arrayOrNull($this->firstFilled($item, ['work_hours', 'working_hours', 'hours', 'work_time.work_hours'])),
            'description' => $this->firstFilled($item, ['description', 'about', 'snippet']),
            'main_image_url' => $this->firstFilled($item, ['main_image', 'main_image_url', 'logo', 'image_url']),
            'total_photos' => $this->intOrNull($this->firstFilled($item, ['total_photos', 'photos_count', 'images_count'])),
            'is_claimed' => $this->boolOrNull($this->firstFilled($item, ['is_claimed', 'claimed', 'is_verified'])),
            'latitude' => $this->coordinateOrNull($this->firstFilled($item, ['latitude', 'gps_coordinates.latitude', 'coordinates.latitude'])),
            'longitude' => $this->coordinateOrNull($this->firstFilled($item, ['longitude', 'gps_coordinates.longitude', 'coordinates.longitude'])),
            'raw_payload' => $item,
            'seo_facts' => $this->seoFacts($item, $categories),
            'synced_at' => now(),
        ];
    }

    /**
     * Step 36B — normalized customer-useful facts from the same
     * my_business_info item. Everything here tolerates missing or
     * category-specific fields; nothing is invented.
     *
     * @param  array<int, string>  $categories
     * @return array<string, mixed>
     */
    public function seoFacts(array $item, array $categories = [], ?float $providerCostUsd = null): array
    {
        $attributes = (array) $this->firstFilled($item, [
            'attributes.available_attributes',
            'attributes',
            'available_attributes',
        ]);

        $unavailableAttributes = (array) $this->firstFilled($item, [
            'attributes.unavailable_attributes',
        ]);

        $logo = $this->firstFilled($item, ['logo']);
        $mainImage = $this->firstFilled($item, ['main_image']);
        $services = $this->firstFilled($item, ['services']);

        return [
            'identity' => [
                'cid' => $this->stringOrNull($this->firstFilled($item, ['cid'])),
                'place_id' => $this->stringOrNull($this->firstFilled($item, ['place_id'])),
                'feature_id' => $this->stringOrNull($this->firstFilled($item, ['feature_id'])),
                'title' => $this->stringOrNull($this->firstFilled($item, ['title', 'original_title'])),
                'original_title' => $this->stringOrNull($this->firstFilled($item, ['original_title'])),
            ],
            'contact' => [
                'phone' => $this->stringOrNull($this->firstFilled($item, ['phone'])),
                'website' => $this->stringOrNull($this->firstFilled($item, ['url', 'website'])),
                'contact_url' => $this->stringOrNull($this->firstFilled($item, ['contact_url'])),
                'booking_url' => $this->stringOrNull($this->firstFilled($item, ['book_online_url', 'booking_url'])),
                'domain' => $this->stringOrNull($this->firstFilled($item, ['domain'])),
            ],
            'profile' => [
                'description' => $this->stringOrNull($this->firstFilled($item, ['description'])),
                'primary_category' => $categories[0] ?? $this->stringOrNull($this->firstFilled($item, ['category'])),
                'additional_categories' => array_values(array_slice($categories, 1)),
                'category_ids' => array_values(array_filter((array) $this->firstFilled($item, ['category_ids']), 'is_string')),
                'is_claimed' => $this->boolOrNull($this->firstFilled($item, ['is_claimed'])),
            ],
            'hours' => [
                'work_hours' => $this->arrayOrNull($this->firstFilled($item, ['work_time.work_hours', 'work_hours'])),
                'current_status' => $this->stringOrNull($this->firstFilled($item, ['work_time.current_status', 'current_status'])),
                'popular_times' => $this->arrayOrNull($this->firstFilled($item, ['popular_times'])),
            ],
            'visual' => [
                'logo_present' => filled($logo),
                'main_image_present' => filled($mainImage),
                'total_photos' => $this->intOrNull($this->firstFilled($item, ['total_photos'])),
            ],
            'capabilities' => [
                'services' => $this->serviceNames($services),
                'available_attributes' => $this->attributeNames($attributes),
                'unavailable_attributes' => $this->attributeNames($unavailableAttributes),
            ],
            'reputation' => [
                'rating' => $this->floatOrNull($this->firstFilled($item, ['rating.value'])),
                'review_count' => $this->intOrNull($this->firstFilled($item, ['rating.votes_count'])),
                'rating_distribution' => $this->arrayOrNull($this->firstFilled($item, ['rating_distribution'])),
            ],
            'customer_language' => [
                'place_topics' => $this->placeTopics($this->firstFilled($item, ['place_topics'])),
            ],
            'geography' => [
                'address' => $this->stringOrNull($this->firstFilled($item, ['address'])),
                'address_info' => $this->arrayOrNull($this->firstFilled($item, ['address_info'])),
                'latitude' => $this->coordinateOrNull($this->firstFilled($item, ['latitude'])),
                'longitude' => $this->coordinateOrNull($this->firstFilled($item, ['longitude'])),
            ],
            'related' => [
                /* Stored as RELATED_BUSINESSES evidence. Never canonical competitors. */
                'people_also_search' => $this->relatedBusinesses($this->firstFilled($item, ['people_also_search'])),
                'local_business_links' => $this->arrayOrNull($this->firstFilled($item, ['local_business_links'])),
            ],
            'observation' => [
                'observed_at' => now()->toIso8601String(),
                'provider' => $this->providerSlug(),
                'provider_cost_usd' => $providerCostUsd,
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    private function serviceNames(mixed $services): array
    {
        if (! is_array($services)) {
            return [];
        }

        return collect($services)
            ->map(fn (mixed $service): ?string => is_string($service)
                ? $service
                : $this->stringOrNull(data_get($service, 'name') ?? data_get($service, 'title')))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function attributeNames(mixed $attributes): array
    {
        if (! is_array($attributes)) {
            return [];
        }

        $names = [];

        foreach ($attributes as $key => $value) {
            if (is_string($key)) {
                $names[] = $key;

                continue;
            }

            if (is_string($value)) {
                $names[] = $value;
            }
        }

        return array_values(array_unique(array_filter($names)));
    }

    /**
     * @return array<int, string>
     */
    private function placeTopics(mixed $topics): array
    {
        if (! is_array($topics)) {
            return [];
        }

        return collect($topics)
            ->map(function (mixed $topic): ?string {
                if (is_string($topic)) {
                    return $topic;
                }

                return $this->stringOrNull(data_get($topic, 'title') ?? data_get($topic, 'name') ?? data_get($topic, 'keyword'));
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function relatedBusinesses(mixed $related): array
    {
        if (! is_array($related)) {
            return [];
        }

        return collect($related)
            ->filter(fn (mixed $row): bool => is_array($row))
            ->map(fn (array $row): array => [
                'title' => $this->stringOrNull(data_get($row, 'title') ?? data_get($row, 'name')),
                'cid' => $this->stringOrNull(data_get($row, 'cid')),
                'place_id' => $this->stringOrNull(data_get($row, 'place_id')),
                'rating' => $this->floatOrNull(data_get($row, 'rating.value') ?? data_get($row, 'rating')),
            ])
            ->values()
            ->all();
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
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
