<?php

namespace Database\Factories;

use App\Constants\SocialProvider;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Models\Location;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialWorkspace>
 */
class SocialWorkspaceFactory extends Factory
{
    public function definition(): array
    {
        $location = Location::factory()->create();
        $tenant = Tenant::query()->find($location->tenant_id) ?? Tenant::factory()->create();

        return [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => SocialProvider::BUNDLE_SOCIAL,
            'external_team_id' => 'team_'.fake()->unique()->uuid(),
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::NOT_CONNECTED,
            'name' => 'Greplio '.$location->name,
            'metadata' => ['source' => 'factory'],
        ];
    }
}
