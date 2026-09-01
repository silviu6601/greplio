<?php

namespace Database\Factories;

use App\Constants\AgencyRole;
use App\Models\AgencyAccount;
use App\Models\AgencyUserAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgencyUserAssignment>
 */
class AgencyUserAssignmentFactory extends Factory
{
    protected $model = AgencyUserAssignment::class;

    public function definition(): array
    {
        return [
            'agency_id' => AgencyAccount::factory(),
            'user_id' => User::factory(),
            'role' => AgencyRole::AGENCY_MANAGER,
            'all_clients' => true,
        ];
    }
}
