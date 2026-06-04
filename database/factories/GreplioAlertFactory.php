<?php

namespace Database\Factories;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GreplioAlert>
 */
class GreplioAlertFactory extends Factory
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
            'alert_type' => fake()->randomElement(GreplioAlertType::TYPES),
            'status' => GreplioAlertStatus::PENDING,
            'severity' => fake()->randomElement(GreplioAlertSeverity::SEVERITIES),
            'alert_key' => fake()->unique()->uuid(),
            'title' => fake()->sentence(4),
            'message' => fake()->sentence(),
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function forLocation(Location $location): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
    }
}
