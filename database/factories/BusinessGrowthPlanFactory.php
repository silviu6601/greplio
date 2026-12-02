<?php

namespace Database\Factories;

use App\Models\BusinessAssessment;
use App\Models\BusinessGrowthPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessGrowthPlan>
 */
class BusinessGrowthPlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'business_assessment_id' => BusinessAssessment::factory(),
            'tenant_id' => fn (array $attributes): int => (int) BusinessAssessment::query()->findOrFail($attributes['business_assessment_id'])->tenant_id,
            'location_id' => fn (array $attributes): int => (int) BusinessAssessment::query()->findOrFail($attributes['business_assessment_id'])->location_id,
            'version' => 1,
            'status' => 'active',
            'summary' => 'Synthetic growth plan.',
            'business_understanding' => ['summary' => 'Synthetic business understanding.'],
            'working_signals' => [],
            'attention_items' => [],
            'opportunities' => [],
            'next_action' => null,
            'evidence' => [],
            'activated_at' => now(),
        ];
    }
}
