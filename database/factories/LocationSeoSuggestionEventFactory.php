<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSeoSuggestionEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationSeoSuggestionEvent>
 */
class LocationSeoSuggestionEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'location_seo_suggestion_id' => LocationSeoSuggestion::factory(),
            'user_id' => null,
            'event_type' => 'status_changed',
            'from_status' => 'suggested',
            'to_status' => 'planned',
            'message' => 'Marked planned.',
            'metadata' => ['safe' => true],
        ];
    }
}
