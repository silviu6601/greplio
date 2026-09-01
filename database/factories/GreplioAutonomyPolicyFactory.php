<?php

namespace Database\Factories;

use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Models\GreplioAutonomyPolicy;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GreplioAutonomyPolicy>
 */
class GreplioAutonomyPolicyFactory extends Factory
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
            'location_id' => null,
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::APPROVAL_REQUIRED,
            'enabled' => true,
            'limits' => null,
        ];
    }
}
