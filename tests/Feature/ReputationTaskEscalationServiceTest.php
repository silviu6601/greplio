<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Team;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Tasks\ReputationTaskEscalationService;
use App\Services\TeamService;
use App\Services\TenantPermissionService;

class ReputationTaskEscalationServiceTest extends FeatureTest
{
    public function test_assigned_task_notifies_assigned_user(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $assigned = $this->taskUser($tenant, $location);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => $assigned->id,
        ]);

        $recipients = app(ReputationTaskEscalationService::class)->recipientsForAssignedTask($task);

        $this->assertSame([$assigned->id], $recipients->pluck('id')->all());
    }

    public function test_unassigned_task_notifies_location_users_with_task_flag(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $recipient = $this->taskUser($tenant, $location, receivesTasks: true);
        $this->taskUser($tenant, $location, receivesTasks: false);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => null,
        ]);

        $recipients = app(ReputationTaskEscalationService::class)->recipientsForOverdueTask($task);

        $this->assertSame([$recipient->id], $recipients->pluck('id')->all());
    }

    public function test_overdue_task_notifies_assigned_user_and_location_manager(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $assigned = $this->taskUser($tenant, $location, receivesTasks: true);
        $manager = $this->taskUser($tenant, $location, receivesTasks: true);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => $assigned->id,
            'status' => ReputationTaskStatus::OVERDUE,
            'due_at' => now()->subDay(),
        ]);

        $recipients = app(ReputationTaskEscalationService::class)->recipientsForOverdueTask($task);

        $this->assertEqualsCanonicalizing([$assigned->id, $manager->id], $recipients->pluck('id')->all());
    }

    public function test_high_priority_overdue_task_escalates_to_hq_admin(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->taskUser($tenant, $location, receivesTasks: true);
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OVERDUE,
            'due_at' => now()->subDay(),
            'metadata' => ['priority' => 'high'],
        ]);

        $service = app(ReputationTaskEscalationService::class);

        $this->assertTrue($service->shouldEscalate($task));
        $this->assertEqualsCanonicalizing([$manager->id, $admin->id], $service->recipientsForOverdueTask($task)->pluck('id')->all());
    }

    public function test_other_location_blocked_cross_tenant_and_disabled_task_users_are_skipped(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $recipient = $this->taskUser($tenant, $location, receivesTasks: true);
        $this->taskUser($tenant, $location, receivesTasks: false);
        $this->taskUser($tenant, $otherLocation, receivesTasks: true);
        $blocked = $this->taskUser($tenant, $location, receivesTasks: true);
        $blocked->update(['is_blocked' => true]);
        $this->createUser();
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => null,
        ]);

        $recipients = app(ReputationTaskEscalationService::class)->recipientsForOverdueTask($task);

        $this->assertSame([$recipient->id], $recipients->pluck('id')->all());
    }

    public function test_duplicate_direct_and_team_user_appears_once(): void
    {
        config(['app.teams_enabled' => true]);

        [$tenant, $location] = $this->tenantLocation();
        $recipient = $this->taskUser($tenant, $location, receivesTasks: true);
        $team = Team::factory()->create(['tenant_id' => $tenant->id]);
        app(TeamService::class)->addUserToTeam($recipient, $team, $tenant);
        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'team_id' => $team->id,
            'receives_tasks' => true,
        ]);
        $task = ReputationTask::factory()->create(['location_id' => $location->id]);

        $recipients = app(ReputationTaskEscalationService::class)->recipientsForOverdueTask($task);

        $this->assertSame([$recipient->id], $recipients->pluck('id')->all());
    }

    public function test_notification_preferences_are_respected(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $recipient = $this->taskUser($tenant, $location, receivesTasks: true);
        $task = ReputationTask::factory()->create(['location_id' => $location->id]);

        app(AlertNotificationPreferenceService::class)->updatePreference(
            $tenant,
            $recipient,
            AlertNotificationChannel::IN_APP,
            GreplioAlertType::TASK_OVERDUE,
            false,
        );

        $recipients = app(ReputationTaskEscalationService::class)->recipientsForOverdueTask($task);

        $this->assertTrue($recipients->isEmpty());
    }

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function taskUser($tenant, Location $location, bool $receivesTasks = true)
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
