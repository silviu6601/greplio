<?php

namespace App\Services\ProfileOptimization;

use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProviderCostEvent;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class GoogleProfileReadService
{
    public function __construct(private readonly BundleSocialClient $client) {}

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

        return $this->refresh($location);
    }

    public function refresh(Location $location): ProfileSnapshot
    {
        if (! $location->isGoogleConnected() || ! filled($location->bundle_team_id)) {
            throw new ProfileOptimizationException(
                'location_disconnected',
                'The Google business is not connected.',
            );
        }

        $lock = Cache::lock('profile-read:'.$location->getKey(), 60);

        if (! $lock->get()) {
            throw new ProfileOptimizationException(
                'overlapping_audit',
                'A profile review is already running for this business.',
            );
        }

        try {
            $capabilities = [];
            $errors = [];
            $locationData = $this->read(
                'location',
                fn (): array => $this->client->getGoogleBusinessLocation((string) $location->bundle_team_id),
                $capabilities,
                $errors,
            );

            if ($locationData === null) {
                return $this->persistFailure($location, $capabilities, $errors);
            }

            $regionCode = (string) data_get($locationData, 'storefrontAddress.regionCode', 'US');
            $languageCode = (string) data_get($locationData, 'languageCode', 'en');
            $primaryCategoryName = data_get($locationData, 'categories.primaryCategory.name');
            $attributes = $this->read(
                'current_attributes',
                fn (): array => $this->client->getGoogleBusinessAttributes((string) $location->bundle_team_id),
                $capabilities,
                $errors,
            );
            $availableAttributes = $this->read(
                'available_attributes',
                fn (): array => $this->client->getGoogleBusinessAvailableAttributes(
                    (string) $location->bundle_team_id,
                    $languageCode,
                    $regionCode,
                ),
                $capabilities,
                $errors,
            );
            $serviceList = $this->read(
                'service_list',
                fn (): array => $this->client->getGoogleBusinessServiceList((string) $location->bundle_team_id),
                $capabilities,
                $errors,
            );
            $media = $this->read(
                'media',
                fn (): array => $this->client->getGoogleBusinessMedia((string) $location->bundle_team_id),
                $capabilities,
                $errors,
            );
            $foodMenus = data_get($locationData, 'metadata.canHaveFoodMenus') === true
                ? $this->read(
                    'food_menus',
                    fn (): array => $this->client->getGoogleBusinessFoodMenus((string) $location->bundle_team_id),
                    $capabilities,
                    $errors,
                )
                : null;
            $categoryValidation = is_string($primaryCategoryName) && $primaryCategoryName !== ''
                ? $this->read(
                    'available_categories',
                    fn (): array => $this->client->getGoogleBusinessAvailableCategories(
                        (string) $location->bundle_team_id,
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
                    (string) $location->bundle_team_id,
                    $previousMonth,
                    $previousMonth,
                ),
                $capabilities,
                $errors,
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
            );
            $this->addFieldCapabilities($normalized, $capabilities, $locationData);
            $isPartial = $errors !== [];
            $snapshot = $location->profileSnapshots()->create([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'provider' => 'bundle_social',
                'status' => $isPartial ? 'partial' : 'completed',
                'identity_match_status' => 'verified',
                'normalized' => $normalized,
                'capability_matrix' => $capabilities,
                'provider_metadata' => [
                    'location_name' => data_get($locationData, 'name'),
                    'place_id' => data_get($locationData, 'metadata.placeId'),
                    'metadata' => [
                        'can_modify_service_list' => data_get($locationData, 'metadata.canModifyServiceList'),
                        'can_have_food_menus' => data_get($locationData, 'metadata.canHaveFoodMenus'),
                        'place_id_present' => filled(data_get($locationData, 'metadata.placeId')),
                    ],
                ],
                'content_hash' => hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR)),
                'captured_at' => now(),
                'expires_at' => now()->addHours(max(1, (int) config('services.profile_optimization.snapshot_ttl_hours', 24))),
                'cost_usd' => 0,
                'cost_basis' => 'no_charge',
                'error_code' => $isPartial ? 'partial_capabilities' : null,
                'error_message' => $isPartial ? 'Some optional profile capabilities could not be read.' : null,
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
                'metadata' => ['capability_errors' => array_keys($errors)],
                'occurred_at' => now(),
            ]);

            return $snapshot;
        } finally {
            $lock->release();
        }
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
            $state = match ($exception->status) {
                400 => 'unsupported',
                401, 403 => 'restricted',
                404 => 'not_found',
                default => 'failed',
            };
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
     * @param  array<string, mixed>|null  $attributes
     * @param  array<string, mixed>|null  $availableAttributes
     * @param  array<string, mixed>|null  $serviceList
     * @param  array<string, mixed>|null  $media
     * @param  array<string, mixed>|null  $foodMenus
     * @param  array<string, mixed>|null  $categoryValidation
     * @param  array<string, mixed>|null  $searchKeywords
     * @return array<string, mixed>
     */
    private function normalize(
        array $locationData,
        ?array $attributes,
        ?array $availableAttributes,
        ?array $serviceList,
        ?array $media,
        ?array $foodMenus,
        ?array $categoryValidation,
        ?array $searchKeywords,
    ): array {
        return [
            'business_name' => data_get($locationData, 'title'),
            'description' => data_get($locationData, 'profile.description'),
            'website' => data_get($locationData, 'websiteUri'),
            'primary_phone' => data_get($locationData, 'phoneNumbers.primaryPhone'),
            'additional_phones' => array_values((array) data_get($locationData, 'phoneNumbers.additionalPhones', [])),
            'address' => data_get($locationData, 'storefrontAddress'),
            'service_area' => data_get($locationData, 'serviceArea'),
            'primary_category' => data_get($locationData, 'categories.primaryCategory'),
            'secondary_categories' => array_values((array) data_get($locationData, 'categories.additionalCategories', [])),
            'regular_hours' => data_get($locationData, 'regularHours'),
            'special_hours' => data_get($locationData, 'specialHours'),
            'more_hours' => array_values((array) data_get($locationData, 'moreHours', [])),
            'current_attributes' => array_values((array) data_get($attributes, 'attributes', [])),
            'available_attributes' => array_values((array) data_get($availableAttributes, 'attributes', [])),
            'available_attributes_lookup' => data_get($availableAttributes, 'lookup'),
            'service_items' => array_values((array) data_get($serviceList, 'serviceItems', [])),
            'media_items' => array_values((array) data_get($media, 'mediaItems', [])),
            'media_count' => (int) data_get($media, 'totalMediaItemCount', count((array) data_get($media, 'mediaItems', []))),
            'food_menus' => array_values((array) data_get($foodMenus, 'menus', [])),
            'category_validation' => array_values((array) data_get($categoryValidation, 'categories', [])),
            'search_keywords' => array_values((array) data_get($searchKeywords, 'searchKeywords', [])),
            'open_status' => data_get($locationData, 'openInfo.status'),
            'metadata' => data_get($locationData, 'metadata'),
        ];
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, mixed>  $locationData
     */
    private function addFieldCapabilities(array $normalized, array &$capabilities, array $locationData): void
    {
        $capabilities['description'] = filled($normalized['description'] ?? null) ? 'available' : 'not_set';
        $capabilities['website'] = filled($normalized['website'] ?? null) ? 'available' : 'not_set';
        $capabilities['primary_phone'] = filled($normalized['primary_phone'] ?? null) ? 'available' : 'not_set';
        $capabilities['primary_category'] = filled(data_get($normalized, 'primary_category.name')) ? 'available' : 'not_set';
        $capabilities['secondary_categories'] = $normalized['secondary_categories'] !== [] ? 'available' : 'not_set';
        $capabilities['regular_hours'] = filled(data_get($normalized, 'regular_hours.periods')) ? 'available' : 'not_set';
        $capabilities['special_hours'] = filled(data_get($normalized, 'special_hours.specialHourPeriods')) ? 'available' : 'not_set';
        $capabilities['service_list_editable'] = data_get($locationData, 'metadata.canModifyServiceList') === true ? 'available' : 'not_confirmed';
        $capabilities['food_menus_editable'] = data_get($locationData, 'metadata.canHaveFoodMenus') === true ? 'available' : 'not_confirmed';
    }
}
