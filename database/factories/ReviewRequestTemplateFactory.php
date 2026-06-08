<?php

namespace Database\Factories;

use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestTemplateStatus;
use App\Models\Location;
use App\Models\ReviewRequestTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestTemplate>
 */
class ReviewRequestTemplateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'name' => fake()->words(3, true),
            'channel' => ReviewRequestChannel::EMAIL,
            'subject' => 'How was your visit?',
            'body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
            'status' => ReviewRequestTemplateStatus::ACTIVE,
            'is_default' => false,
            'compliance_notes' => null,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function sms(): static
    {
        return $this->state(fn (): array => [
            'channel' => ReviewRequestChannel::SMS,
            'subject' => null,
            'body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
        ]);
    }
}
