<?php

namespace Database\Factories;

use App\Models\SocialAuditEvent;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialAuditEvent>
 */
class SocialAuditEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'actor_type' => null,
            'actor_id' => null,
            'event' => 'social.workspace.ensure.completed',
            'target_type' => null,
            'target_id' => null,
            'metadata' => ['source' => 'factory'],
        ];
    }
}
