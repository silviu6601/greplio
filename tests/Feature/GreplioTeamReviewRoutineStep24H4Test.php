<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\StaffWorkingSchedule;
use App\Models\TeamReviewRoutine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 24H.4 — lightweight team review routine.
 *
 * Reuses StaffWorkingSchedule, location assignment flags and the canonical
 * alert/notification pipeline. One reminder per opted-in location per working
 * day; idempotent via the alert key.
 */
class GreplioTeamReviewRoutineStep24H4Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_disabled_routine_sends_nothing(): void
    {
        [$tenant, $location, $user] = $this->optedInLocation(enabled: false);

        $this->artisan('greplio:team-review-routine:dispatch')->assertSuccessful();

        $this->assertSame(0, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_enabled_routine_creates_one_idempotent_reminder(): void
    {
        [$tenant, $location, $user] = $this->optedInLocation(enabled: true);

        $this->artisan('greplio:team-review-routine:dispatch')->assertSuccessful();
        $this->artisan('greplio:team-review-routine:dispatch')->assertSuccessful();

        $alerts = GreplioAlert::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('alert_type', 'custom')
            ->get();

        $this->assertCount(1, $alerts, 'The routine must not send more than one reminder per working day.');
        $this->assertStringContainsString('team_review_routine:'.$location->id.':', (string) $alerts->first()->alert_key);
        $this->assertStringContainsString('honest', strtolower((string) $alerts->first()->message));
    }

    public function test_routine_skips_when_nobody_works_today(): void
    {
        [$tenant, $location, $user] = $this->optedInLocation(enabled: true, worksToday: false);

        $this->artisan('greplio:team-review-routine:dispatch')->assertSuccessful();

        $this->assertSame(0, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_routine_skips_when_no_assigned_recipient_wants_alerts(): void
    {
        [$tenant, $location, $user] = $this->optedInLocation(enabled: true);

        LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->update(['receives_alerts' => false]);

        $this->artisan('greplio:team-review-routine:dispatch')->assertSuccessful();

        $this->assertSame(0, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_routine_is_tenant_scoped(): void
    {
        [$tenantA, $locationA] = $this->optedInLocation(enabled: true);
        [$tenantB, $locationB] = $this->optedInLocation(enabled: true);

        $this->artisan('greplio:team-review-routine:dispatch --tenant='.$tenantA->id)->assertSuccessful();

        $this->assertSame(1, GreplioAlert::query()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(0, GreplioAlert::query()->where('tenant_id', $tenantB->id)->count());
    }

    public function test_routine_reuses_the_canonical_alert_pipeline(): void
    {
        $source = file_get_contents(app_path('Console/Commands/GreplioTeamReviewRoutineCommand.php'));

        $this->assertStringContainsString('GreplioAlertService', $source);
        $this->assertStringContainsString('createCustomAlert', $source);
        $this->assertStringContainsString('StaffWorkingSchedule', $source);
        // No new notification system and no LMS.
        $this->assertStringNotContainsString('Mail::', $source);
        $this->assertStringNotContainsString('Notification::make', $source);
    }

    public function test_opt_in_action_exists_on_the_locations_table(): void
    {
        $source = file_get_contents(app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php'));

        $this->assertStringContainsString("Action::make('teamReviewRoutine')", $source);
        $this->assertStringContainsString('TeamReviewRoutine::query()->updateOrCreate', $source);
        $this->assertStringContainsString('PERMISSION_MANAGE_REVIEWS', $source);
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: User}
     */
    private function optedInLocation(bool $enabled, bool $worksToday = true): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
            'timezone' => 'UTC',
        ]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_STAFF,
            'receives_alerts' => true,
            'receives_tasks' => true,
            'receives_reports' => false,
            'is_primary' => true,
        ]);

        $dayColumn = strtolower(now('UTC')->format('l')).'_enabled';
        $startColumn = str_replace('_enabled', '_start_time', $dayColumn);
        $endColumn = str_replace('_enabled', '_end_time', $dayColumn);

        // The current Working Hours truth requires a complete window for an
        // enabled day (incomplete legacy schedules are invalid).
        StaffWorkingSchedule::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'timezone' => 'UTC',
            'enabled' => true,
            $dayColumn => $worksToday,
            $startColumn => '09:00',
            $endColumn => '17:00',
        ]);

        TeamReviewRoutine::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_enabled' => $enabled,
            'created_by_user_id' => $user->id,
        ]);

        return [$tenant, $location, $user];
    }
}
