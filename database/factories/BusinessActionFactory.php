<?php

namespace Database\Factories;

use App\Models\BusinessAction;
use App\Models\BusinessGrowthPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BusinessAction>
 */
class BusinessActionFactory extends Factory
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
            'business_growth_plan_id' => BusinessGrowthPlan::factory(),
            'tenant_id' => fn (array $attributes): int => (int) BusinessGrowthPlan::query()->findOrFail($attributes['business_growth_plan_id'])->tenant_id,
            'location_id' => fn (array $attributes): int => (int) BusinessGrowthPlan::query()->findOrFail($attributes['business_growth_plan_id'])->location_id,
            'registry_key' => 'confirm_business_categories',
            'title' => 'Confirm business categories',
            'purpose' => 'Keep the profile category accurate.',
            'status' => 'proposed',
            'priority' => 50,
            'risk_level' => 'low',
            'approval_requirement' => 'customer_confirmation',
            'allowed_operation' => 'request_information',
            'required_facts' => ['primary_category'],
            'evidence' => [],
            'expected_result' => 'A verified primary category.',
            'completion_criteria' => [],
            'failure_handling' => [],
            'dedupe_key' => 'action:'.Str::uuid(),
        ];
    }
}
