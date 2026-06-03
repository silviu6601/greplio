<?php

namespace Database\Factories;

use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestAsset>
 */
class ReviewRequestAssetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'asset_type' => fake()->randomElement(array_keys(ReviewRequestAssetType::options())),
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => false,
            'review_link' => fake()->url(),
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'qr_format' => 'svg',
            'qr_payload' => null,
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function defaultAsset(): static
    {
        return $this->state(fn (): array => [
            'asset_type' => ReviewRequestAssetType::FRONT_DESK_SIGN,
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => true,
        ]);
    }
}
