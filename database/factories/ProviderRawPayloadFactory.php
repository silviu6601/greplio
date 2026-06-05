<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\ProviderRawPayload;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProviderRawPayload>
 */
class ProviderRawPayloadFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'provider_slug' => 'dataforseo',
            'payload_type' => 'review_item',
            'source_type' => null,
            'source_id' => null,
            'external_task_id' => fake()->uuid(),
            'external_object_id' => fake()->uuid(),
            'payload_hash' => hash('sha256', fake()->uuid()),
            'payload_json' => [
                'source' => 'factory',
            ],
            'payload_schema_version' => 1,
            'received_at' => now(),
            'expires_at' => now()->addDays(180),
        ];
    }
}
