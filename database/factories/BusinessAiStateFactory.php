<?php

namespace Database\Factories;

use App\Models\BusinessAiState;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessAiState>
 */
class BusinessAiStateFactory extends Factory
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
            'status' => 'active',
            'assessment_status' => 'idle',
            'assessment_frequency' => 'weekly',
            'next_assessment_at' => now()->addWeek(),
        ];
    }
}
