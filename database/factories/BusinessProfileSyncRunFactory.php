<?php

namespace Database\Factories;

use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessProfileSyncRun>
 */
class BusinessProfileSyncRunFactory extends Factory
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
            'external_location_identity_id' => null,
            'business_profile_snapshot_id' => null,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subMinutes(2),
            'finished_at' => now()->subMinute(),
            'error_message' => null,
            'raw_task_id' => fake()->uuid(),
            'metadata' => [
                'source' => 'factory',
            ],
        ];
    }

    public function forSnapshot(BusinessProfileSnapshot $snapshot): static
    {
        return $this->state(fn (): array => [
            'tenant_id' => $snapshot->tenant_id,
            'location_id' => $snapshot->location_id,
            'external_location_identity_id' => $snapshot->external_location_identity_id,
            'business_profile_snapshot_id' => $snapshot->id,
        ]);
    }
}
