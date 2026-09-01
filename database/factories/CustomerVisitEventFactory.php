<?php

namespace Database\Factories;

use App\Models\CustomerVisitEvent;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerVisitEvent>
 */
class CustomerVisitEventFactory extends Factory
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
            'location_id' => Location::factory(),
            'source_type' => 'custom',
            'external_event_id' => fake()->unique()->uuid(),
            'idempotency_key' => fake()->unique()->sha256(),
            'event_type' => 'visit_completed',
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->safeEmail(),
            'email_permission_state' => 'granted',
            'sms_permission_state' => 'not_provided',
            'permission_source' => 'booking_software',
            'occurred_at' => now(),
            'status' => 'accepted',
            'ingested_at' => now(),
        ];
    }
}
