<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationBusinessPost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationBusinessPost>
 */
class LocationBusinessPostFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'source' => 'dataforseo',
            'provider_post_hash' => hash('sha256', fake()->uuid()),
            'post_text' => fake()->sentence(12),
            'post_date' => now()->subDays(fake()->numberBetween(1, 30)),
            'post_url' => fake()->url(),
            'image_count' => fake()->numberBetween(0, 3),
            'post_type' => 'update',
            'source_synced_at' => now(),
            'metadata' => ['safe' => true],
        ];
    }
}
