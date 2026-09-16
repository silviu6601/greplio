<?php

namespace Database\Factories;

use App\Models\CustomerRecoveryPlaybook;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerRecoveryPlaybook>
 */
class CustomerRecoveryPlaybookFactory extends Factory
{
    public function definition(): array
    {
        return [
            'version' => 'crp-'.now()->format('Ymd').'-'.fake()->unique()->numerify('########'),
            'status' => CustomerRecoveryPlaybook::STATUS_ACTIVE,
            'refreshed_at' => now(),
            'guidance' => [
                'recovery_principles' => ['Recover the customer, then fix the operation.'],
                'escalation_ladder' => [['trigger' => 'repeated issue', 'response' => 'Manager reviews the shift data.']],
                'policy_thresholds' => ['Only credible policy violations need a reportability review.'],
                'reply_guidance' => ['Reply in the language of the review.'],
            ],
            'sources' => [[
                'title' => 'Test source',
                'url' => 'https://example.com/research',
                'source_type' => 'customer_experience_research',
                'digest' => 'abc',
            ]],
            'source_digest' => 'digest-'.fake()->unique()->numerify('####'),
            'research_provider' => 'curated_research',
            'notes' => null,
        ];
    }
}
