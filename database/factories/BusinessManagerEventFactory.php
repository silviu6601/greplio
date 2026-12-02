<?php

namespace Database\Factories;

use App\Models\BusinessManagerEvent;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessManagerEvent>
 */
class BusinessManagerEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'tenant_id' => fn (array $attributes): int => (int) Location::query()->findOrFail($attributes['location_id'])->tenant_id,
            'event' => 'synthetic_event',
            'data' => [],
        ];
    }
}
