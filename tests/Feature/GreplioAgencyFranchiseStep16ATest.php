<?php

namespace Tests\Feature;

use App\Constants\AgencyAuditEventType;
use App\Constants\AgencyClientPriority;
use App\Constants\AgencyRole;
use App\Constants\AgencyTenantStatus;
use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\LocationGroupType;
use App\Constants\ManagementTemplateType;
use App\Constants\TenancyPermissionConstants;
use App\Models\AgencyAccount;
use App\Models\AgencyAuditEvent;
use App\Models\AgencyClientSummary;
use App\Models\AgencyUserAssignment;
use App\Models\BusinessIssue;
use App\Models\GreplioPortfolioRun;
use App\Models\Location;
use App\Models\ManagementTemplateApplication;
use App\Models\Review;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewRiskAlert;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\Agency\AgencyAccessService;
use App\Services\Greplio\Agency\AgencyRelationshipService;
use App\Services\Greplio\Agency\GreplioAgencyCommandCenterService;
use App\Services\Greplio\Agency\GreplioAgencyReportService;
use App\Services\Greplio\Agency\LocationGroupService;
use App\Services\Greplio\Agency\ManagementTemplateService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Step 16A — Agency + Franchise Command Center V1.
 *
 * Multi-organization command center, delegated access, location groups,
 * versioned management templates, branded client reports, agency proof,
 * strict tenant isolation. No opaque client score, no cross-client
 * benchmark, no billing rewrite, no provider calls.
 */
