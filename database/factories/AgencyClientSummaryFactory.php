<?php

namespace Database\Factories;

use App\Constants\AgencyClientPriority;
use App\Models\AgencyAccount;
use App\Models\AgencyClientSummary;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgencyClientSummary>
 */
class AgencyClientSummaryFactory extends Factory
{
    protected $model = AgencyClientSummary::class;

    public function definition(): array
    {
        return [
            'agency_id' => AgencyAccount::factory(),
            'tenant_id' => Tenant::factory(),
            'priority' => AgencyClientPriority::MANAGEMENT_ACTIVE,
            'priority_rank' => 7,
            'summary' => [],
            'generated_at' => now(),
        ];
    }
}
