<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\ProfileSnapshot;

class ProfileChangePayloadBuilder
{
    /** Snapshot field each executable action reads before and after writing. */
    private const FIELDS = [
        'update_profile_description' => 'description',
        'update_primary_category' => 'primary_category',
        'update_additional_categories' => 'secondary_categories',
        'update_service_list' => 'service_items',
        'update_regular_hours' => 'regular_hours',
        'update_special_hours' => 'special_hours',
        'update_primary_phone' => 'primary_phone',
        'update_website' => 'website',
        'update_address' => 'address',
        'update_verified_attribute' => 'attributes',
        'update_place_action_link' => 'place_actions',
        'publish_business_photo' => 'photo_target',
    ];

    public function fieldFor(string $actionKey): string
    {
        return self::FIELDS[$actionKey]
            ?? throw new ProfileOptimizationException('unsupported_action', 'Unsupported profile action.');
    }

    /**
     * @return array{endpoint: string, payload: array<string, mixed>}
     */
    public function build(BusinessAction $action): array
    {
        $value = (array) $action->proposed_value;

        return match ($action->registry_key) {
            'update_profile_description' => [
                'endpoint' => 'location',
                'payload' => ['profile' => ['description' => (string) data_get($value, 'text')]],
            ],
            'update_primary_category' => [
                'endpoint' => 'location',
                'payload' => ['categories' => ['primaryCategory' => ['name' => (string) data_get($value, 'name')]]],
            ],
            'update_primary_phone' => [
                'endpoint' => 'location',
                'payload' => ['phoneNumbers' => ['primaryPhone' => (string) data_get($value, 'primaryPhone')]],
            ],
            'update_website' => [
                'endpoint' => 'location',
                'payload' => ['websiteUri' => (string) data_get($value, 'uri')],
            ],
            'update_address' => [
                'endpoint' => 'location',
                'payload' => ['storefrontAddress' => $value],
            ],
            'update_service_list' => [
                'endpoint' => 'service_list',
                'payload' => ['serviceItems' => array_values((array) data_get($value, 'serviceItems', []))],
            ],
            'update_regular_hours' => [
                'endpoint' => 'hours',
                'payload' => ['fields' => ['regularHours'], 'hours' => ['regularHours' => ['periods' => array_values((array) data_get($value, 'periods', []))]]],
            ],
            'update_verified_attribute' => [
                'endpoint' => 'attributes',
                'payload' => ['attributes' => [$value]],
            ],
            'update_additional_categories' => [
                'endpoint' => 'location',
                'payload' => ['categories' => [
                    'primaryCategory' => ['name' => (string) data_get($value, 'primaryCategory')],
                    'additionalCategories' => array_map(fn (array $category): array => ['name' => (string) $category['name']], array_values((array) data_get($value, 'additionalCategories', []))),
                ]],
            ],
            'update_special_hours' => [
                'endpoint' => 'hours',
                'payload' => ['fields' => ['specialHours'], 'hours' => ['specialHours' => ['specialHourPeriods' => array_values((array) data_get($value, 'specialHourPeriods', []))]]],
            ],
            'update_place_action_link' => [
                'endpoint' => 'place_action',
                'payload' => ['uri' => (string) data_get($value, 'uri'), 'placeActionType' => (string) data_get($value, 'placeActionType')],
            ],
            'publish_business_photo' => [
                'endpoint' => 'media',
                'payload' => ['path' => (string) data_get($value, 'path'), 'category' => (string) data_get($value, 'category'), 'description' => data_get($value, 'description')],
            ],
            default => throw new ProfileOptimizationException(
                'unsupported_action',
                'The requested profile action is not supported.',
            ),
        };
    }

    /**
     * The value one action would replace, read from the profile.
     */
    public function currentFor(string $actionKey, mixed $proposed, ProfileSnapshot $snapshot): mixed
    {
        return $this->scoped($actionKey, $this->fieldValue($snapshot, $this->fieldFor($actionKey)), $proposed);
    }

    /**
     * An attribute change replaces one attribute, so another attribute changing
     * must not make it outdated.
     */
    public function scoped(string $actionKey, mixed $current, mixed $proposed): mixed
    {
        if ($actionKey !== 'update_verified_attribute') {
            return $current;
        }

        return array_values(array_filter((array) $current, fn (mixed $attribute): bool => data_get($attribute, 'name') === data_get($proposed, 'name')));
    }

    public function fieldValue(ProfileSnapshot $snapshot, string $field): mixed
    {
        return match ($field) {
            'description' => data_get($snapshot->normalized, 'description'),
            'primary_category' => data_get($snapshot->normalized, 'primary_category'),
            'primary_phone' => data_get($snapshot->normalized, 'primary_phone'),
            'website' => data_get($snapshot->normalized, 'website'),
            'address' => data_get($snapshot->normalized, 'address'),
            'service_items' => data_get($snapshot->normalized, 'service_items', []),
            'regular_hours' => data_get($snapshot->normalized, 'regular_hours', []),
            'attributes' => data_get($snapshot->normalized, 'current_attributes', []),
            'secondary_categories' => data_get($snapshot->normalized, 'secondary_categories', []),
            'special_hours' => data_get($snapshot->normalized, 'special_hours', []),
            'place_actions' => data_get($snapshot->normalized, 'place_actions', []),
            // Adding a photo replaces nothing, so there is no value that can go stale.
            'photo_target' => null,
            default => throw new ProfileOptimizationException(
                'unsupported_field',
                'The requested profile field is not supported.',
            ),
        };
    }
}
