<?php

namespace Database\Factories;

use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationVisibilityResult>
 */
class LocationVisibilityResultFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'snapshot_id' => LocationVisibilitySnapshot::factory(),
            'position' => fake()->numberBetween(1, 100),
            'business_name' => fake()->company(),
            'place_id' => null,
            'feature_id' => null,
            'address' => fake()->streetAddress(),
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'rating_value' => fake()->randomFloat(1, 1, 5),
            'rating_max' => 5,
            'votes_count' => fake()->numberBetween(0, 5000),
            'is_target' => false,
            'result_type' => LocationVisibilityResult::RESULT_TYPE_LOCAL_SEARCH,
            'metadata' => null,
        ];
    }
}
