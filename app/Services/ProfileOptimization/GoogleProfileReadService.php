<?php

namespace App\Services\ProfileOptimization;

use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProviderCostEvent;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\ProfileAudit\ProfileCapabilityDriftService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class GoogleProfileReadService
{
    private const LOCATION_FIELDS = [
        'name',
        'languageCode',
        'storeCode',
        'title',
        'phoneNumbers',
        'categories',
        'storefrontAddress',
        'websiteUri',
        'regularHours',
        'specialHours',
        'serviceArea',
        'labels',
        'adWordsLocationExtensions',
        'latlng',
        'openInfo',
        'metadata',
        'profile',
        'relationshipData',
        'moreHours',
        'serviceItems',
    ];

    public function __construct(
        private readonly BundleSocialClient $client,
        private readonly ProfileCapabilityDriftService $drift,
    ) {}

    public function freshSnapshot(Location $location, bool $force = false): ProfileSnapshot
    {
        if (! $force) {
            $existing = $location->profileSnapshots()
                ->where('provider', 'bundle_social')
                ->where('status', '!=', 'failed')
                ->where('expires_at', '>', now())
                ->latest('captured_at')
                ->first();

            if ($existing instanceof ProfileSnapshot) {
                return $existing;
            }
        }

        return $this->refresh($location, force: true);
    }

    public function refresh(Location $location, bool $force = false): ProfileSnapshot
    {
        if (! filled($location->bundle_team_id) || ! filled($location->google_location_id)) {
            throw new ProfileOptimizationException(
                'location_disconnected',
                'The Google business is not connected.',
            );
        }

        if (! $force) {
            $cached = $location->profileSnapshots()
                ->where('provider', 'bundle_social')
                ->where('status', '!=', 'failed')
                ->where('expires_at', '>', now())
                ->latest('captured_at')
                ->first();

            if ($cached instanceof ProfileSnapshot) {
                return $cached;
            }
        }

        $lock = Cache::lock('profile-read:'.$location->getKey(), 60);

        if (! $lock->get()) {
            throw new ProfileOptimizationException(
                'overlapping_audit',
                'A profile review is already running for this business.',
            );
        }

        try {
            $previous = $location->profileSnapshots()
                ->where('provider', 'bundle_social')
                ->where('status', '!=', 'failed')
                ->latest('captured_at')
                ->first();
            $captured = $this->capture(
                (string) $location->bundle_team_id,
                is_array($previous?->normalized) ? (array) $previous->normalized : null,
            );

            if ($captured['normalized'] === null) {
                return $this->persistFailure($location, $captured['capabilities'], $captured['errors']);
            }

            $snapshot = $location->profileSnapshots()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'provider' => 'bundle_social',
                'status' => $captured['is_partial'] ? 'partial' : 'completed',
                'identity_match_status' => 'verified',
                'normalized' => $captured['normalized'],
                'capability_matrix' => $captured['capabilities'],
                'provider_metadata' => $captured['provider_metadata'],
                'content_hash' => $this->contentHash($captured['normalized']),
                'captured_at' => now(),
                'expires_at' => now()->addHours(max(1, (int) config('services.profile_optimization.snapshot_ttl_hours', 24))),
                'cost_usd' => 0,
                'cost_basis' => 'no_charge',
                'error_code' => $captured['is_partial'] ? 'partial_capabilities' : null,
                'error_message' => $captured['is_partial'] ? 'Some optional profile capabilities could not be read.' : null,
            ]);

            ProviderCostEvent::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'provider' => 'bundle_social',
                'operation' => 'google_profile_read',
                'cost_type' => 'no_charge',
                'amount_usd' => 0,
                'currency' => 'USD',
                'reference' => $snapshot->uuid,
                'metadata' => ['capability_errors' => array_keys($captured['errors'])],
                'occurred_at' => now(),
            ]);

            return $snapshot;
        } finally {
            $lock->release();
        }
    }

    /**
     * Read an authorized Google Business Profile for a connected free audit
     * without persisting a customer-owned Location or tenant record.
     *
     * @param  array{id: string, name: string, address: ?string}  $channel
     */
    public function transientSnapshot(string $teamId, array $channel): ProfileSnapshot
    {
        $captured = $this->capture($teamId, observeDrift: false);

        if ($captured['normalized'] === null) {
            return new ProfileSnapshot([
                'uuid' => (string) Str::uuid(),
                'provider' => 'bundle_social',
                'status' => 'failed',
                'identity_match_status' => 'unresolved',
                'normalized' => [],
                'capability_matrix' => $captured['capabilities'],
                'provider_metadata' => [],
                'content_hash' => hash('sha256', json_encode($captured['errors'], JSON_THROW_ON_ERROR)),
                'captured_at' => now(),
                'expires_at' => now()->addDay(),
                'cost_usd' => 0,
                'cost_basis' => 'no_charge',
                'error_code' => 'location_read_failed',
                'error_message' => 'The connected Google profile could not be read.',
            ]);
        }

        $normalized = $captured['normalized'];
        $normalized['business_name'] = filled($channel['name'] ?? null)
            ? (string) $channel['name']
            : data_get($normalized, 'business_name');

        return new ProfileSnapshot([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bundle_social',
            'status' => $captured['is_partial'] ? 'partial' : 'completed',
            'identity_match_status' => 'verified',
            'normalized' => $normalized,
            'capability_matrix' => $captured['capabilities'],
            'provider_metadata' => $captured['provider_metadata'],
            'content_hash' => $this->contentHash($normalized),
            'captured_at' => now(),
            'expires_at' => now()->addHours(max(1, (int) config('services.profile_optimization.snapshot_ttl_hours', 24))),
            'cost_usd' => 0,
            'cost_basis' => 'no_charge',
            'error_code' => $captured['is_partial'] ? 'partial_capabilities' : null,
            'error_message' => $captured['is_partial'] ? 'Some optional profile capabilities could not be read.' : null,
        ]);
    }

    /**
     * @return array{
     *     normalized: array<string, mixed>|null,
     *     capabilities: array<string, mixed>,
     *     errors: array<string, string>,
     *     provider_metadata: array<string, mixed>,
     *     is_partial: bool
     * }
     */
    private function capture(string $teamId, ?array $previousNormalized = null, bool $observeDrift = true): array
    {
        $capabilities = [];
        $errors = [];
        $locationData = $this->read(
            'location',
            fn (): array => $this->client->getGoogleBusinessLocation($teamId, self::LOCATION_FIELDS),
            $capabilities,
            $errors,
        );

        if ($locationData === null) {
            return [
                'normalized' => null,
                'capabilities' => $capabilities,
                'errors' => $errors,
                'provider_metadata' => [],
                'is_partial' => true,
            ];
        }

        $regionCode = (string) data_get($locationData, 'storefrontAddress.regionCode', 'US');
        $languageCode = (string) data_get($locationData, 'languageCode', 'en');
        $primaryCategoryName = data_get($locationData, 'categories.primaryCategory.name');
        $attributes = $this->read(
            'current_attributes',
            fn (): array => $this->client->getGoogleBusinessAttributes($teamId),
            $capabilities,
            $errors,
        );
        $availableAttributes = $this->availableAttributeCatalogue(
            $teamId,
            $languageCode,
            $regionCode,
            $capabilities,
            $errors,
        );
        $serviceList = $this->read(
            'service_list',
            fn (): array => $this->client->getGoogleBusinessServiceList($teamId),
            $capabilities,
            $errors,
        );
        $media = $this->mediaCatalogue($teamId, $capabilities, $errors);
        $foodMenus = data_get($locationData, 'metadata.canHaveFoodMenus') === true
            ? $this->read(
                'food_menus',
                fn (): array => $this->client->getGoogleBusinessFoodMenus($teamId),
                $capabilities,
                $errors,
            )
            : null;
        $categoryValidation = is_string($primaryCategoryName) && $primaryCategoryName !== ''
            ? $this->read(
                'available_categories',
                fn (): array => $this->client->getGoogleBusinessAvailableCategories(
                    $teamId,
                    $regionCode,
                    $languageCode,
                    names: [$primaryCategoryName],
                ),
                $capabilities,
                $errors,
            )
            : null;
        $previousMonth = now()->subMonthNoOverflow()->startOfMonth()->format('Y-m');
        $searchKeywords = $this->read(
            'search_keywords',
            fn (): array => $this->client->getGoogleBusinessSearchKeywords(
                $teamId,
                $previousMonth,
                $previousMonth,
            ),
            $capabilities,
            $errors,
        );
        $placeActions = $this->read(
            'place_actions',
            fn (): array => $this->client->getGoogleBusinessPlaceActionLinks($teamId),
            $capabilities,
            $errors,
        );

        // Performance is optional: a provider that does not keep it leaves the profile read complete.
        $optional = [];
        $performance = $this->read(
            'performance',
            fn (): array => $this->client->getGoogleBusinessPerformance($teamId),
            $capabilities,
            $optional,
        );

        $normalized = $this->normalize(
            $locationData,
            $attributes,
            $availableAttributes,
            $serviceList,
            $media,
            $foodMenus,
            $categoryValidation,
            $searchKeywords,
            $placeActions,
        );
        $normalized['performance'] = $this->performanceSummary($performance);
        $this->addFieldCapabilities($normalized, $capabilities, $locationData);
        $normalized['field_observations'] = $this->fieldObservations($locationData, $capabilities);
        $normalized['attribute_catalog_complete'] = data_get($capabilities, 'available_attributes_pagination') === 'complete';
        if ($observeDrift) {
            $this->drift->observe(
                current: array_values((array) data_get($availableAttributes, 'attributeMetadata', data_get($availableAttributes, 'attributes', []))),
                previous: $previousNormalized === null
                    ? []
                    : array_values((array) data_get($previousNormalized, 'available_attributes', [])),
                category: $primaryCategoryName,
                region: $regionCode,
                language: $languageCode,
            );
        }

        return [
            'normalized' => $normalized,
            'capabilities' => $capabilities,
            'errors' => $errors,
            'provider_metadata' => [
                'location_name' => data_get($locationData, 'name'),
                'place_id' => data_get($locationData, 'metadata.placeId'),
                'metadata' => [
                    'can_modify_service_list' => data_get($locationData, 'metadata.canModifyServiceList'),
                    'can_have_food_menus' => data_get($locationData, 'metadata.canHaveFoodMenus'),
                    'place_id_present' => filled(data_get($locationData, 'metadata.placeId')),
                ],
            ],
            'is_partial' => $errors !== [],
        ];
    }

    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    private function read(string $key, callable $callback, array &$capabilities, array &$errors): ?array
    {
        try {
            $data = $callback();
            $capabilities[$key] = 'available';

            return $data;
        } catch (BundleSocialException $exception) {
            $state = $this->exceptionState($exception);
            $capabilities[$key] = $state;
            $errors[$key] = $state;

            return null;
        } catch (Throwable) {
            $capabilities[$key] = 'failed';
            $errors[$key] = 'failed';

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, string>  $errors
     */
    private function persistFailure(Location $location, array $capabilities, array $errors): ProfileSnapshot
    {
        return $location->profileSnapshots()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'provider' => 'bundle_social',
            'status' => 'failed',
            'identity_match_status' => 'unresolved',
            'normalized' => [],
            'capability_matrix' => $capabilities,
            'provider_metadata' => [],
            'content_hash' => hash('sha256', json_encode($errors, JSON_THROW_ON_ERROR)),
            'captured_at' => now(),
            'expires_at' => now()->addDay(),
            'cost_usd' => 0,
            'cost_basis' => 'no_charge',
            'error_code' => 'location_read_failed',
            'error_message' => 'The connected Google profile could not be read.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    private function availableAttributeCatalogue(
        string $teamId,
        string $languageCode,
        string $regionCode,
        array &$capabilities,
        array &$errors,
    ): ?array {
        $attributes = [];
        $metadata = [];
        $pageToken = null;
        $page = 0;
        $maxPages = 100;

        do {
            try {
                $response = $this->client->getGoogleBusinessAvailableAttributes(
                    $teamId,
                    $languageCode,
                    $regionCode,
                    pageSize: 50,
                    pageToken: $pageToken,
                );
            } catch (BundleSocialException $exception) {
                $state = $this->exceptionState($exception);
                $capabilities['available_attributes'] = $page === 0 ? $state : 'partial';
                $capabilities['available_attributes_pagination'] = $page === 0 ? 'failed' : 'partial';
                $errors['available_attributes'] = $state;

                return $page === 0 ? null : [
                    'attributes' => array_values($attributes),
                    'attributeMetadata' => array_values($metadata),
                    'nextPageToken' => $pageToken,
                ];
            } catch (Throwable) {
                $capabilities['available_attributes'] = $page === 0 ? 'failed' : 'partial';
                $capabilities['available_attributes_pagination'] = $page === 0 ? 'failed' : 'partial';
                $errors['available_attributes'] = 'failed';

                return $page === 0 ? null : [
                    'attributes' => array_values($attributes),
                    'attributeMetadata' => array_values($metadata),
                    'nextPageToken' => $pageToken,
                ];
            }

            $page++;

            foreach ((array) data_get($response, 'attributes', []) as $attribute) {
                if (is_array($attribute)) {
                    $key = (string) ($attribute['parent'] ?? hash('sha256', json_encode($attribute)));
                    $attributes[$key] = $attribute;
                }
            }

            foreach ((array) data_get($response, 'attributeMetadata', []) as $attribute) {
                if (is_array($attribute)) {
                    $key = (string) ($attribute['parent'] ?? hash('sha256', json_encode($attribute)));
                    $metadata[$key] = $attribute;
                }
            }

            $nextPageToken = data_get($response, 'nextPageToken');
            $pageToken = is_string($nextPageToken) && $nextPageToken !== '' ? $nextPageToken : null;
        } while ($pageToken !== null && $page < $maxPages);

        $capabilities['available_attributes'] = 'available';
        $capabilities['available_attributes_pagination'] = $pageToken === null ? 'complete' : 'partial';

        if ($pageToken !== null) {
            $errors['available_attributes'] = 'partial';
        }

        return [
            'attributes' => array_values($metadata !== [] ? $metadata : $attributes),
            'attributeMetadata' => array_values($metadata !== [] ? $metadata : $attributes),
            'nextPageToken' => $pageToken,
        ];
    }

    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    private function mediaCatalogue(string $teamId, array &$capabilities, array &$errors): ?array
    {
        $items = [];
        $pageToken = null;
        $page = 0;
        $total = null;
        $maxPages = 100;

        do {
            try {
                $response = $this->client->getGoogleBusinessMedia($teamId, pageSize: 250, pageToken: $pageToken);
            } catch (BundleSocialException $exception) {
                $state = $this->exceptionState($exception);
                $capabilities['media'] = $page === 0 ? $state : 'partial';
                $capabilities['media_pagination'] = $page === 0 ? 'failed' : 'partial';
                $errors['media'] = $state;

                return $page === 0 ? null : [
                    'mediaItems' => array_values($items),
                    'totalMediaItemCount' => $total,
                    'nextPageToken' => $pageToken,
                ];
            } catch (Throwable) {
                $capabilities['media'] = $page === 0 ? 'failed' : 'partial';
                $capabilities['media_pagination'] = $page === 0 ? 'failed' : 'partial';
                $errors['media'] = 'failed';

                return $page === 0 ? null : [
                    'mediaItems' => array_values($items),
                    'totalMediaItemCount' => $total,
                    'nextPageToken' => $pageToken,
                ];
            }

            $page++;
            $total = is_numeric(data_get($response, 'totalMediaItemCount'))
                ? (int) data_get($response, 'totalMediaItemCount')
                : $total;

            foreach ((array) data_get($response, 'mediaItems', []) as $item) {
                if (is_array($item)) {
                    $items[(string) ($item['name'] ?? hash('sha256', json_encode($item)))] = $item;
                }
            }

            $nextPageToken = data_get($response, 'nextPageToken');
            $pageToken = is_string($nextPageToken) && $nextPageToken !== '' ? $nextPageToken : null;
        } while ($pageToken !== null && $page < $maxPages);

        $capabilities['media'] = 'available';
        $capabilities['media_pagination'] = $pageToken === null ? 'complete' : 'partial';

        if ($pageToken !== null) {
            $errors['media'] = 'partial';
        }

        return [
            'mediaItems' => array_values($items),
            'totalMediaItemCount' => $total ?? count($items),
            'nextPageToken' => $pageToken,
        ];
    }

    private function exceptionState(BundleSocialException $exception): string
    {
        return match ($exception->status) {
            400 => 'documented_unverified',
            401, 403 => 'restricted',
            404 => 'not_found',
            default => 'failed',
        };
    }

    /**
     * @param  array<string, mixed>  $locationData
     * @param  array<string, mixed>  $capabilities
     * @return array<string, array<string, mixed>>
     */
    private function fieldObservations(array $locationData, array $capabilities): array
    {
        $observations = [];

        foreach (self::LOCATION_FIELDS as $field) {
            $present = Arr::has($locationData, $field);
            $value = $present ? data_get($locationData, $field) : null;
            $state = ! $present
                ? 'omitted_or_unset'
                : (in_array($value, [null, [], ''], true) ? 'explicit_empty' : 'observed');
            $observations[$field] = [
                'state' => $state,
                'value' => $value,
                'capability' => $capabilities['location'] ?? 'unknown',
                'observed_at' => now()->toIso8601String(),
            ];
        }

        return $observations;
    }

    /**
     * @param  array<string, mixed>|null  $attributes
     * @param  array<string, mixed>|null  $availableAttributes
     * @param  array<string, mixed>|null  $serviceList
     * @param  array<string, mixed>|null  $media
     * @param  array<string, mixed>|null  $foodMenus
     * @param  array<string, mixed>|null  $categoryValidation
     * @param  array<string, mixed>|null  $searchKeywords
     * @param  array<string, mixed>|null  $placeActions
     * @return array<string, mixed>
     */
    /** Changes when the profile changes, not every time it is read. */
    private function contentHash(array $normalized): string
    {
        foreach (array_keys((array) ($normalized['field_observations'] ?? [])) as $field) {
            unset($normalized['field_observations'][$field]['observed_at']);
        }

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    /**
     * Only the figures Google reported for the period; a figure that is absent is left out, never zero.
     *
     * @param  ?array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function performanceSummary(?array $response): array
    {
        $latest = collect((array) data_get($response, 'items', []))->sortByDesc('createdAt')->first();
        $payload = data_get($latest, 'data', data_get($latest, 'raw', $latest));
        $figures = array_filter(array_map(
            fn (string $key): mixed => data_get($payload, 'summary.'.$key),
            ['views' => 'impressionsTotal', 'calls' => 'callClicks', 'website_clicks' => 'websiteClicks', 'directions' => 'directionRequests'],
        ), 'is_numeric');

        return $figures === [] ? [] : [...$figures, 'start' => data_get($payload, 'range.start'), 'end' => data_get($payload, 'range.end')];
    }

    private function normalize(
        array $locationData,
        ?array $attributes,
        ?array $availableAttributes,
        ?array $serviceList,
        ?array $media,
        ?array $foodMenus,
        ?array $categoryValidation,
        ?array $searchKeywords,
        ?array $placeActions,
    ): array {
        return [
            'business_name' => data_get($locationData, 'title'),
            'description' => data_get($locationData, 'profile.description'),
            'website' => data_get($locationData, 'websiteUri'),
            'primary_phone' => data_get($locationData, 'phoneNumbers.primaryPhone'),
            'additional_phones' => array_values((array) data_get($locationData, 'phoneNumbers.additionalPhones', [])),
            'address' => data_get($locationData, 'storefrontAddress'),
            'coordinates' => data_get($locationData, 'latlng'),
            'service_area' => data_get($locationData, 'serviceArea'),
            'opening_date' => data_get($locationData, 'openInfo.openingDate'),
            'relationship_data' => data_get($locationData, 'relationshipData'),
            'primary_category' => data_get($locationData, 'categories.primaryCategory'),
            'secondary_categories' => array_values((array) data_get($locationData, 'categories.additionalCategories', [])),
            'regular_hours' => data_get($locationData, 'regularHours'),
            'special_hours' => data_get($locationData, 'specialHours'),
            'more_hours' => array_values((array) data_get($locationData, 'moreHours', [])),
            'current_attributes' => array_values((array) data_get($attributes, 'attributes', [])),
            'available_attributes' => array_values((array) data_get($availableAttributes, 'attributes', [])),
            'available_attributes_lookup' => data_get($availableAttributes, 'lookup'),
            'available_attributes_next_page_token' => data_get($availableAttributes, 'nextPageToken'),
            'service_items' => array_values((array) data_get($serviceList, 'serviceItems', [])),
            'media_items' => array_values((array) data_get($media, 'mediaItems', [])),
            'media_count' => (int) data_get($media, 'totalMediaItemCount', count((array) data_get($media, 'mediaItems', []))),
            'media_next_page_token' => data_get($media, 'nextPageToken'),
            'food_menus' => array_values((array) data_get($foodMenus, 'menus', [])),
            'category_validation' => array_values((array) data_get($categoryValidation, 'categories', [])),
            'search_keywords' => array_values((array) data_get($searchKeywords, 'searchKeywords', [])),
            'place_actions' => array_values((array) data_get($placeActions, 'placeActionLinks', [])),
            'open_status' => data_get($locationData, 'openInfo.status'),
            'metadata' => data_get($locationData, 'metadata'),
            'reviews' => [],
            'performance' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, mixed>  $locationData
     */
    private function addFieldCapabilities(array $normalized, array &$capabilities, array $locationData): void
    {
        foreach ([
            'description' => ['profile.description', $normalized['description'] ?? null],
            'website' => ['websiteUri', $normalized['website'] ?? null],
            'primary_phone' => ['phoneNumbers.primaryPhone', $normalized['primary_phone'] ?? null],
            'primary_category' => ['categories.primaryCategory.name', data_get($normalized, 'primary_category.name')],
            'secondary_categories' => ['categories.additionalCategories', $normalized['secondary_categories']],
            'regular_hours' => ['regularHours.periods', data_get($normalized, 'regular_hours.periods')],
            'special_hours' => ['specialHours.specialHourPeriods', data_get($normalized, 'special_hours.specialHourPeriods')],
        ] as $key => [$path, $value]) {
            $present = Arr::has($locationData, $path);
            $capabilities[$key] = ! $present
                ? 'unknown'
                : (in_array($value, [null, [], ''], true) ? 'not_set' : 'available');
        }

        $serviceEditable = data_get($locationData, 'metadata.canModifyServiceList');
        $capabilities['service_list_editable'] = $serviceEditable === true
            ? 'available'
            : ($serviceEditable === false ? 'unsupported' : 'not_confirmed');
        $foodEditable = data_get($locationData, 'metadata.canHaveFoodMenus');
        $capabilities['food_menus_editable'] = $foodEditable === true
            ? 'available'
            : ($foodEditable === false ? 'unsupported' : 'not_confirmed');
        $capabilities['voice_of_merchant'] = data_get($locationData, 'metadata.hasVoiceOfMerchant') === true
            ? 'available'
            : (data_get($locationData, 'metadata.hasVoiceOfMerchant') === false ? 'explicit_false' : 'unknown');
        $capabilities['has_pending_edits'] = data_get($locationData, 'metadata.hasPendingEdits') === true
            ? 'available'
            : (data_get($locationData, 'metadata.hasPendingEdits') === false ? 'explicit_false' : 'unknown');
    }
}
