<?php

namespace Database\Factories;

use App\Models\AiReplySetting;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiReplySetting>
 */
class AiReplySettingFactory extends Factory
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
            'location_id' => null,
            'enabled' => true,
            'provider' => AiReplySetting::PROVIDER_OPENAI,
            'model' => 'gpt-test',
            'prompt_version' => 'v-test',
            'reasoning_effort' => 'low',
            'max_output_tokens' => 3000,
            'max_length' => 900,
            'seo_mode' => AiReplySetting::SEO_BALANCED,
            'tone' => null,
            'approval_mode' => AiReplySetting::APPROVAL_ALWAYS_REVIEW,
            'allow_ai_for_high_risk' => true,
            'allow_ai_for_critical_risk' => false,
            'require_approval_for_rating_lte' => 3,
            'forbidden_phrases' => [],
            'approved_phrases' => [],
            'metadata' => [],
        ];
    }
}
