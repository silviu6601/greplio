<?php

namespace Database\Factories;

use App\Models\AgencyAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgencyAccount>
 */
class AgencyAccountFactory extends Factory
{
    protected $model = AgencyAccount::class;

    public function definition(): array
    {
        $name = fake()->company();

        return [
            'uuid' => fake()->uuid(),
            'name' => $name,
            'slug' => str($name)->slug().'-'.substr((string) fake()->unique()->numberBetween(1000, 9999), 0, 4),
            'owner_user_id' => User::factory(),
            'status' => 'active',
        ];
    }
}
