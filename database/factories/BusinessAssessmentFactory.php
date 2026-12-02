<?php

namespace Database\Factories;

use App\Models\BusinessAssessment;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BusinessAssessment>
 */
class BusinessAssessmentFactory extends Factory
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
            'trigger' => 'manual',
            'dedupe_key' => 'assessment:'.Str::uuid(),
            'status' => 'queued',
            'source_snapshot' => [],
        ];
    }
}
