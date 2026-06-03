<?php

namespace Database\Factories;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ExternalLocationIdentity>
 */
class ExternalLocationIdentityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $providerLocationId = fake()->unique()->numerify('provider-location-########');

        return [
            'location_id' => Location::factory(),
            'tenant_id' => function (array $attributes) {
                return Location::query()->find($attributes['location_id'])?->tenant_id ?? Tenant::factory();
            },
            'provider_slug' => fake()->randomElement(['dataforseo', 'google-business-profile']),
            'provider_location_id' => $providerLocationId,
            'external_id_type' => 'provider_location_id',
            'external_id_value' => $providerLocationId,
            'place_id' => fake()->optional()->regexify('ChIJ[A-Za-z0-9]{20}'),
            'cid' => fake()->optional()->numerify('####################'),
            'feature_id' => fake()->optional()->uuid(),
            'maps_url' => fake()->optional()->url(),
            'profile_url' => fake()->optional()->url(),
            'metadata' => [
                'source' => 'factory',
            ],
            'last_verified_at' => fake()->optional()->dateTimeBetween('-1 month'),
        ];
    }
}
