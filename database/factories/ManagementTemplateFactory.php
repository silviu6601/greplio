<?php

namespace Database\Factories;

use App\Constants\ManagementTemplateType;
use App\Models\AgencyAccount;
use App\Models\ManagementTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ManagementTemplate>
 */
class ManagementTemplateFactory extends Factory
{
    protected $model = ManagementTemplate::class;

    public function definition(): array
    {
        return [
            'uuid' => fake()->uuid(),
            'scope' => 'agency',
            'agency_id' => AgencyAccount::factory(),
            'name' => fake()->words(2, true),
            'template_type' => ManagementTemplateType::AUTONOMY,
            'version' => 1,
            'settings' => [],
            'is_active' => true,
            'created_by_user_id' => User::factory(),
        ];
    }
}
