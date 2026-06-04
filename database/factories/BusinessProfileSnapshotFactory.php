<?php

namespace Database\Factories;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessProfileSnapshot>
 */
class BusinessProfileSnapshotFactory extends Factory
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
            'external_location_identity_id' => null,
            'provider_slug' => 'dataforseo',
            'business_name' => fake()->company(),
            'rating' => fake()->randomFloat(2, 3, 5),
            'review_count' => fake()->numberBetween(10, 500),
            'rating_distribution' => [
                5 => fake()->numberBetween(5, 100),
                4 => fake()->numberBetween(1, 50),
                3 => fake()->numberBetween(0, 20),
                2 => fake()->numberBetween(0, 10),
                1 => fake()->numberBetween(0, 10),
            ],
            'primary_category' => fake()->randomElement(['Restaurant', 'Dental Clinic', 'Wellness Center']),
            'additional_categories' => [fake()->word()],
            'address' => fake()->address(),
            'phone' => fake()->phoneNumber(),
            'website' => fake()->url(),
            'domain' => fake()->domainName(),
            'work_hours' => [
                'monday' => '09:00-17:00',
            ],
            'description' => fake()->paragraph(),
            'main_image_url' => fake()->imageUrl(),
            'total_photos' => fake()->numberBetween(5, 50),
            'is_claimed' => true,
            'latitude' => fake()->latitude(),
            'longitude' => fake()->longitude(),
            'raw_payload' => [
                'source' => 'factory',
            ],
            'synced_at' => now(),
        ];
    }
}
