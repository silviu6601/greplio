<?php

namespace Database\Factories;

use App\Constants\GreplioOutcomeSignal;
use App\Models\GreplioOutcomeSnapshot;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GreplioOutcomeSnapshot>
 */
class GreplioOutcomeSnapshotFactory extends Factory
{
    protected $model = GreplioOutcomeSnapshot::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'signal_type' => GreplioOutcomeSignal::REVIEW_VELOCITY,
            'signal_key' => 'all',
            'period_type' => 'week',
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->toDateString(),
            'value' => ['count' => fake()->numberBetween(0, 20)],
            'observed_at' => now(),
        ];
    }
}
