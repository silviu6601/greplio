<?php

namespace Database\Factories;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\SocialWorkspaceRole;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationSocialDestination>
 */
class LocationSocialDestinationFactory extends Factory
{
    public function definition(): array
    {
        $location = Location::factory()->create();
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $workspace->tenant_id,
            'social_workspace_id' => $workspace->id,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $connection->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => $connection->provider,
        ]);

        return [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => $connection->provider,
            'provider_channel_id' => $destination->external_channel_id,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::CANDIDATE,
            'verified_at' => null,
            'metadata' => ['source' => 'factory'],
        ];
    }
}
