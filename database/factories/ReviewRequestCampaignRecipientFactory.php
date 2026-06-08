<?php

namespace Database\Factories;

use App\Constants\ReviewRequestRecipientStatus;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestCampaignRecipient>
 */
class ReviewRequestCampaignRecipientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'campaign_id' => ReviewRequestCampaign::factory(),
            'recipient_id' => ReviewRequestRecipient::factory(),
            'destination_email' => fake()->safeEmail(),
            'destination_phone' => '+15555550100',
            'is_selected' => true,
            'status' => ReviewRequestRecipientStatus::PENDING,
            'personalized_subject' => null,
            'personalized_body' => null,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }
}
