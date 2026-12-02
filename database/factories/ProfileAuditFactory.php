<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProfileAudit>
 */
class ProfileAuditFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'location_id' => Location::factory(),
            'tenant_id' => fn (array $attributes): int => (int) Location::query()->findOrFail($attributes['location_id'])->tenant_id,
            'authorized_snapshot_id' => ProfileSnapshot::factory(),
            'status' => 'completed',
            'summary' => 'The profile is accurate and complete.',
            'findings' => [],
            'capability_matrix' => [],
            'limitations' => [],
            'started_at' => now(),
            'finished_at' => now(),
            'retention_expires_at' => now()->addDays(30),
        ];
    }
}
