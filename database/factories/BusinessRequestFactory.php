<?php

namespace Database\Factories;

use App\Models\BusinessRequest;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BusinessRequest>
 */
class BusinessRequestFactory extends Factory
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
            'request_type' => 'confirm_business_information',
            'status' => 'pending',
            'reason' => 'I need one detail to keep your profile accurate.',
            'requested_information' => ['fields' => ['primary_category']],
            'risk_level' => 'low',
            'dedupe_key' => 'request:'.Str::uuid(),
            'expires_at' => now()->addDays(14),
        ];
    }
}
