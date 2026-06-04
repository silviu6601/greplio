<?php

namespace Database\Factories;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AlertNotificationDelivery>
 */
class AlertNotificationDeliveryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'greplio_alert_id' => GreplioAlert::factory(),
            'user_id' => null,
            'channel' => fake()->randomElement(AlertNotificationChannel::CHANNELS),
            'status' => AlertNotificationDeliveryStatus::PENDING,
            'destination_snapshot' => null,
            'error_message' => null,
            'metadata' => [
                'source' => 'factory',
            ],
            'sent_at' => null,
            'read_at' => null,
            'dismissed_at' => null,
        ];
    }
}
