<?php

namespace Database\Factories;

use App\Constants\GreplioNtfyStatus;
use App\Models\GreplioNtfySubscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GreplioNtfySubscription>
 */
class GreplioNtfySubscriptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $topic = 'greplio-'.bin2hex(random_bytes(16));

        return [
            'user_id' => User::factory(),
            'ntfy_username' => 'g-'.bin2hex(random_bytes(12)),
            'topic' => $topic,
            'topic_hash' => hash('sha256', $topic),
            'status' => GreplioNtfyStatus::ACTIVE,
            'credential_reference' => 'mobile_subscriber',
            'connected_at' => now(),
        ];
    }
}
