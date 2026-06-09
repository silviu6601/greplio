<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Services\TenantPermissionService;

class OverdueTaskReminderCommandTest extends FeatureTest
{
    public function test_reminder_command_sends_overdue_task_delivery_and_marks_reminded(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $recipient = $this->taskUser($tenant, $location);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => $recipient->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->subDay(),
        ]);

        $this->artisan('greplio:send-overdue-task-reminders')
            ->assertSuccessful();

        $task->refresh();
        $this->assertSame(ReputationTaskStatus::OVERDUE, $task->status);
        $this->assertNotNull($task->metadata['last_reminded_at'] ?? null);
        $this->assertSame(1, AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $recipient->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->count());
    }

    public function test_high_priority_overdue_task_escalates_to_hq_admin(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->taskUser($tenant, $location);
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OVERDUE,
            'due_at' => now()->subDay(),
            'metadata' => ['priority' => 'critical'],
        ]);

        $this->artisan('greplio:send-overdue-task-reminders')
            ->assertSuccessful();

        $this->assertTrue((bool) $task->refresh()->metadata['escalated']);
        $this->assertEqualsCanonicalizing([$manager->id, $admin->id], AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('channel', AlertNotificationChannel::IN_APP)
            ->pluck('user_id')
            ->all());
    }

    public function test_reminder_command_does_not_resend_within_cooldown(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $recipient = $this->taskUser($tenant, $location);
        ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => $recipient->id,
            'status' => ReputationTaskStatus::OVERDUE,
            'due_at' => now()->subDay(),
            'metadata' => ['last_reminded_at' => now()->toISOString()],
        ]);

        $this->artisan('greplio:send-overdue-task-reminders')
            ->assertSuccessful();

        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_completed_tasks_are_ignored(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $recipient = $this->taskUser($tenant, $location);
        ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => $recipient->id,
            'status' => ReputationTaskStatus::COMPLETED,
            'due_at' => now()->subDay(),
        ]);

        $this->artisan('greplio:send-overdue-task-reminders')
            ->assertSuccessful();

        $this->assertSame(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->count());
    }

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function taskUser($tenant, Location $location)
    {
        $user = $this->createUser($tenant);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_tasks' => true,
        ]);

        return $user;
    }
}
