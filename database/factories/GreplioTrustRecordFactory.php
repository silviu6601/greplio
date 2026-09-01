<?php

namespace Database\Factories;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\GreplioTrustRecord;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GreplioTrustRecord>
 */
class GreplioTrustRecordFactory extends Factory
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
            'correlation_id' => fake()->uuid(),
            'action_type' => 'internal_analysis',
            'event_type' => GreplioTrustEventType::OBSERVED,
            'actor_type' => GreplioTrustActorType::GREPLIO,
            'occurred_at' => now(),
        ];
    }
}
