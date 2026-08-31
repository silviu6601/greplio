<?php

namespace Database\Factories;

use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocalVisibilityManagerAnalysis>
 */
class LocalVisibilityManagerAnalysisFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'decision_fingerprint' => str_repeat('a', 64),
            'prompt_version' => 'local-visibility-manager-v1',
            'status' => LocalVisibilityManagerAnalysis::STATUS_ACCEPTED,
            'summary' => 'Summary.',
            'why_it_matters' => 'Why it matters.',
            'recommendation' => 'Recommendation.',
            'greplio_next_step' => 'Next step.',
            'caveat' => null,
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-flash',
            'generated_at' => now(),
            'metadata' => [],
        ];
    }
}
