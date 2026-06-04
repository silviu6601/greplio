<?php

namespace Database\Factories;

use App\Constants\ProfileSyncFrequency;
use App\Constants\ReviewSyncFrequency;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LocationMonitoringSetting>
 */
class LocationMonitoringSettingFactory extends Factory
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
            'tenant_id' => function (array $attributes) {
                return Location::query()->find($attributes['location_id'])?->tenant_id ?? Tenant::factory();
            },
            'reviews_monitoring_enabled' => true,
            'business_profile_monitoring_enabled' => true,
            'review_sync_frequency' => ReviewSyncFrequency::DAILY,
            'profile_sync_frequency' => ProfileSyncFrequency::DAILY,
            'review_depth' => fake()->randomElement(LocationMonitoringSetting::REVIEW_DEPTH_OPTIONS),
            'new_review_alerts_enabled' => true,
            'alert_on_new_risky_reviews_enabled' => true,
            'alert_on_unanswered_reviews_after_hours' => 24,
        ];
    }
}
