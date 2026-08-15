<?php

namespace Database\Factories;

use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewRequestAssetScanEvent>
 */
class ReviewRequestAssetScanEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'review_request_asset_id' => ReviewRequestAsset::factory(),
            'tenant_id' => function (array $attributes) {
                return ReviewRequestAsset::query()->find($attributes['review_request_asset_id'])?->tenant_id ?? Tenant::factory();
            },
            'location_id' => function (array $attributes) {
                return ReviewRequestAsset::query()->find($attributes['review_request_asset_id'])?->location_id;
            },
            'scanned_at' => now(),
            'source' => ReviewRequestAssetScanEvent::SOURCE_LIVE_SCAN,
            'metadata' => [],
        ];
    }
}
