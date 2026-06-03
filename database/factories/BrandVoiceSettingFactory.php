<?php

namespace Database\Factories;

use App\Constants\BrandVoiceResponseLength;
use App\Constants\BrandVoiceTone;
use App\Models\BrandVoiceSetting;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BrandVoiceSetting>
 */
class BrandVoiceSettingFactory extends Factory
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
            'tone' => fake()->randomElement(array_keys(BrandVoiceTone::options())),
            'response_length_preference' => fake()->randomElement(array_keys(BrandVoiceResponseLength::options())),
            'approved_phrases' => [
                'Thank you for visiting',
                'We appreciate your feedback',
            ],
            'forbidden_phrases' => [
                'No problem',
                'Calm down',
            ],
            'compliance_notes' => fake()->sentence(),
            'default_apology_style' => 'Acknowledge the issue without admitting fault.',
        ];
    }
}
