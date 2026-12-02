<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\ProfileSnapshot;

class ProfileChangePayloadBuilder
{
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
            default => throw new ProfileOptimizationException(
                'unsupported_action',
                'The requested profile action is not supported.',
            ),
        };
    }

    public function fieldValue(ProfileSnapshot $snapshot, string $field): mixed
    {
        return match ($field) {
            'description' => data_get($snapshot->normalized, 'description'),
            'primary_category' => data_get($snapshot->normalized, 'primary_category'),
            'primary_phone' => data_get($snapshot->normalized, 'primary_phone'),
            'website' => data_get($snapshot->normalized, 'website'),
            'service_items' => data_get($snapshot->normalized, 'service_items'),
            'regular_hours' => data_get($snapshot->normalized, 'regular_hours'),
            'attributes' => data_get($snapshot->normalized, 'current_attributes'),
            default => throw new ProfileOptimizationException(
                'unsupported_field',
                'The requested profile field is not supported.',
            ),
        };
    }
}
