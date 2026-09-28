<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Models\AlertNotificationDelivery;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\StaffWorkingSchedule;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;

class StaffScheduleNotificationEnforcementTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Step 45B — these tests compare the schedule window against "now".
         * Pin a deterministic Monday 08:30 UTC: inside the 08:00-22:00
         * notification window (so non-urgent alerts are not held), but outside
         * every 09:00-17:00 / 01:00-01:01 window used by the skip assertions.
         */
        Carbon::setTestNow(Carbon::parse('2026-09-28 08:30:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── No schedule = not restricted ────────────────────────

    public function test_staff_with_no_schedule_receives_notification(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        $alert = $this->createAlert($tenant, $location);

        $deliveries = $this->dispatch($alert, $staff);
        $this->assertNotEmpty($deliveries);
        $this->assertNotEmpty(AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('user_id', $staff->id)
            ->get());
    }

    // ── Disabled schedule = not restricted ──────────────────

    public function test_staff_with_disabled_schedule_receives_notification(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'enabled' => false,
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
        ]);

        $alert = $this->createAlert($tenant, $location);

        $deliveries = $this->dispatch($alert, $staff);
        $this->assertNotEmpty($deliveries);
    }

    // ── Enabled schedule during working hours ────────────────

    public function test_staff_receives_notification_during_working_hours(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        // Create schedule with wide hours covering all possible current times
        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'timezone' => 'UTC',
            'monday_enabled' => true,
            'monday_start_time' => '00:00:00',
            'monday_end_time' => '23:59:59',
            'tuesday_enabled' => true,
            'tuesday_start_time' => '00:00:00',
            'tuesday_end_time' => '23:59:59',
            'wednesday_enabled' => true,
            'wednesday_start_time' => '00:00:00',
            'wednesday_end_time' => '23:59:59',
            'thursday_enabled' => true,
            'thursday_start_time' => '00:00:00',
            'thursday_end_time' => '23:59:59',
            'friday_enabled' => true,
            'friday_start_time' => '00:00:00',
            'friday_end_time' => '23:59:59',
            'saturday_enabled' => true,
            'saturday_start_time' => '00:00:00',
            'saturday_end_time' => '23:59:59',
            'sunday_enabled' => true,
            'sunday_start_time' => '00:00:00',
            'sunday_end_time' => '23:59:59',
            'enabled' => true,
        ]);

        $alert = $this->createAlert($tenant, $location);
        $deliveries = $this->dispatch($alert, $staff);
        $this->assertNotEmpty($deliveries);
    }

    // ── Outside working hours ───────────────────────────────

    public function test_staff_is_within_working_hours_is_callable(): void
    {
        [$tenant] = $this->tenantLocation();
        $staff = $this->createUser($tenant);

        $schedule = StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'timezone' => 'UTC',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'enabled' => true,
        ]);

        // 7 AM UTC Monday = outside working hours
        $monday7am = Carbon::parse('2026-08-10 07:00:00', 'UTC');
        $this->assertFalse($schedule->isWithinWorkingHours($monday7am));

        // 12 PM UTC Monday = within working hours
        $mondayNoon = Carbon::parse('2026-08-10 12:00:00', 'UTC');
        $this->assertTrue($schedule->isWithinWorkingHours($mondayNoon));
    }

    public function test_staff_does_not_receive_notification_after_working_hours(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'timezone' => 'UTC',
            'monday_enabled' => true,
            'monday_start_time' => '01:00:00',
            'monday_end_time' => '01:01:00',
            'tuesday_enabled' => true,
            'tuesday_start_time' => '01:00:00',
            'tuesday_end_time' => '01:01:00',
            'wednesday_enabled' => true,
            'wednesday_start_time' => '01:00:00',
            'wednesday_end_time' => '01:01:00',
            'thursday_enabled' => true,
            'thursday_start_time' => '01:00:00',
            'thursday_end_time' => '01:01:00',
            'friday_enabled' => true,
            'friday_start_time' => '01:00:00',
            'friday_end_time' => '01:01:00',
            'enabled' => true,
        ]);

        $alert = $this->createAlert($tenant, $location);
        $deliveries = $this->dispatch($alert, $staff);
        $this->assertCount(0, $deliveries);
    }

    // ── Disabled weekday ────────────────────────────────────

    public function test_staff_does_not_receive_notification_on_disabled_weekday(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        // Only enable Monday-Wednesday with a narrow window
        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'timezone' => 'UTC',
            'monday_enabled' => true,
            'monday_start_time' => '01:00:00',
            'monday_end_time' => '01:01:00',
            'tuesday_enabled' => true,
            'tuesday_start_time' => '01:00:00',
            'tuesday_end_time' => '01:01:00',
            'wednesday_enabled' => true,
            'wednesday_start_time' => '01:00:00',
            'wednesday_end_time' => '01:01:00',
            'thursday_enabled' => false,
            'friday_enabled' => false,
            'saturday_enabled' => false,
            'sunday_enabled' => false,
            'enabled' => true,
        ]);

        $alert = $this->createAlert($tenant, $location);
        $deliveries = $this->dispatch($alert, $staff);
        $this->assertCount(0, $deliveries);
    }

    // ── Admin bypass ────────────────────────────────────────

    public function test_admin_not_blocked_by_schedule(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'timezone' => 'UTC',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'enabled' => true,
        ]);

        // Admin always bypasses schedule regardless of time
        $alert = $this->createAlert($tenant, $location);
        $deliveries = $this->dispatch($alert, $admin);
        $this->assertNotEmpty($deliveries);
    }

    // ── No-location alert bypass ────────────────────────────

    public function test_no_location_alert_bypasses_schedule(): void
    {
        [$tenant] = $this->tenantLocation();
        $staff = $this->createUser($tenant);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'timezone' => 'UTC',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'enabled' => true,
        ]);

        $alert = GreplioAlert::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => null,
            'alert_type' => GreplioAlertType::CUSTOM,
            'alert_key' => 'test:no-loc-sched:'.bin2hex(random_bytes(4)),
            'status' => 'pending',
            'severity' => GreplioAlertSeverity::INFO,
            'title' => 'System alert',
        ]);

        $deliveries = $this->dispatch($alert, $staff);
        $this->assertNotEmpty($deliveries);
    }

    // ── Delivery rows not created when skipped ──────────────

    public function test_no_delivery_rows_created_when_skipped_by_schedule(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $staff = $this->assignedStaff($tenant, $location);

        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $staff->id,
            'timezone' => 'UTC',
            'monday_enabled' => true,
            'monday_start_time' => '09:00:00',
            'monday_end_time' => '17:00:00',
            'enabled' => true,
        ]);

        $alert = $this->createAlert($tenant, $location);
        $this->dispatch($alert, $staff);

        $this->assertCount(0, AlertNotificationDelivery::query()
            ->where('greplio_alert_id', $alert->id)
            ->where('user_id', $staff->id)
            ->get());
    }

    // ── Helpers ─────────────────────────────────────────────

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function assignedStaff($tenant, Location $location)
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

    private function createAlert($tenant, Location $location)
    {
        return GreplioAlert::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::CUSTOM,
            'alert_key' => 'test:schedule:'.bin2hex(random_bytes(4)),
            'status' => 'pending',
            'severity' => GreplioAlertSeverity::WARNING,
            'title' => 'Test schedule alert',
        ]);
    }

    private function dispatch($alert, $user): array
    {
        return app(AlertNotificationDispatcherService::class)->dispatchAlert($alert, $user);
    }
}
