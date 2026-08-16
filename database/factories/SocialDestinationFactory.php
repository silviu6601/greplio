<?php

namespace Database\Factories;

use App\Models\SocialConnection;
use App\Models\SocialDestination;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialDestination>
 */
class SocialDestinationFactory extends Factory
{
    public function definition(): array
    {
        $connection = SocialConnection::factory()->create();

        return [
            'tenant_id' => $connection->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => $connection->provider,
            'external_channel_id' => 'channel_'.fake()->unique()->uuid(),
            'external_destination_id' => 'accounts/'.fake()->numberBetween(100000, 999999).'/locations/'.fake()->numberBetween(100000, 999999),
            'name' => fake()->company(),
            'address' => fake()->streetAddress(),
            'avatar_url' => null,
            'destination_identity_hash' => hash('sha256', 'destination_'.fake()->unique()->uuid()),
            'status' => 'discovered',
            'last_seen_at' => now(),
            'metadata' => ['source' => 'factory'],
        ];
    }
}
