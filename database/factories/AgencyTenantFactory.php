<?php

namespace Database\Factories;

use App\Models\AgencyAccount;
use App\Models\AgencyTenant;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgencyTenant>
 */
class AgencyTenantFactory extends Factory
{
    protected $model = AgencyTenant::class;

    public function definition(): array
    {
        return [
            'agency_id' => AgencyAccount::factory(),
            'tenant_id' => Tenant::factory(),
            'status' => 'accepted',
            'relationship_type' => 'managed_client',
            'managed_since' => now(),
        ];
    }
}
