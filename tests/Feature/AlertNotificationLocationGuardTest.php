<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\User;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\TenantPermissionService;

class AlertNotificationLocationGuardTest extends FeatureTest
{
    // ── Admin / all-location tests ──────────────────────────

    public function test_admin_receives_alert_for_any_tenant_location(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $alert = $this->createLocationAlert($tenant, $location);

        $deliveries = $this->dispatch($alert, $admin);

        $this->assertNotEmpty($deliveries);
        $userIds = collect($deliveries)->pluck('user_id')->unique()->all();
        $this->assertSame([$admin->id], $userIds);
    }

    public function test_all_location_user_receives_alert_for_any_location(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS]);

        $alert = $this->createLocationAlert($tenant, $location);

        $deliveries = $this->dispatch($alert, $user);

        $this->assertNotEmpty($deliveries);
    }

    // ── Assigned staff tests ────────────────────────────────

    public function test_assigned_staff_receives_alert_for_their_location(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        $alert = $this->createLocationAlert($tenant, $location);

        $deliveries = $this->dispatch($alert, $staff);

        $this->assertNotEmpty($deliveries);
        $userIds = collect($deliveries)->pluck('user_id')->unique()->all();
        $this->assertSame([$staff->id], $userIds);
    }

    public function test_unassigned_staff_blocked_from_alert_for_unassigned_location(): void
    {
        [$tenant, $locationA] = $this->tenantLocation();
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $staff = $this->assignedStaff($tenant, $locationA); // assigned to A, not B

        $alert = $this->createLocationAlert($tenant, $locationB);

        $deliveries = $this->dispatch($alert, $staff);

        $this->assertCount(0, $deliveries);
    }

    public function test_assigned_staff_blocked_from_task_alert_for_unassigned_location(): void
    {
        [$tenant, $locationA] = $this->tenantLocation();
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $staff = $this->assignedStaff($tenant, $locationA);

        $task = ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationB->id,
            'assigned_to_user_id' => null,
        ]);

        $alert = $this->createTaskAlert($tenant, $locationB, $task);

        $deliveries = $this->dispatch($alert, $staff);

        $this->assertCount(0, $deliveries);
        $this->assertCount(0, AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('user_id', $staff->id)
            ->get());
    }

    // ── Conflict / no-location tests ────────────────────────

    public function test_alert_with_conflicting_location_and_task_location_blocked(): void
    {
        [$tenant, $locationA] = $this->tenantLocation();
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id]);
        $staff = $this->assignedStaff($tenant, $locationA);
        // Assign to locationB too, since alert.location_id is B
        $this->assignStaffToLocation($tenant, $staff, $locationB);

        $task = ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id, // task location A
        ]);

        // Alert points to locationB but task points to locationA — conflict
        $alert = app(GreplioAlertService::class)->createAlert(
            $tenant,
            $locationB,
            GreplioAlertType::TASK_ASSIGNED,
            'task:conflict:'.$task->id,
            [
                'severity' => GreplioAlertSeverity::WARNING,
                'title' => 'Conflict test',
                'reputation_task_id' => $task->id,
            ],
        );

        $deliveries = $this->dispatch($alert, $staff);

        $this->assertCount(0, $deliveries);
    }

    public function test_no_location_alert_delivered_to_tenant_user(): void
    {
        [$tenant] = $this->tenantLocation();
        $user = $this->createUser($tenant);

        $alert = app(GreplioAlertService::class)->createAlert(
            $tenant,
            null,
            GreplioAlertType::CUSTOM,
            'custom:no-location',
            [
                'severity' => GreplioAlertSeverity::INFO,
                'title' => 'System-wide alert',
            ],
        );

        $deliveries = $this->dispatch($alert, $user);

        $this->assertNotEmpty($deliveries);
    }

    public function test_blocked_user_never_receives_alerts(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $blocked = $this->createUser($tenant, attributes: ['is_blocked' => true]);
        $this->assignStaffToLocation($tenant, $blocked, $location);

        $alert = $this->createLocationAlert($tenant, $location);

        $deliveries = $this->dispatch($alert, $blocked);

        $this->assertCount(0, $deliveries);
    }

    // ── Existing routing not broken ─────────────────────────

    public function test_existing_no_user_routing_still_works(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        $alert = $this->createLocationAlert($tenant, $location);

        // No explicit user — goes through recipientsForAlert → routing
        $deliveries = app(AlertNotificationDispatcherService::class)->dispatchAlert($alert);

        $this->assertNotEmpty($deliveries);
        $userIds = collect($deliveries)->pluck('user_id')->all();
        $this->assertContains($staff->id, $userIds);
    }

    // ── Helpers ─────────────────────────────────────────────

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function assignedStaff($tenant, Location $location): User
    {
        $user = $this->createUser($tenant);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_alerts' => true,
        ]);

        return $user;
    }

    private function assignStaffToLocation($tenant, User $user, Location $location): void
    {
        LocationUserAssignment::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ], [
            'receives_alerts' => true,
        ]);
    }

    private function createLocationAlert($tenant, Location $location): GreplioAlert
    {
        return app(GreplioAlertService::class)->createAlert(
            $tenant,
            $location,
            GreplioAlertType::CUSTOM,
            'test:location:'.bin2hex(random_bytes(4)),
            [
                'severity' => GreplioAlertSeverity::WARNING,
                'title' => 'Test location alert',
            ],
        );
    }

    private function createTaskAlert($tenant, Location $location, ReputationTask $task): GreplioAlert
    {
        return app(GreplioAlertService::class)->createAlert(
            $tenant,
            $location,
            GreplioAlertType::TASK_ASSIGNED,
            'test:task:'.bin2hex(random_bytes(4)),
            [
                'severity' => GreplioAlertSeverity::WARNING,
                'title' => 'Test task alert',
                'reputation_task_id' => $task->id,
            ],
        );
    }

    private function dispatch($alert, $user): array
    {
        return app(AlertNotificationDispatcherService::class)->dispatchAlert($alert, $user);
    }
}
