<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\Team;
use App\Models\User;
use App\Services\Greplio\AlertNotificationPreferenceService;
use App\Services\Greplio\Notifications\GreplioNotificationRoutingService;
use App\Services\TeamService;
use App\Services\TenantPermissionService;

class GreplioNotificationRoutingServiceTest extends FeatureTest
{
    public function test_risk_alert_routes_to_assigned_location_manager(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->assignedUser($tenant, $location, receivesAlerts: true);

        $recipients = $this->service()->recipientsForLocation($tenant, $location, GreplioAlertType::RISKY_REVIEW_DETECTED);

        $this->assertSame([$manager->id], $recipients->pluck('id')->all());
    }

    public function test_risk_alert_routes_to_assigned_team_members_when_enabled(): void
    {
        config(['app.teams_enabled' => true]);

        [$tenant, $location] = $this->tenantLocation();
        $member = $this->createUser($tenant);
        $team = Team::factory()->create(['tenant_id' => $tenant->id]);
        app(TeamService::class)->addUserToTeam($member, $team, $tenant);
        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'team_id' => $team->id,
            'receives_alerts' => true,
        ]);

        $recipients = $this->service()->recipientsForLocation($tenant, $location, GreplioAlertType::RISKY_REVIEW_DETECTED);

        $this->assertSame([$member->id], $recipients->pluck('id')->all());
    }

    public function test_high_severity_risk_alert_includes_hq_admin(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $recipients = $this->service()->recipientsForLocation($tenant, $location, GreplioAlertType::RISKY_REVIEW_DETECTED, [
            'severity' => GreplioAlertSeverity::CRITICAL,
        ]);

        $this->assertContains($admin->id, $recipients->pluck('id')->all());
    }

    public function test_other_location_blocked_duplicates_and_disabled_flags_are_excluded(): void
    {
        config(['app.teams_enabled' => true]);

        [$tenant, $location] = $this->tenantLocation();
        $otherLocation = Location::factory()->create(['tenant_id' => $tenant->id]);
        $recipient = $this->assignedUser($tenant, $location, receivesAlerts: true);
        $this->assignedUser($tenant, $otherLocation, receivesAlerts: true);
        $this->assignedUser($tenant, $location, receivesAlerts: false);
        $blocked = $this->assignedUser($tenant, $location, receivesAlerts: true);
        $blocked->update(['is_blocked' => true]);

        $team = Team::factory()->create(['tenant_id' => $tenant->id]);
        app(TeamService::class)->addUserToTeam($recipient, $team, $tenant);
        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'team_id' => $team->id,
            'receives_alerts' => true,
        ]);

        $recipients = $this->service()->recipientsForLocation($tenant, $location, GreplioAlertType::NEGATIVE_REVIEW_DETECTED);

        $this->assertSame([$recipient->id], $recipients->pluck('id')->all());
    }

    public function test_notification_preferences_are_respected(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->assignedUser($tenant, $location, receivesAlerts: true);

        app(AlertNotificationPreferenceService::class)->updatePreference(
            $tenant,
            $manager,
            AlertNotificationChannel::IN_APP,
            GreplioAlertType::RISKY_REVIEW_DETECTED,
            false,
        );

        $recipients = $this->service()->recipientsForLocation($tenant, $location, GreplioAlertType::RISKY_REVIEW_DETECTED);

        $this->assertTrue($recipients->isEmpty());
    }

    public function test_ui_event_alias_preference_is_respected_for_existing_alert_types(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->assignedUser($tenant, $location, receivesAlerts: true);

        app(AlertNotificationPreferenceService::class)->updatePreference(
            $tenant,
            $manager,
            AlertNotificationChannel::IN_APP,
            GreplioAlertType::RISKY_REVIEW,
            false,
        );

        $recipients = $this->service()->recipientsForLocation($tenant, $location, GreplioAlertType::RISKY_REVIEW_DETECTED);

        $this->assertTrue($recipients->isEmpty());
    }

    public function test_task_assigned_preference_is_respected(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->assignedUser($tenant, $location, receivesTasks: true);

        app(AlertNotificationPreferenceService::class)->updatePreference(
            $tenant,
            $manager,
            AlertNotificationChannel::IN_APP,
            GreplioAlertType::TASK_ASSIGNED,
            false,
        );

        $recipients = $this->service()->recipientsForLocation($tenant, $location, GreplioAlertType::TASK_ASSIGNED);

        $this->assertTrue($recipients->isEmpty());
    }

    public function test_report_recipients_respect_report_flags_and_hq_access(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $reportRecipient = $this->assignedUser($tenant, $location, receivesReports: true);
        $this->assignedUser($tenant, $location, receivesReports: false);
        $hqUser = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS]);

        $recipients = $this->service()->recipientsForLocation($tenant, $location, 'weekly_report');

        $this->assertEqualsCanonicalizing([$reportRecipient->id, $hqUser->id], $recipients->pluck('id')->all());
    }

    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function assignedUser($tenant, Location $location, bool $receivesAlerts = false, bool $receivesTasks = false, bool $receivesReports = false): User
    {
        $user = $this->createUser($tenant);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            'receives_alerts' => $receivesAlerts,
            'receives_tasks' => $receivesTasks,
            'receives_reports' => $receivesReports,
        ]);

        return $user;
    }

    private function service(): GreplioNotificationRoutingService
    {
        return app(GreplioNotificationRoutingService::class);
    }
}
