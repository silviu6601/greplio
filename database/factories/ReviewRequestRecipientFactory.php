<?php

namespace Database\Factories;

use App\Constants\ReviewRequestChannelPreference;
use App\Constants\ReviewRequestRecipientSource;
use App\Models\Location;
use App\Models\ReviewRequestRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestRecipient>
 */
class ReviewRequestRecipientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+1555'.fake()->unique()->numerify('######'),
            'channel_preference' => ReviewRequestChannelPreference::BOTH,
            'email_consent' => true,
            'sms_consent' => true,
            'source' => ReviewRequestRecipientSource::MANUAL,
            'consent_source' => ReviewRequestRecipientSource::MANUAL,
            'consented_at' => now(),
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function optedOut(): static
    {
        return $this->state(fn (): array => [
            'opted_out_at' => now(),
            'email_opted_out_at' => now(),
            'sms_opted_out_at' => now(),
            'opt_out_reason' => 'Requested opt out.',
        ]);
    }
}
