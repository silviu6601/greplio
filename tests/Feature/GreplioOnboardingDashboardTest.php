<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Models\Location;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class GreplioOnboardingDashboardTest extends FeatureTest
{
    public function test_dashboard_widget_renders_progress_for_admin(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('Dashboard')
            ->assertSee('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.')
            ->assertSee('Start by connecting Google')
            ->assertSee('Setup progress')
            ->assertSee('0 of 6 complete')
            ->assertSee('Next: Connect Google Business Profile')
            ->assertSee('Connect Google Business Profile')
            ->assertSee('Confirm location')
            ->assertSee('Choose industry')
            ->assertSee('Set brand voice')
            ->assertSee('Create QR assets')
            ->assertSee('Configure requests/team')
            ->assertSee('Business Profile snapshot = official Google rating and total reviews.')
            ->assertSee('Synced reviews = recent imported review rows.')
            ->assertSee('Help staff ask for honest feedback.')
            ->assertSee('Setup required')
            ->assertSee('Your dashboard will populate after the first location and sync are connected.');
    }

    public function test_dashboard_primary_cta_points_to_google_connection_route(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $onboarding = (new Overview)->dashboardOnboarding();

        $this->assertSame('Connect Google Business Profile', $onboarding['next_action_label']);
        $this->assertSame(LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant), $onboarding['next_action_url']);
    }

    public function test_dashboard_widget_updates_progress(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('Start by connecting Google')
            ->assertSee('1 of 6 complete')
            ->assertSee('17%');
    }

    public function test_dashboard_widget_is_hidden_for_restricted_user(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(Overview::class)
            ->assertSee('View reports and trends')
            ->assertSee('Ask an owner or admin to connect Google Business Profile.')
            ->assertDontSee('data-primary-onboarding-cta', false)
            ->assertDontSee('Connect Google Business Profile</a>', false);
    }

    public function test_rendered_panel_dashboard_prioritizes_onboarding_for_empty_setup(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = $this->get(Dashboard::getUrl(tenant: $tenant))->getContent();

        $this->assertStringContainsString('Finish setup to start monitoring reviews, risks, replies, and growth opportunities.', $html);
        $this->assertStringContainsString('Start by connecting Google', $html);
        $this->assertStringContainsString('Google rating', $html);
        $this->assertStringContainsString('What needs attention', $html);
        $this->assertStringContainsString('Recent activity', $html);
        $this->assertLessThan(strpos($html, 'Google rating'), strpos($html, 'Start by connecting Google'));
        $this->assertLessThan(strpos($html, 'What needs attention'), strpos($html, 'Start by connecting Google'));
        $this->assertLessThan(strpos($html, 'Recent activity'), strpos($html, 'Start by connecting Google'));
        $this->assertLessThan(strpos($html, 'What needs attention'), strpos($html, 'Google rating'));
        $this->assertLessThan(strpos($html, 'Recent activity'), strpos($html, 'Google rating'));
        $this->assertStringNotContainsString('Welcome', substr($html, 0, strpos($html, 'Start by connecting Google')));
        $this->assertStringContainsString('Connect Google Business Profile', $html);
        $this->assertStringContainsString('data-primary-onboarding-cta', $html);
        $this->assertMatchesRegularExpression('/data-primary-onboarding-cta[^>]*>.*Connect Google Business Profile.*<\\/a>/s', $html);
        $this->assertLessThan(strpos($html, 'View setup guide'), strpos($html, 'Connect Google Business Profile'));
        $this->assertStringContainsString('Waiting for Business Profile sync', $html);
        $this->assertStringNotContainsString('Google rating</span><div>0.00</div>', $html);
    }

    public function test_panel_dashboard_preserves_role_aware_onboarding_notice(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $response = $this->get(Dashboard::getUrl(tenant: $tenant));

        $response
            ->assertSee('Ask an owner or admin to connect Google Business Profile.')
            ->assertDontSee('data-primary-onboarding-cta', false);
    }

    public function test_primary_dashboard_cta_falls_back_when_next_action_is_missing(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->actingAs($user);
        Filament::setTenant($tenant);

        $widget = new GreplioGettingStartedWidget;

        $this->assertSame('Open setup guide', $widget->primarySetupLabel([
            'next_action_label' => '',
            'next_action_url' => null,
        ]));
        $this->assertNotSame('', $widget->primarySetupUrl([
            'next_action_label' => '',
            'next_action_url' => null,
        ]));
    }

    public function test_dashboard_onboarding_order_prioritizes_getting_started(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(Overview::class)->html();

        $this->assertLessThan(strpos($html, 'data-what-needs-attention'), strpos($html, 'data-greplio-getting-started-full-width'));
        $this->assertLessThan(strpos($html, 'data-recent-reviews-table'), strpos($html, 'data-greplio-getting-started-full-width'));
        $this->assertLessThan(strpos($html, 'data-overview-kpi-cards'), strpos($html, 'data-greplio-getting-started-full-width'));
        $this->assertLessThan(strpos($html, 'data-what-needs-attention'), strpos($html, 'data-overview-kpi-cards'));
        $this->assertStringNotContainsString('What needs attention today?', $html);
        $this->assertStringContainsString('data-attention-icon', $html);
        $this->assertStringContainsString('data-dashboard-content', $html);
        $this->assertStringContainsString('data-greplio-getting-started-full-width', $html);
        $this->assertStringContainsString('data-primary-onboarding-cta', $html);
        $this->assertStringContainsString('data-setup-step-status="next"', $html);
        $this->assertStringContainsString('md:grid-cols-2 xl:grid-cols-6', $html);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
