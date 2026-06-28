<?php

namespace App\Services\Greplio;

use App\Constants\LocationStatus;
use App\Models\AiReplySetting;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Billing\LocationEntitlementService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LocationOnboardingService
{
    public function __construct(
        private GoogleMapsCidService $googleMapsCidService,
        private LocationEntitlementService $locationEntitlementService,
        private GooglePlaceIndustryInferenceService $googlePlaceIndustryInferenceService,
        private IndustryOnboardingPackService $industryOnboardingPackService,
    ) {}

    /**
     * @param  array<string, mixed>  $placePayload
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function createOrUpdateFromGooglePlace(
        Tenant $tenant,
        array $placePayload,
        ?Location $location = null,
        bool $updateExisting = false,
    ): Location {
        $normalizedPlace = $this->normalizeGooglePlace($placePayload);
        $placeId = $normalizedPlace['place_id'];

        if (blank($placeId)) {
            throw ValidationException::withMessages([
                'place_id' => __('Choose a Google result from the list before saving, or use Add manually.'),
            ]);
        }

        if ($location !== null && $location->tenant_id !== $tenant->id) {
            throw new AuthorizationException('You are not authorized to onboard a location for this tenant.');
        }

        $existingIdentity = ExternalLocationIdentity::query()
            ->where('tenant_id', $tenant->id)
            ->where('provider_slug', 'google')
            ->where('external_id_type', 'place_id')
            ->where('external_id_value', $placeId)
            ->first();

        if ($existingIdentity !== null) {
            if ($location !== null && $existingIdentity->location_id !== $location->id) {
                throw ValidationException::withMessages([
                    'place_id' => __('This Google place ID is already attached to another location in this workspace.'),
                ]);
            }

            if (! $updateExisting) {
                throw ValidationException::withMessages([
                    'place_id' => __('This Google place ID already exists in this workspace. Enable update mode to refresh the existing location.'),
                ]);
            }

            $location = $existingIdentity->location;
        }

        if ($location === null) {
            $this->locationEntitlementService->ensureCanAddMonitoredLocation($tenant, auth()->user());
        }

        return DB::transaction(function () use ($tenant, $normalizedPlace, $placePayload, $location): Location {
            $isNewLocation = $location === null;
            $isFirstLocation = $isNewLocation && ! Location::query()
                ->where('tenant_id', $tenant->id)
                ->exists();
            $locationData = $this->locationData($tenant, $normalizedPlace, $location);

            if ($location === null) {
                $location = Location::query()->create($locationData);
            } else {
                $location->update($locationData);
            }

            ExternalLocationIdentity::query()->updateOrCreate([
                'tenant_id' => $tenant->id,
                'provider_slug' => 'google',
                'external_id_type' => 'place_id',
                'external_id_value' => $normalizedPlace['place_id'],
            ], [
                'location_id' => $location->id,
                'provider_location_id' => $normalizedPlace['place_id'],
                'place_id' => $normalizedPlace['place_id'],
                'cid' => $normalizedPlace['cid'],
                'maps_url' => $normalizedPlace['google_maps_url'],
                'profile_url' => $normalizedPlace['google_maps_url'],
                'metadata' => [
                    'source' => $this->stringOrNull(data_get($placePayload, 'source')) ?? 'google_places_autocomplete',
                    'cid' => $normalizedPlace['cid'],
                    'google_maps_url' => $normalizedPlace['google_maps_url'],
                    'raw_safe_place_payload' => $this->safePlacePayload($placePayload),
                    'address_components' => $normalizedPlace['address_components'],
                    'detected_google_category' => $this->detectedGoogleCategory($placePayload),
                ],
                'last_verified_at' => now(),
            ]);

            if ($isFirstLocation) {
                $this->applyFirstLocationDefaults($tenant, $location, $placePayload);
            }

            return $location->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $placePayload
     */
    private function applyFirstLocationDefaults(Tenant $tenant, Location $location, array $placePayload): void
    {
        if (IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->doesntExist()) {
            $industry = $this->googlePlaceIndustryInferenceService->infer($placePayload);

            $this->industryOnboardingPackService->applyDefaultsToTenant($tenant, $industry, [
                'apply_brand_voice' => true,
                'overwrite_brand_voice' => false,
                'metadata' => [
                    'source' => 'suggested_from_first_location',
                    'first_location_id' => $location->id,
                    'detected_google_category' => $this->detectedGoogleCategory($placePayload),
                    'applied_at' => now()->toISOString(),
                ],
            ]);
        }

        AiReplySetting::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'location_id' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $placePayload
     * @return array{
     *     place_id: ?string,
     *     name: ?string,
     *     formatted_address: ?string,
     *     phone: ?string,
     *     website_url: ?string,
     *     latitude: ?float,
     *     longitude: ?float,
     *     google_maps_url: ?string,
     *     cid: ?string,
     *     address_components: ?array<int, array<string, mixed>>,
     *     address_line_1: ?string,
     *     city: ?string,
     *     state: ?string,
     *     postal_code: ?string,
     *     country: ?string
     * }
     */
    private function normalizeGooglePlace(array $placePayload): array
    {
        $addressComponents = $this->addressComponents($placePayload);
        $streetNumber = $this->componentLongName($addressComponents, 'street_number');
        $route = $this->componentLongName($addressComponents, 'route');

        $googleMapsUrl = $this->stringOrNull(data_get($placePayload, 'url') ?? data_get($placePayload, 'google_maps_url') ?? data_get($placePayload, 'googleMapsUri'));

        return [
            'place_id' => $this->stringOrNull(data_get($placePayload, 'place_id') ?? data_get($placePayload, 'id')),
            'name' => $this->stringOrNull(data_get($placePayload, 'name') ?? data_get($placePayload, 'displayName.text')),
            'formatted_address' => $this->stringOrNull(data_get($placePayload, 'formatted_address') ?? data_get($placePayload, 'formattedAddress')),
            'phone' => $this->stringOrNull(data_get($placePayload, 'formatted_phone_number') ?? data_get($placePayload, 'international_phone_number') ?? data_get($placePayload, 'nationalPhoneNumber')),
            'website_url' => $this->stringOrNull(data_get($placePayload, 'website') ?? data_get($placePayload, 'websiteUri')),
            'latitude' => $this->floatOrNull(data_get($placePayload, 'geometry.location.lat') ?? data_get($placePayload, 'location.latitude')),
            'longitude' => $this->floatOrNull(data_get($placePayload, 'geometry.location.lng') ?? data_get($placePayload, 'location.longitude')),
            'google_maps_url' => $googleMapsUrl,
            'cid' => $this->googleMapsCidService->extractCid($googleMapsUrl),
            'address_components' => $addressComponents,
            'address_line_1' => $this->addressLineOne($streetNumber, $route),
            'city' => $this->componentLongName($addressComponents, 'locality')
                ?? $this->componentLongName($addressComponents, 'postal_town')
                ?? $this->componentLongName($addressComponents, 'administrative_area_level_2'),
            'state' => $this->componentShortName($addressComponents, 'administrative_area_level_1'),
            'postal_code' => $this->componentLongName($addressComponents, 'postal_code'),
            'country' => $this->componentShortName($addressComponents, 'country'),
        ];
    }

    /**
     * @param  array<string, mixed>  $normalizedPlace
     * @return array<string, mixed>
     */
    private function locationData(Tenant $tenant, array $normalizedPlace, ?Location $location): array
    {
        $name = $normalizedPlace['name'] ?? $location?->name ?? 'Google Location';

        return [
            'tenant_id' => $tenant->id,
            'uuid' => $location?->uuid ?? (string) Str::uuid(),
            'name' => $name,
            'slug' => $location?->slug ?? $this->uniqueSlug($tenant, $name),
            'phone' => $normalizedPlace['phone'] ?? $location?->phone,
            'website_url' => $normalizedPlace['website_url'] ?? $location?->website_url,
            'address_line_1' => $normalizedPlace['address_line_1'] ?? $location?->address_line_1,
            'formatted_address' => $normalizedPlace['formatted_address'] ?? $location?->formatted_address,
            'city' => $normalizedPlace['city'] ?? $location?->city,
            'state' => $normalizedPlace['state'] ?? $location?->state,
            'postal_code' => $normalizedPlace['postal_code'] ?? $location?->postal_code,
            'country' => $normalizedPlace['country'] ?? $location?->country,
            'latitude' => $normalizedPlace['latitude'] ?? $location?->latitude,
            'longitude' => $normalizedPlace['longitude'] ?? $location?->longitude,
            'google_maps_url' => $normalizedPlace['google_maps_url'] ?? $location?->google_maps_url,
            'address_components' => $normalizedPlace['address_components'] ?? $location?->address_components,
            'status' => $location?->status ?? LocationStatus::ACTIVE,
        ];
    }

    private function uniqueSlug(Tenant $tenant, string $name): string
    {
        $baseSlug = Str::slug($name) ?: 'location';
        $slug = $baseSlug;
        $suffix = 2;

        while (Location::query()->where('tenant_id', $tenant->id)->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * @param  array<string, mixed>  $placePayload
     * @return array<int, array<string, mixed>>|null
     */
    private function addressComponents(array $placePayload): ?array
    {
        $components = data_get($placePayload, 'address_components') ?? data_get($placePayload, 'addressComponents');

        return is_array($components) ? array_values($components) : null;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $components
     */
    private function componentLongName(?array $components, string $type): ?string
    {
        return $this->componentValue($components, $type, ['long_name', 'longText']);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $components
     */
    private function componentShortName(?array $components, string $type): ?string
    {
        return $this->componentValue($components, $type, ['short_name', 'shortText']);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $components
     * @param  array<int, string>  $valueKeys
     */
    private function componentValue(?array $components, string $type, array $valueKeys): ?string
    {
        if ($components === null) {
            return null;
        }

        foreach ($components as $component) {
            $types = data_get($component, 'types', []);

            if (! is_array($types) || ! in_array($type, $types, true)) {
                continue;
            }

            foreach ($valueKeys as $valueKey) {
                $value = $this->stringOrNull(data_get($component, $valueKey));

                if ($value !== null) {
                    return $value;
                }
            }
        }

        return null;
    }

    private function addressLineOne(?string $streetNumber, ?string $route): ?string
    {
        return $this->stringOrNull(implode(' ', array_filter([$streetNumber, $route])));
    }

    /**
     * @param  array<string, mixed>  $placePayload
     * @return array<string, mixed>
     */
    private function safePlacePayload(array $placePayload): array
    {
        return Arr::only($placePayload, [
            'place_id',
            'id',
            'name',
            'displayName',
            'formatted_address',
            'formattedAddress',
            'formatted_phone_number',
            'international_phone_number',
            'nationalPhoneNumber',
            'website',
            'websiteUri',
            'primaryType',
            'primary_type',
            'primary_category',
            'business_category',
            'types',
            'categories',
            'geometry',
            'location',
            'url',
            'google_maps_url',
            'googleMapsUri',
            'address_components',
            'addressComponents',
            'source',
        ]);
    }

    /**
     * @param  array<string, mixed>  $placePayload
     */
    private function detectedGoogleCategory(array $placePayload): ?string
    {
        $category = $this->stringOrNull(data_get($placePayload, 'primaryType'))
            ?? $this->stringOrNull(data_get($placePayload, 'primary_type'))
            ?? $this->stringOrNull(data_get($placePayload, 'primary_category'))
            ?? $this->stringOrNull(data_get($placePayload, 'business_category'));

        if ($category !== null) {
            return $category;
        }

        $types = data_get($placePayload, 'types');

        if (! is_array($types)) {
            return null;
        }

        return $this->stringOrNull(collect($types)->first(fn (mixed $type): bool => is_string($type) && $type !== 'establishment'));
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function floatOrNull(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
