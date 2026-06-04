<?php

namespace Database\Factories;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationPreference;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AlertNotificationPreference>
 */
class AlertNotificationPreferenceFactory extends Factory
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
            'user_id' => null,
            'channel' => AlertNotificationChannel::IN_APP,
            'alert_type' => fake()->randomElement(GreplioAlertType::TYPES),
            'enabled' => true,
            'destination' => null,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }
}
