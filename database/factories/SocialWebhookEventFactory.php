<?php

namespace Database\Factories;

use App\Constants\SocialWebhookEventStatus;
use App\Models\SocialWebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SocialWebhookEvent>
 */
class SocialWebhookEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'dedupe_key' => fake()->unique()->uuid(),
            'event_type' => 'social-account.created',
            'provider_team_id' => 'team_'.fake()->uuid(),
            'provider_object_id' => 'sa_'.fake()->uuid(),
            'payload' => ['type' => 'social-account.created'],
            'status' => SocialWebhookEventStatus::RECEIVED,
            'received_at' => now(),
        ];
    }
}
