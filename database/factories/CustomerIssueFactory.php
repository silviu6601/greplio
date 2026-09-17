<?php

namespace Database\Factories;

use App\Constants\CustomerIssueStatus;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerIssue>
 */
class CustomerIssueFactory extends Factory
{
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'location_id' => Location::factory(),
            'review_id' => Review::factory(),
            'analysis_id' => CustomerIssueAnalysis::factory(),
            'status' => CustomerIssueStatus::NEEDS_ATTENTION,
            'resolved_at' => null,
            'dismissed_at' => null,
            'updated_by_user_id' => null,
        ];
    }
}
