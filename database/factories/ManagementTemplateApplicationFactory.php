<?php

namespace Database\Factories;

use App\Models\ManagementTemplate;
use App\Models\ManagementTemplateApplication;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManagementTemplateApplication>
 */
class ManagementTemplateApplicationFactory extends Factory
{
    protected $model = ManagementTemplateApplication::class;

    public function definition(): array
    {
        return [
            'template_id' => ManagementTemplate::factory(),
            'tenant_id' => Tenant::factory(),
            'scope_key' => 'tenant',
            'status' => 'applied',
            'settings_snapshot' => [],
            'external_autonomy_confirmed' => false,
            'created_by_user_id' => User::factory(),
        ];
    }
}
