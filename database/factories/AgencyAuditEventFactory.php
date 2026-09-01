<?php

namespace Database\Factories;

use App\Constants\AgencyAuditEventType;
use App\Models\AgencyAccount;
use App\Models\AgencyAuditEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgencyAuditEvent>
 */
class AgencyAuditEventFactory extends Factory
{
    protected $model = AgencyAuditEvent::class;

    public function definition(): array
    {
        return [
            'agency_id' => AgencyAccount::factory(),
            'actor_user_id' => User::factory(),
            'event_type' => AgencyAuditEventType::AGENCY_CLIENT_LINKED,
            'created_at' => now(),
        ];
    }
}
