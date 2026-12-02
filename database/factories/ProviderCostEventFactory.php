<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\ProviderCostEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProviderCostEvent>
 */
class ProviderCostEventFactory extends Factory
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
            'provider' => 'dataforseo',
            'operation' => 'business_info_live',
            'cost_type' => 'estimated',
            'amount_usd' => 0.0054,
            'currency' => 'USD',
            'occurred_at' => now(),
        ];
    }
}
