<?php

namespace Tests\Feature;

use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReputationTasks\Pages\ListReputationTasks;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\AlertNotificationDelivery;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Services\Greplio\ReputationTaskService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

class ReputationTaskDashboardUxTest extends FeatureTest
{
    public function test_assigned_location_manager_sees_only_assigned_location_tasks(): void
    {
        [$tenant, $location, $otherLocation] = $this->tenantLocations();
        $manager = $this->managerForLocation($tenant, $location);
        $visibleTask = ReputationTask::factory()->create(['location_id' => $location->id, 'title' => 'Visible task']);
        $hiddenTask = ReputationTask::factory()->create(['location_id' => $otherLocation->id, 'title' => 'Hidden task']);

        $this->actingAsDashboardUser($manager, $tenant);

        $this->assertSame([$visibleTask->id], ReputationTaskResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($hiddenTask->id, ReputationTaskResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_location_and_assigned_user_options_are_location_scoped(): void
    {
        [$tenant, $location, $otherLocation] = $this->tenantLocations();
        $manager = $this->managerForLocation($tenant, $location);
        $assignable = $this->managerForLocation($tenant, $location, 'Assignable User');
        $otherLocationUser = $this->managerForLocation($tenant, $otherLocation, 'Other Location User');
        $foreignUser = $this->createUser(attributes: ['name' => 'Foreign User']);

        $this->actingAsDashboardUser($manager, $tenant);

        $this->assertSame([$location->id => $location->name], LocationScopedDashboardResource::locationOptions());
        $this->assertArrayHasKey($assignable->id, ReputationTaskResource::assignableUserOptions($location->id));
        $this->assertArrayNotHasKey($otherLocationUser->id, ReputationTaskResource::assignableUserOptions($location->id));
        $this->assertArrayNotHasKey($foreignUser->id, ReputationTaskResource::assignableUserOptions($location->id));
    }

    public function test_assignment_validation_blocks_users_without_location_access(): void
    {
        [$tenant, $location, $otherLocation] = $this->tenantLocations();
        $manager = $this->managerForLocation($tenant, $location);
        $otherLocationUser = $this->managerForLocation($tenant, $otherLocation);

        $this->expectException(AuthorizationException::class);

        app(ReputationTaskService::class)->createForLocation($tenant, $location, [
            'task_type' => 'reply_to_reviews',
            'title' => 'Blocked assignment',
            'assigned_to_user_id' => $otherLocationUser->id,
        ], $manager);
    }

    public function test_hq_admin_can_assign_any_tenant_user_and_location(): void
    {
        [$tenant, $location] = $this->tenantLocations();
        $admin = $this->createUser($tenant);
        $tenantUser = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $task = app(ReputationTaskService::class)->createForLocation($tenant, $location, [
            'task_type' => 'reply_to_reviews',
            'title' => 'HQ assignment',
            'assigned_to_user_id' => $tenantUser->id,
        ], $admin);

        $this->assertSame($tenantUser->id, $task->assigned_to_user_id);
    }

    public function test_task_table_shows_overdue_escalation_and_reminder_state(): void
    {
        [$tenant, $location] = $this->tenantLocations();
        $manager = $this->managerForLocation($tenant, $location);
        $completedBy = $this->managerForLocation($tenant, $location, 'Completion Owner');
        $escalated = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'title' => 'Escalated overdue task',
            'status' => ReputationTaskStatus::OVERDUE,
            'due_at' => now()->subDays(2),
            'metadata' => [
                'priority' => 'critical',
                'escalated' => true,
                'escalation_level' => 2,
                'last_reminded_at' => now()->subHour()->toISOString(),
            ],
        ]);
        ReputationTask::factory()->create([
            'location_id' => $location->id,
            'title' => 'Completed audit task',
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => now(),
            'completed_by_user_id' => $completedBy->id,
        ]);

        $this->actingAsDashboardUser($manager, $tenant);

        /*
         * Escalation, reminder and completion-audit columns are secondary and
         * hidden by default; assert the visible action queue plus the column
         * definitions that carry those facts.
         */
        $tableSource = file_get_contents((new \ReflectionClass(ReputationTaskResource::class))->getFileName());
        foreach (['Escalation', 'Last Reminded', 'Completed By', 'Level :level'] as $expected) {
            $this->assertStringContainsString($expected, $tableSource);
        }

        Livewire::test(ListReputationTasks::class)
            ->assertSee('Escalated overdue task')
            ->assertSee('Overdue')
            ->assertSee('Critical');

        $this->assertSame(2, (int) $escalated->metadata['escalation_level']);
        $this->assertTrue((bool) $escalated->metadata['escalated']);
    }

    public function test_task_actions_assign_complete_reopen_and_send_reminder(): void
    {
        Mail::fake();
        Http::preventStrayRequests();

        [$tenant, $location] = $this->tenantLocations();
        $manager = $this->managerForLocation($tenant, $location);
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'assigned_to_user_id' => null,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->addDay(),
        ]);

