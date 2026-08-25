<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationContentIdea;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationContentIdea>
 */
class LocationContentIdeaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'content' => fake()->paragraph(2),
            'source_type' => 'content_idea',
            'source_url' => fake()->optional()->url(),
            'priority' => LocationContentIdea::PRIORITY_NORMAL,
            'status' => LocationContentIdea::STATUS_AVAILABLE,
            'active_from' => null,
            'active_until' => null,
        ];
    }
}
