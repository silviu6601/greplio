<?php

namespace Database\Factories;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestCampaign>
 */
class ReviewRequestCampaignFactory extends Factory
{
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'review_request_template_id' => null,
            'review_request_asset_id' => null,
            'name' => fake()->words(3, true),
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'subject' => 'How was your visit?',
            'message_body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
            'review_url' => 'https://reviews.example.com/'.fake()->unique()->slug(),
            'review_url_source' => 'location',
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (): array => [
            'status' => ReviewRequestCampaignStatus::READY,
        ]);
    }

    public function sms(): static
    {
        return $this->state(fn (): array => [
            'channel' => ReviewRequestChannel::SMS,
            'subject' => null,
        ]);
    }

    public function scheduled(): static
    {
        return $this->state(fn (): array => [
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->addHour(),
            'scheduled_timezone' => config('app.timezone'),
        ]);
    }
}
