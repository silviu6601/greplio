<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\LocationStatus;
use App\Constants\ReportScheduleCadence;
use App\Constants\ReportScopeType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Reports;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationGroup;
use App\Models\LocationUserAssignment;
use App\Models\ReportSchedule;
use App\Models\ReportScheduleOccurrence;
use App\Models\ReportScheduleRecipient;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReportDelivery;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use App\Services\Greplio\Reports\ReportScheduleService;
use App\Services\Greplio\WeeklyReportDeliveryService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Step 24H.4.1 — customer-editable automatic report scheduling.
 */
class GreplioReportAutomationStep24H41Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_schedule_crud_is_tenant_scoped(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $other = $this->createTenant();

        $service = app(ReportScheduleService::class);
        $schedule = $service->create($tenant, $admin, [
            'cadence' => ReportScheduleCadence::WEEKLY,
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::ALL,
        ]);

        $this->assertSame(1, $service->forTenant($tenant)->count());
        $this->assertSame(0, $service->forTenant($other)->count());

        $service->setEnabled($schedule, false);
        $this->assertFalse($schedule->refresh()->is_enabled);

        $service->delete($schedule);
        $this->assertSame(0, ReportSchedule::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_cadence_due_calculation_including_custom_weekdays(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $service = app(ReportScheduleService::class);
        $monday = CarbonImmutable::parse('2026-09-14 09:00:00', 'UTC'); // Monday

        $daily = $service->create($tenant, $admin, ['cadence' => 'daily', 'send_time' => '08:00', 'timezone' => 'UTC', 'scope_type' => 'all']);
        $this->assertSame('D2026-09-14', $service->occurrenceKey($daily, $monday));
        $this->assertNull($service->occurrenceKey($daily, CarbonImmutable::parse('2026-09-14 07:00:00', 'UTC')));

        $weekly = $service->create($tenant, $admin, ['cadence' => 'weekly', 'day_of_week' => 1, 'send_time' => '08:00', 'timezone' => 'UTC', 'scope_type' => 'all']);
        $this->assertSame('W2026-W38', $service->occurrenceKey($weekly, $monday));
        $this->assertNull($service->occurrenceKey($weekly, CarbonImmutable::parse('2026-09-15 09:00:00', 'UTC')));

        $monthly = $service->create($tenant, $admin, ['cadence' => 'monthly', 'day_of_month' => 14, 'send_time' => '08:00', 'timezone' => 'UTC', 'scope_type' => 'all']);
        $this->assertSame('M2026-09', $service->occurrenceKey($monthly, $monday));

        $custom = $service->create($tenant, $admin, ['cadence' => 'custom', 'weekdays' => [1, 5], 'send_time' => '08:00', 'timezone' => 'UTC', 'scope_type' => 'all']);
        $this->assertSame('D2026-09-14', $service->occurrenceKey($custom, $monday));
        $this->assertNull($service->occurrenceKey($custom, CarbonImmutable::parse('2026-09-15 09:00:00', 'UTC')));
        $friday = CarbonImmutable::parse('2026-09-18 09:00:00', 'UTC');
        $this->assertSame('D2026-09-18', $service->occurrenceKey($custom, $friday));
    }

    public function test_timezone_boundary_uses_local_clock_not_utc(): void
    {
        [$tenant, $admin] = $this->tenantWithLocation();
        $service = app(ReportScheduleService::class);

        $schedule = $service->create($tenant, $admin, [
            'cadence' => 'daily',
            'send_time' => '08:00',
            'timezone' => 'Europe/Bucharest',
            'scope_type' => ReportScopeType::ALL,
        ]);

        // 05:30 UTC = 08:30 local (Bucharest is UTC+3 in September) -> due.
        $this->assertNotNull($service->occurrenceKey($schedule, CarbonImmutable::parse('2026-09-14 05:30:00', 'UTC')));

        // 04:30 UTC = 07:30 local -> not due.
        $this->assertNull($service->occurrenceKey($schedule, CarbonImmutable::parse('2026-09-14 04:30:00', 'UTC')));
    }

    public function test_runner_generates_and_delivers_once_per_occurrence(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $this->responsibleRecipient($tenant, $location, $admin);

        $schedule = app(ReportScheduleService::class)->create($tenant, $admin, [
            'cadence' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::ALL,
        ]);

        $now = '2026-09-14 09:00:00';
        $this->artisan('greplio:report-schedules:dispatch', ['--now' => $now])->assertSuccessful();
        $this->artisan('greplio:report-schedules:dispatch', ['--now' => $now])->assertSuccessful();

        $occurrence = ReportScheduleOccurrence::query()->where('report_schedule_id', $schedule->id)->get();
        $this->assertCount(1, $occurrence, 'One occurrence row per schedule period.');
        $this->assertNotNull(
            $occurrence->first()->weekly_report_id,
            'The canonical generator must have been reused (status='
            .$occurrence->first()->status.' error='.(string) $occurrence->first()->error_message.')',
        );
        $this->assertSame(ReportScheduleOccurrence::STATUS_DELIVERED, $occurrence->first()->status);

        $deliveries = WeeklyReportDelivery::query()
            ->where('weekly_report_id', $occurrence->first()->weekly_report_id)
            ->count();
        $this->assertSame(1, $deliveries, 'A second run must not deliver the same occurrence twice.');
    }

    public function test_runner_does_not_run_before_the_local_send_time(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $this->responsibleRecipient($tenant, $location, $admin);

        $schedule = app(ReportScheduleService::class)->create($tenant, $admin, [
            'cadence' => 'daily',
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::ALL,
        ]);

        $this->artisan('greplio:report-schedules:dispatch', ['--now' => '2026-09-14 07:00:00'])->assertSuccessful();

        $this->assertSame(
            0,
            ReportScheduleOccurrence::query()->where('report_schedule_id', $schedule->id)->count(),
            'Nothing may be generated before the local send time.',
        );
    }

    public function test_external_and_member_recipients_are_deduplicated_by_normalized_email(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();

        $schedule = ReportSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'created_by_user_id' => $admin->id,
            'cadence' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::ALL,
            'include_responsible_people' => false,
            'is_enabled' => true,
        ]);

        ReportScheduleRecipient::query()->create([
            'report_schedule_id' => $schedule->id,
            'recipient_type' => ReportScheduleRecipient::TYPE_USER,
            'user_id' => $admin->id,
            'recipient_key' => 'user:'.$admin->id,
        ]);

        ReportScheduleRecipient::query()->create([
            'report_schedule_id' => $schedule->id,
            'recipient_type' => ReportScheduleRecipient::TYPE_EMAIL,
            'email' => strtoupper((string) $admin->email),
            'recipient_key' => 'email:'.strtoupper((string) $admin->email),
        ]);

        $resolved = app(ReportScheduleService::class)->resolveRecipients($schedule->refresh(), [$location->id]);

        $this->assertCount(1, $resolved['users']);
        $this->assertSame([strtolower((string) $admin->email)], array_keys($resolved['emails']));
        $this->assertCount(1, $resolved['emails'], 'Case differences must not create a duplicate delivery.');
    }

    public function test_legacy_weekly_delivery_is_suppressed_when_a_custom_weekly_schedule_exists(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $this->responsibleRecipient($tenant, $location, $admin);

        $deliveries = app(WeeklyReportDeliveryService::class);

        // Baseline: no custom schedule -> the standard weekly report is delivered.
        $deliveries->sendScheduledWeeklyReports($tenant->id, false, CarbonImmutable::parse('2026-09-14 09:00:00', 'UTC'), AlertNotificationChannel::EMAIL);
        $this->assertGreaterThan(0, WeeklyReportDelivery::query()->count(), 'Default weekly delivery must still work.');

        foreach (WeeklyReportDelivery::query()->get() as $delivery) {
            $delivery->delete();
        }

        app(ReportScheduleService::class)->create($tenant, $admin, [
            'cadence' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::ALL,
        ]);

        $deliveries->sendScheduledWeeklyReports($tenant->id, false, CarbonImmutable::parse('2026-09-14 09:00:00', 'UTC'), AlertNotificationChannel::EMAIL);

        $this->assertSame(0, WeeklyReportDelivery::query()->count(), 'The legacy weekly email must not duplicate a custom weekly schedule.');
    }

    public function test_legacy_monthly_notification_is_suppressed_but_generation_continues(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $this->responsibleRecipient($tenant, $location, $admin);
        $service = app(GreplioMonthlyValueReviewService::class);
        $now = CarbonImmutable::parse('2026-09-05 09:00:00', 'UTC');

        $withoutSchedule = $service->generateForMonth($tenant, $now->subMonth(), $admin, $now, true, [$location->id]);
        $this->assertNotNull($withoutSchedule['review']);
        $this->assertSame(1, GreplioAlert::query()->where('tenant_id', $tenant->id)->where('alert_type', 'monthly_report')->count());

        app(ReportScheduleService::class)->create($tenant, $admin, [
            'cadence' => 'monthly',
            'day_of_month' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::ALL,
        ]);

        $withSchedule = $service->generateForMonth($tenant, $now->subMonth()->subMonth(), $admin, $now, true, [$location->id]);

        $this->assertNotNull($withSchedule['review'], 'Monthly generation must continue.');
        $this->assertSame(
            1,
            GreplioAlert::query()->where('tenant_id', $tenant->id)->where('alert_type', 'monthly_report')->count(),
            'The legacy monthly notification must not duplicate a custom monthly schedule.',
        );
    }

    public function test_defaults_resume_when_all_custom_schedules_are_disabled_or_deleted(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $service = app(ReportScheduleService::class);

        $schedule = $service->create($tenant, $admin, ['cadence' => 'weekly', 'day_of_week' => 1, 'send_time' => '08:00', 'timezone' => 'UTC', 'scope_type' => 'all']);
        $this->assertTrue($service->hasEnabledOverlappingSchedule($tenant, ReportScheduleCadence::WEEKLY));

        $service->setEnabled($schedule, false);
        $this->assertFalse($service->hasEnabledOverlappingSchedule($tenant, ReportScheduleCadence::WEEKLY));

        $service->setEnabled($schedule, true);
        $service->delete($schedule);
        $this->assertFalse($service->hasEnabledOverlappingSchedule($tenant, ReportScheduleCadence::WEEKLY));
    }

    public function test_scope_never_exceeds_location_access_and_skips_inactive_targets(): void
    {
        [$tenant, $admin, $locationA] = $this->tenantWithLocation('Venue A');
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE, 'name' => 'Venue B']);
        $service = app(ReportScheduleService::class);

        $schedule = $service->create($tenant, $admin, [
            'cadence' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::LOCATION,
            'location_id' => $locationA->id,
        ]);

        $this->assertSame([$locationA->id], $service->scopeLocationIds($schedule));

        // Inactive target -> active scope is empty -> runner skips safely.
        $locationA->update(['status' => LocationStatus::INACTIVE]);
        $this->assertSame([], $service->activeLocationIds($service->scopeLocationIds($schedule->refresh())));

        $locationB->update(['status' => LocationStatus::INACTIVE]);
        $this->assertNotContains($locationB->id, $service->scopeLocationIds($schedule->refresh()));
    }

    public function test_invalid_external_email_is_ignored(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $service = app(ReportScheduleService::class);

        $schedule = $service->create($tenant, $admin, [
            'cadence' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => 'all',
            'external_emails' => ['not-an-email', 'valid@example.com'],
        ]);

        $emails = $schedule->recipients()->pluck('email')->all();
        $this->assertSame(['valid@example.com'], $emails);
    }

    public function test_occurrence_unique_index_prevents_double_execution(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $schedule = app(ReportScheduleService::class)->create($tenant, $admin, [
            'cadence' => 'daily',
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => 'all',
        ]);

        ReportScheduleOccurrence::query()->create([
            'report_schedule_id' => $schedule->id,
            'tenant_id' => $tenant->id,
            'occurrence_key' => 'D2026-09-14',
            'status' => ReportScheduleOccurrence::STATUS_DELIVERED,
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        ReportScheduleOccurrence::query()->create([
            'report_schedule_id' => $schedule->id,
            'tenant_id' => $tenant->id,
            'occurrence_key' => 'D2026-09-14',
            'status' => ReportScheduleOccurrence::STATUS_PENDING,
        ]);
    }

    public function test_location_group_scope_resolves_member_groups(): void
    {
        [$tenant, $admin, $locationA] = $this->tenantWithLocation('Group A');
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE, 'name' => 'Group B']);

        $group = LocationGroup::query()->create([
            'tenant_id' => $tenant->id,
            'uuid' => (string) Str::uuid(),
            'name' => 'North',
            'type' => 'region',
        ]);
        $group->locations()->attach($locationA->id, ['tenant_id' => $tenant->id]);

        $schedule = app(ReportScheduleService::class)->create($tenant, $admin, [
            'cadence' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => ReportScopeType::GROUP,
            'location_group_id' => $group->id,
        ]);

        $this->assertSame([$locationA->id], app(ReportScheduleService::class)->scopeLocationIds($schedule));
        $this->assertNotContains($locationB->id, app(ReportScheduleService::class)->scopeLocationIds($schedule));
    }

    public function test_reports_page_exposes_compact_report_delivery_and_the_manage_action(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $this->act($tenant, $admin);

        /* Step 33B — delivery settings are a compact card with a Manage action. */
        Livewire::test(Reports::class)
            ->assertSee('Report delivery')
            ->assertSee('Manage')
            ->assertActionVisible('automaticReport');
    }

    public function test_schedule_actions_require_manage_reviews_permission(): void
    {
        [$tenant, $admin, $location] = $this->tenantWithLocation();
        $viewer = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);

        $schedule = app(ReportScheduleService::class)->create($tenant, $admin, [
            'cadence' => 'weekly',
            'day_of_week' => 1,
            'send_time' => '08:00',
            'timezone' => 'UTC',
            'scope_type' => 'all',
        ]);

        $this->act($tenant, $viewer);

        Livewire::test(Reports::class)
            ->call('toggleSchedule', $schedule->id)
            ->call('deleteSchedule', $schedule->id);

        $this->assertTrue($schedule->refresh()->is_enabled, 'A view-only user must not disable a schedule.');
        $this->assertDatabaseHas('report_schedules', ['id' => $schedule->id]);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function tenantWithLocation(string $name = 'Venue'): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
            'name' => $name,
            'timezone' => 'UTC',
        ]);

        return [$tenant, $admin, $location];
    }

    private function responsibleRecipient(Tenant $tenant, Location $location, User $user): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            'receives_alerts' => true,
            'receives_tasks' => true,
            'receives_reports' => true,
            'is_primary' => true,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
