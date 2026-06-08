<?php

namespace Database\Factories;

use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestSendingSetting>
 */
class ReviewRequestSendingSettingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'email_enabled' => false,
            'sms_enabled' => false,
            'from_name' => fake()->company(),
            'from_email' => fake()->companyEmail(),
            'reply_to_email' => fake()->companyEmail(),
            'sms_from_number' => '+15555550199',
            'use_tenant_twilio_credentials' => false,
            'default_email_footer' => null,
            'default_sms_footer' => null,
            'compliance_acknowledged_at' => null,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function readyForEmail(): static
    {
        return $this->state(fn (): array => [
            'email_enabled' => true,
            'compliance_acknowledged_at' => now(),
        ]);
    }

    public function readyForSms(): static
    {
        return $this->state(fn (): array => [
            'sms_enabled' => true,
            'compliance_acknowledged_at' => now(),
        ]);
    }
}
