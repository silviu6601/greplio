<?php

namespace Database\Factories;

use App\Models\StaffWorkingSchedule;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class StaffWorkingScheduleFactory extends Factory
{
    protected $model = StaffWorkingSchedule::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'user_id' => User::factory(),
            'timezone' => 'America/New_York',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'tuesday_enabled' => true,
            'tuesday_start_time' => '09:00:00',
            'tuesday_end_time' => '17:00:00',
            'wednesday_enabled' => true,
            'wednesday_start_time' => '09:00:00',
            'wednesday_end_time' => '17:00:00',
            'thursday_enabled' => true,
            'thursday_start_time' => '09:00:00',
            'thursday_end_time' => '17:00:00',
            'friday_enabled' => true,
            'friday_start_time' => '09:00:00',
            'friday_end_time' => '17:00:00',
            'saturday_enabled' => false,
            'sunday_enabled' => false,
            'enabled' => true,
        ];
    }

    public function disabled(): static
    {
        return $this->state(['enabled' => false]);
    }

    public function unconfigured(): static
    {
        return $this->state([
            'monday_enabled' => false, 'monday_start_time' => null, 'monday_end_time' => null,
            'tuesday_enabled' => false, 'tuesday_start_time' => null, 'tuesday_end_time' => null,
            'wednesday_enabled' => false, 'wednesday_start_time' => null, 'wednesday_end_time' => null,
            'thursday_enabled' => false, 'thursday_start_time' => null, 'thursday_end_time' => null,
            'friday_enabled' => false, 'friday_start_time' => null, 'friday_end_time' => null,
            'saturday_enabled' => false,
            'sunday_enabled' => false,
        ]);
    }
}
