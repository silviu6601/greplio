<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\ProfileSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProfileSnapshot>
 */
class ProfileSnapshotFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'location_id' => Location::factory(),
            'tenant_id' => fn (array $attributes): int => (int) Location::query()->findOrFail($attributes['location_id'])->tenant_id,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'identity_match_status' => 'verified',
            'normalized' => ['business_name' => fake()->company()],
            'capability_matrix' => [],
            'provider_metadata' => [],
            'content_hash' => hash('sha256', (string) Str::uuid()),
            'captured_at' => now(),
            'expires_at' => now()->addDay(),
            'cost_usd' => 0,
            'cost_basis' => 'no_charge',
        ];
    }
}