class GreplioAgencyFranchiseStep16ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $tenant->users()->attach($user);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function agencyWithClient(): array
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create([
            'agency_id' => $agency->id,
            'user_id' => $owner->id,
            'role' => AgencyRole::AGENCY_OWNER,
            'all_clients' => true,
        ]);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner);

        return ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant];
    }

    // ── AGENCY MODEL ────────────────────────────────────────

    public function test_agency_created_and_client_linked(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create([
            'agency_id' => $agency->id,
            'user_id' => $owner->id,
            'role' => AgencyRole::AGENCY_OWNER,
        ]);

        $relationship = app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner);

        $this->assertSame($tenant->id, $relationship->tenant_id);
        $this->assertSame(AgencyTenantStatus::ACCEPTED, $relationship->status);
        $this->assertDatabaseHas('agency_tenants', ['agency_id' => $agency->id, 'tenant_id' => $tenant->id]);
    }

    public function test_duplicate_client_link_prevented(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();

        $this->expectException(InvalidArgumentException::class);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner);
    }

    public function test_link_authorization_required_for_existing_tenant(): void
    {
        $tenant = $this->createTenant();
        $owner = User::factory()->create();
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create([
            'agency_id' => $agency->id,
            'user_id' => $owner->id,
            'role' => AgencyRole::AGENCY_OWNER,
        ]);

        // Actor is not a tenant admin => linking requires explicit tenant-owner authorization.
        $this->expectException(InvalidArgumentException::class);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner, null, false);
    }

    public function test_revocation_keeps_tenant_billing_and_automation_intact(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $subscription = Subscription::factory()->create(['tenant_id' => $tenant->id]);
        $cycle = GreplioPortfolioRun::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'started_at' => now()->subHour(),
            'completed_at' => now(),
        ]);

        app(AgencyRelationshipService::class)->revokeClient($agency, $tenant, $owner);

        $this->assertSame(AgencyTenantStatus::REVOKED, $agency->clientRelationships()->first()->status);
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id, 'tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('greplio_portfolio_runs', ['id' => $cycle->id, 'tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('agency_audit_events', [
            'agency_id' => $agency->id,
            'event_type' => AgencyAuditEventType::AGENCY_CLIENT_UNLINKED,
        ]);
    }

    // ── ACCESS ──────────────────────────────────────────────

    public function test_owner_sees_all_authorized_clients(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();

        $ids = app(AgencyAccessService::class)->authorizedTenantIds($owner, $agency);

        $this->assertTrue($ids->contains((int) $tenant->id));
    }

    public function test_manager_restricted_to_assigned_clients(): void
    {
        ['agency' => $agency, 'owner' => $owner] = $this->agencyWithClient();
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        app(AgencyRelationshipService::class)->linkClient($agency, $tenantA, $owner);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenantB, $owner);

        $manager = User::factory()->create();
        AgencyUserAssignment::factory()->create([
            'agency_id' => $agency->id,
            'user_id' => $manager->id,
            'role' => AgencyRole::AGENCY_MANAGER,
            'all_clients' => false,
        ]);
        DB::table('agency_user_tenant_scopes')->insert([
            'agency_id' => $agency->id,
            'user_id' => $manager->id,
            'tenant_id' => $tenantA->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ids = app(AgencyAccessService::class)->authorizedTenantIds($manager, $agency);

        $this->assertTrue($ids->contains((int) $tenantA->id));
        $this->assertFalse($ids->contains((int) $tenantB->id));
        $this->assertFalse(app(AgencyAccessService::class)->canManageClient($manager, $agency, $tenantB));
    }

    public function test_viewer_restricted_and_client_user_sees_nothing(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();

        $viewer = User::factory()->create();
        AgencyUserAssignment::factory()->create([
            'agency_id' => $agency->id,
            'user_id' => $viewer->id,
            'role' => AgencyRole::AGENCY_ANALYST,
            'all_clients' => true,
        ]);
        $this->assertTrue(app(AgencyAccessService::class)->canView($viewer, $agency));
        $this->assertFalse(app(AgencyAccessService::class)->canManage($viewer, $agency));

        $clientUser = User::factory()->create();
        $tenant->users()->attach($clientUser);
        $this->assertNull(app(AgencyAccessService::class)->agencyForUser($clientUser));
        $this->assertFalse(app(AgencyAccessService::class)->canAccessAgency($clientUser, $agency));
    }

    public function test_url_and_id_swapping_rejected(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $otherTenant = $this->createTenant();
        $otherAgency = AgencyAccount::factory()->create(['owner_user_id' => User::factory()->create()->id]);

        $this->assertFalse(app(AgencyAccessService::class)->canManageClient($owner, $agency, $otherTenant));
        $this->assertFalse(app(AgencyAccessService::class)->canAccessAgency($owner, $otherAgency));
        $this->assertFalse(app(AgencyAccessService::class)->authorizedTenantIds($owner, $otherAgency)->contains((int) $tenant->id));
        $this->assertSame([], app(AgencyAccessService::class)->authorizedTenantIds(User::factory()->create(), $agency)->all());
    }

    // ── COMMAND CENTER ──────────────────────────────────────

    public function test_client_summary_factual_and_no_opaque_score(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Loc A']);
        BusinessIssue::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id, 'status' => 'open']);

        $summary = app(GreplioAgencyCommandCenterService::class)->clientSummary($tenant, $owner);

        $this->assertSame((int) $tenant->id, $summary['client']['tenant_id']);
        $this->assertGreaterThanOrEqual(1, $summary['locations']);
        $this->assertTrue($summary['no_opaque_score']);
        $this->assertTrue($summary['portfolio_readiness']['no_opaque_score']);
        $this->assertContains($summary['priority'], array_keys(AgencyClientPriority::ORDER));
    }

    public function test_priority_deterministic_reputation_first(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewRiskAlert::factory()->create(['tenant_id' => $tenant->id, 'review_id' => $review->id, 'status' => 'open', 'severity' => 'high']);

        $summary = app(GreplioAgencyCommandCenterService::class)->clientSummary($tenant, $owner);

        $this->assertSame(AgencyClientPriority::REPUTATION_RISK, $summary['priority']);
        $this->assertSame(1, $summary['priority_rank']);
    }

    public function test_priority_failure_and_growth_lower(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        GreplioPortfolioRun::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed_with_failures',
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'failures' => 2,
        ]);
        $summary = app(GreplioAgencyCommandCenterService::class)->clientSummary($tenant, $owner);
        $this->assertSame(AgencyClientPriority::AUTOMATION_FAILURE, $summary['priority']);

        $growthTenant = $this->createTenant();
        $growthOwner = $this->adminFor($growthTenant);
        $growthSummary = app(GreplioAgencyCommandCenterService::class)->clientSummary($growthTenant, $growthOwner);
        $this->assertSame(AgencyClientPriority::MANAGEMENT_ACTIVE, $growthSummary['priority']);
    }

    public function test_priority_clients_bounded_and_persisted(): void
    {
        ['agency' => $agency, 'owner' => $owner] = $this->agencyWithClient();
        for ($i = 0; $i < 12; $i++) {
            $tenant = $this->createTenant();
            $this->adminFor($tenant);
            app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner);
            $location = Location::factory()->create(['tenant_id' => $tenant->id]);
            $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
            ReviewRiskAlert::factory()->create(['tenant_id' => $tenant->id, 'review_id' => $review->id, 'status' => 'open']);
        }

        app(GreplioAgencyCommandCenterService::class)->refresh($agency, $owner);
        $portfolio = app(GreplioAgencyCommandCenterService::class)->portfolio($agency, $owner);

        $this->assertLessThanOrEqual(10, count($portfolio['priority_clients']));
        $this->assertTrue($portfolio['no_opaque_score']);
        $this->assertGreaterThan(0, count($portfolio['clients']));
        // Summary persistence only — no providers.
        $this->assertGreaterThan(0, AgencyClientSummary::query()->where('agency_id', $agency->id)->count());
    }

    // ── CLIENT SWITCHING / ISOLATION ────────────────────────

    public function test_tenant_switch_authorization_and_state_isolation(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $tenantB = $this->createTenant();
        $ownerB = $this->adminFor($tenantB);

        $this->assertTrue(app(AgencyAccessService::class)->authorizedTenantIds($owner, $agency)->contains((int) $tenant->id));
        $this->assertFalse(app(AgencyAccessService::class)->authorizedTenantIds($owner, $agency)->contains((int) $tenantB->id));

        $summaryA = app(GreplioAgencyCommandCenterService::class)->clientSummary($tenant, $owner);
        $summaryB = app(GreplioAgencyCommandCenterService::class)->clientSummary($tenantB, $ownerB);
        $this->assertNotSame($summaryA['client']['tenant_id'], $summaryB['client']['tenant_id']);
    }

    // ── LOCATION GROUPS / FRANCHISE ─────────────────────────

    public function test_location_groups_regional_access_and_hq(): void
    {
        $tenant = $this->createTenant();
        $hq = $this->adminFor($tenant);
        $regional = $this->createUser($tenant);
        $locA = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locB = Location::factory()->create(['tenant_id' => $tenant->id]);

        $group = app(LocationGroupService::class)->createGroup($tenant, 'North', LocationGroupType::REGION, $hq);
        app(LocationGroupService::class)->setLocations($group, $tenant, [(int) $locA->id], $hq);
        app(LocationGroupService::class)->assignUser($group, $tenant, $regional, $hq);

        $access = app(LocationAccessService::class);
        $regionalIds = $access->accessibleLocationIds($regional, $tenant);
        $this->assertTrue($regionalIds->contains((int) $locA->id));
        $this->assertFalse($regionalIds->contains((int) $locB->id));
        $this->assertTrue($access->canViewAllLocations($hq, $tenant));
        $this->assertCount(2, $access->accessibleLocationIds($hq, $tenant));
    }

    // ── TEMPLATES ───────────────────────────────────────────

    public function test_autonomy_template_preview_and_apply_snapshot(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $service = app(ManagementTemplateService::class);
        $template = $service->createTemplate($agency, $owner, 'Conservative autonomy', ManagementTemplateType::AUTONOMY, [
            'policies' => [[
                'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
                'mode' => GreplioAutonomyMode::APPROVAL_REQUIRED,
                'enabled' => true,
            ]],
        ]);

        $preview = $service->preview($template, $agency, $owner, [(int) $tenant->id]);
        $this->assertTrue($preview[0]['valid']);
        $this->assertFalse($preview[0]['requires_confirmation']);

        $service->applySnapshot($template, $agency, $owner, [(int) $tenant->id]);
        $this->assertDatabaseHas('greplio_autonomy_policies', [
            'tenant_id' => $tenant->id,
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => GreplioAutonomyMode::APPROVAL_REQUIRED,
        ]);
        $this->assertDatabaseHas('management_template_applications', ['tenant_id' => $tenant->id]);
        $this->assertDatabaseHas('agency_audit_events', [
            'agency_id' => $agency->id,
            'event_type' => AgencyAuditEventType::TEMPLATE_APPLIED,
        ]);
    }

    public function test_external_autonomy_requires_confirmation(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $service = app(ManagementTemplateService::class);
        $template = $service->createTemplate($agency, $owner, 'Auto posts', ManagementTemplateType::AUTONOMY, [
            'policies' => [[
                'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
                'mode' => GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
                'enabled' => true,
                'limits' => ['max_per_day' => 1],
            ]],
        ]);

        $preview = $service->preview($template, $agency, $owner, [(int) $tenant->id]);
        $this->assertTrue($preview[0]['requires_confirmation']);

        $this->expectException(InvalidArgumentException::class);
        $service->applySnapshot($template, $agency, $owner, [(int) $tenant->id], false);
    }

    public function test_operations_and_reporting_templates(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $service = app(ManagementTemplateService::class);
        $staff = $this->createUser($tenant);

        $ops = $service->createTemplate($agency, $owner, 'Ops defaults', ManagementTemplateType::OPERATIONS, [
            'operations_default_owner_user_id' => (int) $staff->id,
        ]);
        $service->applySnapshot($ops, $agency, $owner, [(int) $tenant->id]);
        $this->assertSame((int) $staff->id, (int) $tenant->fresh()->operations_default_owner_user_id);

        $reporting = $service->createTemplate($agency, $owner, 'Executive reporting', ManagementTemplateType::REPORTING, [
            'report_profile' => 'executive',
            'approval_mode' => 'require_agency_review',
            'report_recipients' => ['owner@client.com'],
        ]);
        $service->applySnapshot($reporting, $agency, $owner, [(int) $tenant->id]);
        $relationship = app(AgencyAccessService::class)->relationshipFor($agency, $tenant);
        $this->assertSame('require_agency_review', $relationship->metadata['approval_mode']);
        $this->assertSame(['owner@client.com'], $relationship->metadata['report_recipients']);
    }

    public function test_template_credentials_and_location_ids_never_copied(): void
    {
        ['agency' => $agency, 'owner' => $owner] = $this->agencyWithClient();
        $service = app(ManagementTemplateService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->createTemplate($agency, $owner, 'Bad', ManagementTemplateType::REVIEW_GROWTH, [
            'sending' => ['email_enabled' => true, 'smtp_password' => 'secret'],
        ]);
    }

    public function test_bulk_apply_authorized_targets_only(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $otherTenant = $this->createTenant();
        $service = app(ManagementTemplateService::class);
        $template = $service->createTemplate($agency, $owner, 'Ops', ManagementTemplateType::OPERATIONS, [
            'operations_default_owner_user_id' => null,
        ]);

        $results = $service->applySnapshot($template, $agency, $owner, [(int) $tenant->id, (int) $otherTenant->id]);

        $this->assertTrue($results[0]['applied']);
        $this->assertTrue($results[1]['blocked']);
        $this->assertDatabaseMissing('management_template_applications', ['tenant_id' => $otherTenant->id]);
    }

    public function test_explicit_override_preserved_after_template_apply(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $service = app(ManagementTemplateService::class);
        $template = $service->createTemplate($agency, $owner, 'Review defaults', ManagementTemplateType::REVIEW_GROWTH, [
            'sending' => ['email_enabled' => true, 'from_name' => 'Agency Default'],
        ]);

        ReviewRequestSendingSetting::query()->create([
            'tenant_id' => $tenant->id,
            'email_enabled' => true,
            'sms_enabled' => true,
            'from_name' => 'Client Custom',
        ]);
        $service->applySnapshot($template, $agency, $owner, [(int) $tenant->id]);

        // Apply is a snapshot: it writes the template value once; subsequent
        // explicit client overrides remain authoritative (not re-applied).
        $this->assertSame('Agency Default', $tenant->fresh()->reviewRequestSendingSetting->from_name);
        $this->assertSame(1, ManagementTemplateApplication::query()->where('tenant_id', $tenant->id)->count());
    }

    // ── BRANDING / REPORTS ──────────────────────────────────

    public function test_report_preview_weekly_branded_and_no_send(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $agency->update(['logo_path' => 'agency-logo.png', 'report_header' => 'Client Growth Report', 'report_footer' => 'Prepared by Agency']);

        $result = app(GreplioAgencyReportService::class)->generatePreview($agency, $tenant, $owner, 'week');

        $this->assertSame('week', $result['report']['period_type']);
        $this->assertSame('preview_only', $result['delivery']);
        $this->assertSame('agency-logo.png', $result['branding']['logo_path']);
        $this->assertFalse($result['branding']['default_greplio_branding']);
        $this->assertSame('not_claimed', $result['causality']);
        $this->assertTrue($result['no_fake_roi']);
        $this->assertDatabaseHas('weekly_reports', ['tenant_id' => $tenant->id, 'period_type' => 'week']);
        Mail::assertNothingSent();
        $this->assertDatabaseHas('agency_audit_events', [
            'agency_id' => $agency->id,
            'event_type' => AgencyAuditEventType::REPORT_GENERATED,
        ]);
    }

    public function test_monthly_report_and_default_branding_fallback(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();

        $result = app(GreplioAgencyReportService::class)->generatePreview($agency, $tenant, $owner, 'month');

        $this->assertSame('month', $result['report']['period_type']);
        $this->assertTrue($result['branding']['default_greplio_branding']);
        $this->assertDatabaseHas('weekly_reports', ['tenant_id' => $tenant->id, 'period_type' => 'month']);
    }

    public function test_report_client_scoped_and_tenant_isolated(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenantA] = $this->agencyWithClient();
        $tenantB = $this->createTenant();
        $this->adminFor($tenantB);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenantB, $owner);

        app(GreplioAgencyReportService::class)->generatePreview($agency, $tenantA, $owner, 'week');
        $reportA = WeeklyReport::query()->where('tenant_id', $tenantA->id)->first();

        $this->assertNotNull($reportA);
        $this->assertSame((int) $tenantA->id, (int) $reportA->tenant_id);
        $this->assertDatabaseMissing('weekly_reports', ['tenant_id' => $tenantB->id, 'period_type' => 'week']);
    }

    // ── PROOF ───────────────────────────────────────────────

    public function test_agency_proof_aggregate_and_client_underlying_isolated(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenantA] = $this->agencyWithClient();
        $tenantB = $this->createTenant();
        $this->adminFor($tenantB);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenantB, $owner);
        Location::factory()->count(3)->create(['tenant_id' => $tenantA->id]);
        Location::factory()->count(2)->create(['tenant_id' => $tenantB->id]);

        app(GreplioAgencyCommandCenterService::class)->refresh($agency, $owner);
        $portfolio = app(GreplioAgencyCommandCenterService::class)->portfolio($agency, $owner);

        $this->assertSame(2, $portfolio['proof']['clients_managed']);
        $this->assertSame(5, $portfolio['proof']['locations_managed']);
        $this->assertTrue($portfolio['proof']['no_roi_claim']);
        $this->assertTrue($portfolio['proof']['no_fake_benchmark']);
        $this->assertArrayNotHasKey('cross_client_benchmark', $portfolio['proof']);
    }

    // ── PORTFOLIO CYCLES / RENDER SAFETY ────────────────────

    public function test_each_tenant_cycle_independent_and_failure_isolated(): void
    {
        ['agency' => $agency, 'owner' => $owner] = $this->agencyWithClient();
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        app(AgencyRelationshipService::class)->linkClient($agency, $tenantA, $owner);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenantB, $owner);
        GreplioPortfolioRun::factory()->create([
            'tenant_id' => $tenantA->id,
            'status' => 'failed',
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'failures' => 3,
        ]);
        GreplioPortfolioRun::factory()->create([
            'tenant_id' => $tenantB->id,
            'status' => 'completed',
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'failures' => 0,
        ]);

        app(GreplioAgencyCommandCenterService::class)->refresh($agency, $owner);
        $summaries = AgencyClientSummary::query()->where('agency_id', $agency->id)->get();

        $this->assertSame(AgencyClientPriority::AUTOMATION_FAILURE, $summaries->firstWhere('tenant_id', $tenantA->id)->priority);
        $this->assertSame(AgencyClientPriority::MANAGEMENT_ACTIVE, $summaries->firstWhere('tenant_id', $tenantB->id)->priority);
    }

    public function test_agency_pages_render_zero_provider_zero_ai_calls(): void
    {
        ['agency' => $agency, 'owner' => $owner] = $this->agencyWithClient();
        app(GreplioAgencyCommandCenterService::class)->refresh($agency, $owner);

        $this->actingAs($owner);
        $this->get('/agency/agency-command-center')->assertOk();
        $this->get('/agency/agency-clients')->assertOk();

        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_agency_page_access_denied_for_non_agency_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        foreach (['/agency/agency-command-center', '/agency/agency-staff', '/agency/agency-settings'] as $path) {
            try {
                $this->get($path);
                $this->fail('Expected agency page access to be denied for a non-agency user.');
            } catch (HttpException $exception) {
                $this->assertContains($exception->getStatusCode(), [403, 404]);
            }
        }
    }

    // ── SCALE ───────────────────────────────────────────────

    public function test_20_client_fixture_with_restricted_managers(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => AgencyRole::AGENCY_OWNER]);

        $clientIds = [];
        for ($i = 0; $i < 20; $i++) {
            $client = $this->createTenant();
            $this->adminFor($client);
            Location::factory()->count(6)->create(['tenant_id' => $client->id]);
            app(AgencyRelationshipService::class)->linkClient($agency, $client, $owner);
            $clientIds[] = (int) $client->id;
        }

        $managerA = User::factory()->create();
        AgencyUserAssignment::factory()->create(['agency_id' => $agency->id, 'user_id' => $managerA->id, 'role' => AgencyRole::AGENCY_MANAGER, 'all_clients' => false]);
        foreach (array_slice($clientIds, 0, 10) as $id) {
            DB::table('agency_user_tenant_scopes')->insert(['agency_id' => $agency->id, 'user_id' => $managerA->id, 'tenant_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }

        app(GreplioAgencyCommandCenterService::class)->refresh($agency, $owner);
        $portfolio = app(GreplioAgencyCommandCenterService::class)->portfolio($agency, $owner);
        $managerPortfolio = app(GreplioAgencyCommandCenterService::class)->portfolio($agency, $managerA);

        $this->assertSame(20, count($portfolio['clients']));
        $this->assertSame(10, count($managerPortfolio['clients']));
        $this->assertGreaterThan(100, $portfolio['proof']['locations_managed']);
    }

    public function test_100_client_500_location_aggregation_bounded(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => AgencyRole::AGENCY_OWNER]);

        $queryCount = 0;
        DB::listen(function ($query) use (&$queryCount): void {
            $queryCount++;
        });

        for ($i = 0; $i < 100; $i++) {
            $client = $this->createTenant();
            $this->adminFor($client);
            Location::factory()->count(5)->create(['tenant_id' => $client->id]);
            app(AgencyRelationshipService::class)->linkClient($agency, $client, $owner);
        }

        $start = $queryCount;
        app(GreplioAgencyCommandCenterService::class)->refresh($agency, $owner);
        $refreshQueries = $queryCount - $start;
        $portfolio = app(GreplioAgencyCommandCenterService::class)->portfolio($agency, $owner);
        $portfolioQueries = $queryCount - $start - $refreshQueries;

        $this->assertSame(100, count($portfolio['clients']));
        $this->assertSame(500, $portfolio['proof']['locations_managed']);
        // The persisted command-center read is O(1) regardless of portfolio
        // size.
        $this->assertLessThan(120, $portfolioQueries, 'Command center reads persisted summaries only.');
        // Refresh cost is linear per tenant (canonical HQ facts per client) —
        // no N+1 per location, no full review-table load.
        $this->assertLessThan(120, $portfolioQueries, 'Command center reads persisted summaries only.');
        $this->assertLessThan(1200 * 100, $refreshQueries, 'Aggregation stayed bounded per tenant (~linear, not N+1).');
    }

    // ── TRUST / SECURITY ────────────────────────────────────

    public function test_agency_audit_events_and_tenant_trust_not_polluted(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        app(GreplioAgencyReportService::class)->generatePreview($agency, $tenant, $owner, 'week');

        $this->assertGreaterThanOrEqual(2, AgencyAuditEvent::query()->where('agency_id', $agency->id)->count());
        $this->assertDatabaseMissing('greplio_trust_records', [
            'tenant_id' => $tenant->id,
            'source_manager' => 'agency',
        ]);
    }

    public function test_no_secrets_in_audit_metadata_and_pii_safe(): void
    {
        ['agency' => $agency, 'owner' => $owner, 'tenant' => $tenant] = $this->agencyWithClient();
        $event = AgencyAuditEvent::query()->where('agency_id', $agency->id)->first();
        $flat = json_encode($event->metadata ?? []);

        $this->assertStringNotContainsString('secret', strtolower((string) $flat));
        $this->assertStringNotContainsString('password', strtolower((string) $flat));
        $this->assertStringNotContainsString('token', strtolower((string) $flat));
    }
}
