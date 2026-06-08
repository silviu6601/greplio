<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationSeoProviderTask>
 */
class LocationSeoProviderTaskFactory extends Factory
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
            'provider' => 'dataforseo',
            'source_type' => 'local_event_search',
            'task_id' => 'task-'.$this->faker->uuid(),
            'status' => 'pending',
            'last_checked_at' => null,
            'metadata' => ['safe_note' => 'Pending provider task.'],
        ];
    }
}
