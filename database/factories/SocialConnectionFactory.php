<?php

namespace Database\Factories;

use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Models\SocialConnection;
use App\Models\SocialWorkspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialConnection>
 */
class SocialConnectionFactory extends Factory
{
    public function definition(): array
    {
        $workspace = SocialWorkspace::factory()->create();

        return [
            'tenant_id' => $workspace->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider_identity_id' => null,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_social_account_id' => 'sa_'.fake()->unique()->uuid(),
            'selected_channel_id' => null,
            'status' => SocialConnectionStatus::NOT_CONNECTED,
            'metadata' => ['source' => 'factory'],
        ];
    }
}
