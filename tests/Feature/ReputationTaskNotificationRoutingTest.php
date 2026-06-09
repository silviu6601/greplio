<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Services\Greplio\Notifications\GreplioNotificationRoutingService;

class ReputationTaskNotificationRoutingTest extends FeatureTest
{
    public function test_task_assigned_to_explicit_user_routes_only_to_that_user(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $assigned = $this->createUser($tenant);
        $this->assignedUser($tenant, $location, receivesTasks: true);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => $assigned->id,
        ]);

        $recipients = app(GreplioNotificationRoutingService::class)->recipientsForTask($task);

        $this->assertSame([$assigned->id], $recipients->pluck('id')->all());
    }

    public function test_task_without_assignee_routes_to_location_users_with_task_flag(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $recipient = $this->assignedUser($tenant, $location, receivesTasks: true);
        $this->assignedUser($tenant, $location, receivesTasks: false);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => null,
        ]);

        $recipients = app(GreplioNotificationRoutingService::class)->recipientsForTask($task);

        $this->assertSame([$recipient->id], $recipients->pluck('id')->all());
    }

    public function test_cross_tenant_users_are_not_task_recipients(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $foreignUser = $this->createUser();
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => $foreignUser->id,
        ]);

        $recipients = app(GreplioNotificationRoutingService::class)->recipientsForTask($task);

        $this->assertTrue($recipients->isEmpty());
        $this->assertSame($tenant->id, $task->tenant_id);
    }

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function assignedUser($tenant, Location $location, bool $receivesTasks)
    {
        $user = $this->createUser($tenant);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_tasks' => $receivesTasks,
        ]);

        return $user;
    }
}
