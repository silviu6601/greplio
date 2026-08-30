<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationVisibilitySnapshot>
 */
class LocationVisibilitySnapshotFactory extends Factory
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
            'tracked_term_id' => null,
            'searched_at' => now(),
            'search_origin_latitude' => fake()->latitude(),
            'search_origin_longitude' => fake()->longitude(),
            'search_origin_label' => 'location_coordinate',
            'provider' => 'dataforseo',
            'target_found' => false,
            'target_position' => null,
            'result_count' => 0,
            'provider_task_id' => null,
            'check_url' => null,
            'provider_cost' => null,
            'status' => LocationVisibilitySnapshot::STATUS_SUCCESS,
            'error_class' => null,
            'error_summary' => null,
            'metadata' => null,
        ];
    }

    public function forTerm(LocationVisibilityTerm $term): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $term->tenant_id,
            'location_id' => $term->location_id,
            'tracked_term_id' => $term->id,
        ]);
    }
}