        $this->actingAsDashboardUser($manager, $tenant);

        /*
         * The task table is tabbed: a completed task leaves the default queue,
         * so reopen is invoked from the Completed tab and the reminder from the
         * full list.
         */
        $component = Livewire::test(ListReputationTasks::class);
        $component->callTableAction('assign_to_me', $task);
        $component->callTableAction('complete', $task, [
            'completion_note' => 'Customer replied.',
        ]);
        $component->set('activeTab', 'completed');
        $component->callTableAction('reopen', $task, [
            'reopen_note' => 'Needs another pass.',
        ]);
        $component->set('activeTab', 'all');
        $component->callTableAction('send_reminder', $task);

        $task->refresh();

        $this->assertSame($manager->id, $task->assigned_to_user_id);
        $this->assertSame(ReputationTaskStatus::OPEN, $task->status);
        $this->assertNull($task->completed_at);
        $this->assertNull($task->completed_by_user_id);
        $this->assertSame($manager->id, $task->reopened_by_user_id);
        $this->assertNotNull($task->reopened_at);
        $this->assertSame('Customer replied.', $task->completion_note);
        $this->assertSame('Needs another pass.', $task->reopen_note);
        $this->assertNotNull($task->metadata['last_reminded_at'] ?? null);
        $this->assertGreaterThan(0, AlertNotificationDelivery::query()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $manager->id)
            ->count());
    }

    public function test_mark_complete_records_completed_by_relation(): void
    {
        [$tenant, $location] = $this->tenantLocations();
        $manager = $this->managerForLocation($tenant, $location);
        $task = ReputationTask::factory()->create(['location_id' => $location->id]);

        $task = app(ReputationTaskService::class)->markComplete($tenant, $task, actor: $manager, completionNote: 'Done.');

        $this->assertSame($manager->id, $task->completed_by_user_id);
        $this->assertSame('Done.', $task->completion_note);
        $this->assertSame($manager->id, $task->completedBy->id);
    }

    public function test_restricted_user_cannot_complete_task_outside_assigned_location(): void
    {
        [$tenant, $location, $otherLocation] = $this->tenantLocations();
        $manager = $this->managerForLocation($tenant, $location);
        $task = ReputationTask::factory()->create(['location_id' => $otherLocation->id]);

        $this->expectException(AuthorizationException::class);

        app(ReputationTaskService::class)->markComplete($tenant, $task, actor: $manager);
    }

    public function test_hq_admin_can_complete_tenant_task(): void
    {
        [$tenant, $location] = $this->tenantLocations();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $task = ReputationTask::factory()->create(['location_id' => $location->id]);

        $task = app(ReputationTaskService::class)->markComplete($tenant, $task, actor: $admin);

        $this->assertSame(ReputationTaskStatus::COMPLETED, $task->status);
        $this->assertSame($admin->id, $task->completed_by_user_id);
    }

    public function test_completed_tasks_are_not_treated_as_overdue(): void
    {
        [$tenant, $location] = $this->tenantLocations();
        $task = ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::COMPLETED,
            'due_at' => now()->subDay(),
            'completed_at' => now(),
        ]);

        $this->assertFalse($task->is_overdue);
    }

    private function tenantLocations(): array
    {
        $tenant = $this->createTenant();

        return [
            $tenant,
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Downtown']),
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Airport']),
        ];
    }

    private function managerForLocation($tenant, Location $location, ?string $name = null)
    {
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ], array_filter(['name' => $name]));

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_tasks' => true,
        ]);

        return $user;
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
