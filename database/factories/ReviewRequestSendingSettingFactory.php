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
            'slack_enabled' => false,
            'slack_webhook_url_encrypted' => null,
            'teams_enabled' => false,
            'teams_webhook_url_encrypted' => null,
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'reviews@example.test',
            'smtp_password_encrypted' => 'secret-password',
            'from_name' => fake()->company(),
            'from_email' => fake()->companyEmail(),
            'reply_to_email' => fake()->companyEmail(),
            'imap_host' => null,
            'imap_port' => null,
            'imap_encryption' => null,
            'imap_username' => null,
            'imap_password_encrypted' => null,
            'sms_from_number' => '+15555550199',
            'twilio_from_number' => '+15555550199',
            'use_tenant_twilio_credentials' => false,
            'twilio_account_sid_encrypted' => 'AC123',
            'twilio_auth_token_encrypted' => 'token',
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
            'smtp_host' => 'smtp.example.test',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'reviews@example.test',
            'smtp_password_encrypted' => 'secret-password',
            'compliance_acknowledged_at' => now(),
        ]);
    }

    public function readyForSms(): static
    {
        return $this->state(fn (): array => [
            'sms_enabled' => true,
            'use_tenant_twilio_credentials' => true,
            'twilio_account_sid_encrypted' => 'AC123',
            'twilio_auth_token_encrypted' => 'token',
            'twilio_from_number' => '+15555550199',
            'compliance_acknowledged_at' => now(),
        ]);
    }

    public function readyForSlack(): static
    {
        return $this->state(fn (): array => [
            'slack_enabled' => true,
            'slack_webhook_url_encrypted' => 'https://hooks.slack.com/services/T000/B000/secret',
        ]);
    }

    public function readyForTeams(): static
    {
        return $this->state(fn (): array => [
            'teams_enabled' => true,
            'teams_webhook_url_encrypted' => 'https://example.webhook.office.com/webhookb2/secret',
        ]);
    }
}
