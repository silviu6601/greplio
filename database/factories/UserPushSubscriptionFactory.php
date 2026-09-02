<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserPushSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<UserPushSubscription>
 */
class UserPushSubscriptionFactory extends Factory
{
    protected $model = UserPushSubscription::class;

    public function definition(): array
    {
        $endpoint = 'https://push.example.test/send/'.Str::random(24);

        return [
            'user_id' => User::factory(),
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => base64_encode(random_bytes(65)),
            'auth_secret' => base64_encode(random_bytes(16)),
            'content_encoding' => 'aes128gcm',
            'device_label' => 'Chrome on Linux',
            'browser_family' => 'chrome',
            'platform' => 'linux',
        ];
    }
}
