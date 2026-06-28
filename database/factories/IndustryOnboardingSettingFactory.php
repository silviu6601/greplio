<?php

namespace Database\Factories;

use App\Constants\BrandVoiceTone;
use App\Constants\IndustryBusinessType;
use App\Constants\ReputationTaskType;
use App\Models\IndustryOnboardingSetting;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IndustryOnboardingSetting>
 */
class IndustryOnboardingSettingFactory extends Factory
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
            'industry' => fake()->randomElement(IndustryBusinessType::values()),
            'default_risk_keywords' => ['unsafe', 'complaint'],
            'default_brand_voice_tone' => BrandVoiceTone::PROFESSIONAL,
            'default_qr_review_request_wording' => 'We’d love your honest feedback.',
            'default_recommended_task_templates' => [
                [
                    'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
                    'title' => 'Reply to unanswered reviews',
                    'description' => 'Review and respond to recent unanswered reviews.',
                ],
            ],
            'compliance_notes' => 'Keep responses factual and respectful.',
            'applied_at' => now(),
            'metadata' => [],
        ];
    }
}
