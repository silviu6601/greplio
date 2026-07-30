<?php

namespace Database\Factories;

use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestAssetType;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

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
            'public_key' => (string) Str::uuid(),
            'location_id' => Location::factory(),
            'asset_type' => fake()->randomElement(array_keys(ReviewRequestAssetType::options())),
            'status' => ReviewRequestAssetStatus::ACTIVE,
            'is_default' => false,
            'review_link' => fake()->url(),
            'custom_message' => ReviewRequestAsset::SAFE_DEFAULT_MESSAGE,
            'qr_format' => 'svg',
            'qr_payload' => null,
            'scan_count' => 0,
            'last_scanned_at' => null,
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

    public function withScans(int $count = 5): static
    {
        return $this->state(fn (): array => [
            'scan_count' => $count,
            'last_scanned_at' => now()->subHours(random_int(1, 48)),
        ]);
    }
}
