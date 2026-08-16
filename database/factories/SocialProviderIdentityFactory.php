<?php

namespace Database\Factories;

use App\Models\SocialProviderIdentity;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialProviderIdentity>
 */
class SocialProviderIdentityFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'provider' => 'GOOGLE',
            'provider_user_id' => 'user_'.fake()->unique()->uuid(),
            'external_id' => 'accounts/'.fake()->numberBetween(100000, 999999),
            'display_name' => fake()->name(),
            'status' => 'active',
            'last_seen_at' => now(),
            'metadata' => ['source' => 'factory'],
        ];
    }
}
