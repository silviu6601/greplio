<?php

namespace Database\Factories;

use App\Models\NextBestActionExplanation;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NextBestActionExplanation>
 */
class NextBestActionExplanationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'winner_stable_key' => 'review:human_decision',
            'decision_fingerprint' => str_repeat('b', 64),
            'prompt_version' => 'next-best-action-executive-v1',
            'status' => NextBestActionExplanation::STATUS_ACCEPTED,
            'priority_summary' => 'Priority summary.',
            'why_now' => 'Why now.',
            'greplio_already_did' => 'Already did.',
            'after_you_act' => 'After you act.',
            'caveat' => null,
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-flash',
            'generated_at' => now(),
            'metadata' => [],
        ];
    }
}
