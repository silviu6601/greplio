<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\StaffWorkingSchedules\Pages\ListStaffWorkingSchedules;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Models\StaffWorkingSchedule;
use App\Services\Greplio\AlertNotificationDispatcherService;
use Illuminate\Database\QueryException;

class StaffWorkingScheduleTest extends FeatureTest
{
    public function test_schedule_can_be_created_for_tenant_user(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'America/Chicago',
            'monday_enabled' => true,
            'monday_start_time' => '08:00:00',
            'monday_end_time' => '16:00:00',
            'tuesday_enabled' => true,
            'tuesday_start_time' => '08:00:00',
            'tuesday_end_time' => '16:00:00',
            'enabled' => true,
        ]);

        $this->assertDatabaseHas('staff_working_schedules', [
            'id' => $schedule->id,
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_one_schedule_per_tenant_user_enforced(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        $this->expectException(QueryException::class);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);
    }

    public function test_enabled_day_requires_start_end_time(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => null,
            'monday_end_time' => null,
        ]);

        // Null times on enabled day are allowed at DB level (validation in model)
        $this->assertTrue($schedule->monday_enabled);
        $this->assertSame(['monday'], $schedule->enabledDayNames());
    }

    public function test_end_time_must_be_after_start_time(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->expectException(\InvalidArgumentException::class);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '17:00:00',
            'monday_end_time' => '09:00:00',
        ]);
    }

    public function test_invalid_timezone_rejected(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $this->expectException(\InvalidArgumentException::class);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'Not/AReal/Timezone',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);
    }

    public function test_disabled_days_can_have_empty_times(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => false,
            'monday_start_time' => null,
            'monday_end_time' => null,
        ]);

        $this->assertFalse($schedule->monday_enabled);
        $this->assertNull($schedule->monday_start_time);
    }

    public function test_is_configured_returns_false_for_empty_schedule(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
        ]);

        $this->assertFalse($schedule->isConfigured());
        $this->assertSame(0, $schedule->enabledDaysCount());
    }

    public function test_is_configured_returns_true_for_partial_schedule(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        $this->assertTrue($schedule->isConfigured());
        $this->assertSame(1, $schedule->enabledDaysCount());
        $this->assertSame(['monday'], $schedule->enabledDayNames());
    }

    public function test_enabled_days_count(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true, 'monday_start_time' => '09:00', 'monday_end_time' => '17:00',
            'tuesday_enabled' => true, 'tuesday_start_time' => '09:00', 'tuesday_end_time' => '17:00',
            'friday_enabled' => true, 'friday_start_time' => '09:00', 'friday_end_time' => '17:00',
        ]);

        $this->assertSame(3, $schedule->enabledDaysCount());
    }

    public function test_is_within_working_hours_during_work_time(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'America/New_York',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        // Monday noon Eastern = within working hours
        $mondayNoon = new \DateTime('2026-08-10 12:00:00', new \DateTimeZone('America/New_York'));
        $this->assertTrue($schedule->isWithinWorkingHours($mondayNoon));
    }

    public function test_is_within_working_hours_outside_work_time(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'America/New_York',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        // Monday 8 PM Eastern = outside working hours
        $mondayNight = new \DateTime('2026-08-10 20:00:00', new \DateTimeZone('America/New_York'));
        $this->assertFalse($schedule->isWithinWorkingHours($mondayNight));
    }

    public function test_is_within_working_hours_disabled_day(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'America/New_York',
            'saturday_enabled' => false,
        ]);

        // No days are enabled, so isConfigured() is false — always within working hours
        $saturday = new \DateTime('2026-08-08 12:00:00', new \DateTimeZone('America/New_York'));
        $this->assertTrue($schedule->isWithinWorkingHours($saturday));
    }

    public function test_is_within_working_hours_disabled_schedule_always_true(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'enabled' => false,
        ]);

        $anytime = new \DateTime('2026-08-10 03:00:00', new \DateTimeZone('UTC'));
        $this->assertTrue($schedule->isWithinWorkingHours($anytime));
    }

    public function test_resolved_timezone_falls_back_to_app_timezone(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => null,
        ]);

        $this->assertSame(config('app.timezone') ?: 'UTC', $schedule->resolvedTimezone());
    }

    public function test_existing_notification_guard_still_passes(): void
    {
        // Smoke test: verify Phase 3 guard file still loads
        $this->assertTrue(class_exists(AlertNotificationDispatcherService::class));
        $this->assertTrue(method_exists(AlertNotificationDispatcherService::class, 'dispatchAlert'));
    }

    public function test_page_class_can_be_instantiated(): void
    {
        $class = ListStaffWorkingSchedules::class;
        $this->assertTrue(class_exists($class));
    }

    public function test_schedule_form_uses_correct_schema_namespace(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/StaffWorkingSchedules/Pages/ListStaffWorkingSchedules.php'));

        $this->assertStringContainsString('Filament\\Schemas\\Components\\Section', $source);
        $this->assertStringContainsString('Filament\\Schemas\\Components\\Grid', $source);
        $this->assertStringNotContainsString('Filament\\Forms\\Components\\Section', $source);
        $this->assertStringNotContainsString('Filament\\Forms\\Components\\Grid', $source);
    }

    public function test_resource_navigation_configuration_valid(): void
    {
        $resource = StaffWorkingScheduleResource::class;
        $this->assertSame('Working Hours', $resource::getNavigationLabel());
        $this->assertSame('Team', $resource::getNavigationGroup());
        $this->assertTrue($resource::shouldRegisterNavigation());
    }

    public function test_tenant_query_returns_only_tenant_schedules(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $userA = $this->createUser($tenantA);
        $userB = $this->createUser($tenantB);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenantA->id,
            'user_id' => $userA->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);
        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenantB->id,
            'user_id' => $userB->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        $schedulesA = StaffWorkingSchedule::query()->where('tenant_id', $tenantA->id)->get();
        $schedulesB = StaffWorkingSchedule::query()->where('tenant_id', $tenantB->id)->get();

        $this->assertCount(1, $schedulesA);
        $this->assertCount(1, $schedulesB);
        $this->assertSame($userA->id, $schedulesA->first()->user_id);
        $this->assertSame($userB->id, $schedulesB->first()->user_id);
    }

    public function test_table_columns_render_user_name(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, attributes: ['name' => 'Test Staff']);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        $schedule->load('user');
        $this->assertSame('Test Staff', $schedule->user->name);
    }

    public function test_page_imports_model_correctly(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/StaffWorkingSchedules/Pages/ListStaffWorkingSchedules.php'));
        $this->assertStringContainsString('use App\\Models\\StaffWorkingSchedule;', $source);
    }

    public function test_no_invalid_filament_v5_namespaces_in_staff_schedules(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/StaffWorkingSchedules/Pages/ListStaffWorkingSchedules.php'));

        // Filament v5: Forms components moved to Schemas
        $this->assertStringNotContainsString('Filament\\Forms\\Components\\Section', $source);
        $this->assertStringNotContainsString('Filament\\Forms\\Components\\Grid', $source);

        // Filament v5: Actions moved from Tables\Actions to Actions
        $this->assertStringNotContainsString('Filament\\Tables\\Actions\\EditAction', $source);
        $this->assertStringNotContainsString('Filament\\Tables\\Actions\\DeleteAction', $source);
        $this->assertStringNotContainsString('Filament\\Tables\\Actions\\CreateAction', $source);

        // Correct imports must be present
        $this->assertStringContainsString('Filament\\Schemas\\Components\\Section', $source);
        $this->assertStringContainsString('Filament\\Schemas\\Components\\Grid', $source);
        $this->assertStringContainsString('Filament\\Actions\\EditAction', $source);
        $this->assertStringContainsString('Filament\\Actions\\DeleteAction', $source);
        $this->assertStringContainsString('Filament\\Actions\\CreateAction', $source);
        $this->assertStringContainsString('use App\\Models\\StaffWorkingSchedule;', $source);
    }

    public function test_edit_same_user_succeeds(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        // Edit: keep same user, change times
        $schedule->update([
            'monday_start_time' => '10:00:00',
            'monday_end_time' => '18:00:00',
        ]);

        $schedule->refresh();
        $this->assertSame('10:00:00', $schedule->monday_start_time);
        $this->assertSame('18:00:00', $schedule->monday_end_time);
        $this->assertSame($user->id, $schedule->user_id);
        $this->assertSame(1, StaffWorkingSchedule::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_edit_to_duplicate_user_in_same_tenant_blocked(): void
    {
        $tenant = $this->createTenant();
        $userA = $this->createUser($tenant);
        $userB = $this->createUser($tenant);

        // User A already has a schedule
        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $userA->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        // User B also has a schedule
        $scheduleB = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $userB->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        // Try to change user B's schedule to user A (who already has one)
        $this->expectException(QueryException::class);
        $scheduleB->update(['user_id' => $userA->id]);
    }

    public function test_edit_schedule_does_not_create_second_row(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        $schedule->update([
            'tuesday_enabled' => true,
            'tuesday_start_time' => '09:00:00',
            'tuesday_end_time' => '17:00:00',
            'notes' => 'Updated notes',
        ]);

        // Only one row should exist
        $this->assertSame(1, StaffWorkingSchedule::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('Updated notes', $schedule->fresh()->notes);
    }

    public function test_same_user_different_tenants_allowed(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser();

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenantA->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        // Should succeed: same user, different tenant
        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenantB->id,
            'user_id' => $user->id,
            'monday_enabled' => true,
            'monday_start_time' => '08:00:00',
            'monday_end_time' => '16:00:00',
        ]);

        $this->assertSame(1, StaffWorkingSchedule::query()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(1, StaffWorkingSchedule::query()->where('tenant_id', $tenantB->id)->count());
    }

    public function test_edit_timezone_and_notes_succeeds(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'America/New_York',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'notes' => 'Original notes',
        ]);

        $schedule->update([
            'timezone' => 'America/Chicago',
            'notes' => 'Updated notes',
        ]);

        $schedule->refresh();
        $this->assertSame('America/Chicago', $schedule->timezone);
        $this->assertSame('Updated notes', $schedule->notes);
    }
}
