<?php

namespace Database\Factories;

use App\Models\BusinessFact;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessFact>
 */
class BusinessFactFactory extends Factory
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
            'key' => fake()->unique()->slug(3),
            'version' => 1,
            'category' => 'profile',
            'value' => ['text' => fake()->sentence()],
            'source_type' => BusinessFact::VERIFIED_PROVIDER,
            'source_reference' => 'synthetic:test',
            'source_title' => 'Synthetic test source',
            'observed_at' => now(),
            'verified_at' => now(),
            'fresh_until' => now()->addMonth(),
            'retention_expires_at' => now()->addDays(30),
            'verification_status' => 'verified',
        ];
    }
}
