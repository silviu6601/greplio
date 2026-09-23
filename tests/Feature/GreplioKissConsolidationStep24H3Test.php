<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReportPeriodType;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\AdvancedMonitoring;
use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Filament\Dashboard\Pages\HelpAndSetup;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\Integrations;
use App\Filament\Dashboard\Pages\LocationGroups;
use App\Filament\Dashboard\Pages\Members;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Pages\PlanAndBilling;
use App\Filament\Dashboard\Pages\Reports;
use App\Filament\Dashboard\Pages\TrustActivity;
use App\Filament\Dashboard\Resources\AlertNotificationDeliveries\AlertNotificationDeliveryResource;
use App\Filament\Dashboard\Resources\CustomerDataConnections\CustomerDataConnectionResource;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * Step 24H.3 — KISS consolidation wave.
 *
 * One destination per customer job; consolidated jobs stay reachable through
 * their hub and their canonical route.
 */
class GreplioKissConsolidationStep24H3Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_consolidation_hubs_are_reachable(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        foreach ([Reports::class, Members::class, Integrations::class, PlanAndBilling::class, HelpAndSetup::class] as $hub) {
            $this->get($hub::getUrl([], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        }
    }

    public function test_hidden_destinations_remain_routable(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        // Consolidated jobs keep their canonical routes (compatibility).
        $urls = [
            WeeklyReportResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            MonthlyValueReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            GreplioAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationDeliveryResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            InvitationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            CustomerDataConnectionResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant),
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_overview_redirects_to_the_dashboard(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        $this->get(Overview::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertRedirect(DashboardPage::getUrl(tenant: $tenant));
    }

    public function test_dashboard_exposes_a_view_all_attention_items_path(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->location($tenant);
        $tenant->update(['go_live_state' => 'live']);
        $this->act($tenant, $admin);

        // Rendered through the real panel page so the attention widget is
        // present, exactly as a customer sees it.
        $this->get(DashboardPage::getUrl(tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('View all attention items');
    }

    public function test_report_type_mapping_uses_customer_facing_labels(): void
    {
        $this->assertSame('Weekly', Reports::reportTypeLabel(ReportPeriodType::CUSTOMER_WEEKLY));
        $this->assertSame('Monthly', Reports::reportTypeLabel(ReportPeriodType::MONTHLY_VALUE_REVIEW));
        $this->assertSame('Daily', Reports::reportTypeLabel(ReportPeriodType::DAILY));
        $this->assertSame('Custom range', Reports::reportTypeLabel(ReportPeriodType::CUSTOM));
    }

    public function test_reports_is_the_only_visible_entry_for_consolidated_report_pages(): void
    {
        $this->assertTrue(Reports::shouldRegisterNavigation());
        $this->assertFalse(CustomerSummary::shouldRegisterNavigation());
        $this->assertFalse(WeeklyReportResource::shouldRegisterNavigation());
        $this->assertFalse(MonthlyValueReviewResource::shouldRegisterNavigation());
        $this->assertFalse(GrowthAndIssues::shouldRegisterNavigation());
        $this->assertFalse(HqIntelligence::shouldRegisterNavigation());
    }

    public function test_single_location_tenant_sees_no_hq_concepts_on_reports(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->location($tenant);
        $this->act($tenant, $admin);

        Livewire::test(Reports::class)->assertDontSee('Multi-location');
    }

    public function test_multi_location_tenant_sees_hq_context_on_reports(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->location($tenant);
        $this->location($tenant);
        $this->act($tenant, $admin);

        Livewire::test(Reports::class)->assertSee('Multi-location');
    }

    public function test_members_page_lists_people_and_points_at_invitations(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        Livewire::test(Members::class)
            ->assertSee('Members')
            ->assertSee('Invite member')
            ->assertSee('View invitations')
            /* The invitation list is its own Team page, so the members screen must
               not repeat invitation management next to the roster. */
            ->assertDontSee('Pending invitations');
    }

    public function test_integrations_hub_keeps_both_source_jobs_distinct(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        Livewire::test(Integrations::class)
            ->assertSee('Customer data sources')
            ->assertSee('Review sources')
            ->assertSee('Google connection lives with your locations');
    }

    public function test_plan_and_billing_hub_keeps_canonical_billing_routes(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        Livewire::test(PlanAndBilling::class)
            ->assertSee('Plan and usage')
            ->assertSee('Subscription')
            ->assertSee('Payments and invoices')
            ->assertSee('Orders');

        $this->assertStringContainsString('/subscriptions', PlanAndBilling::subscriptionUrl());
        $this->assertStringContainsString('/transactions', PlanAndBilling::paymentsUrl());
        $this->assertStringContainsString('/orders', PlanAndBilling::ordersUrl());
    }

    public function test_help_hub_hides_the_demo_for_established_customers(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $tenant->update(['go_live_state' => 'live']);
        $this->act($tenant, $admin);

        Livewire::test(HelpAndSetup::class)
            ->assertSee('Getting started')
            ->assertSee('How Greplio works')
            ->assertDontSee('Explore the demo');
    }

    public function test_working_hours_is_a_team_destination_and_stays_routable(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        $this->assertTrue(StaffWorkingScheduleResource::shouldRegisterNavigation());
        $this->assertSame('Team', StaffWorkingScheduleResource::getNavigationGroup());
        $this->assertSame('Working Hours', StaffWorkingScheduleResource::getNavigationLabel());

        $this->get(StaffWorkingScheduleResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful();
    }

    public function test_activity_and_monitoring_and_location_groups_leave_navigation(): void
    {
        foreach ([
            GreplioAlertResource::class,
            TrustActivity::class,
            AlertNotificationDeliveryResource::class,
            AdvancedMonitoring::class,
            LocationGroups::class,
        ] as $hidden) {
            $this->assertFalse($hidden::shouldRegisterNavigation(), $hidden.' must not be a primary navigation destination.');
        }
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantWithAdmin(): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $admin];
    }

    private function location(Tenant $tenant): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
