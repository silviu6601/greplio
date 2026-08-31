<?php

namespace Database\Factories;

use App\Models\BusinessIssue;
use App\Models\Location;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessIssue>
 */
class BusinessIssueFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'issue_type' => 'wait_time',
            'issue_key' => 'wait_time',
            'title' => 'Wait time complaints',
            'summary' => 'Customers mentioned wait times in recent reviews.',
            'source_type' => 'review_theme',
            'severity' => 'medium',
            'status' => BusinessIssue::STATUS_OPEN,
            'evidence_count' => 3,
            'current_period_count' => 3,
            'previous_period_count' => 1,
            'first_observed_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(2),
            'metadata' => [],
        ];
    }
}
