<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Widgets\GreplioGettingStartedWidget;
use App\Models\BrandVoiceSetting;
use App\Models\ExternalLocationIdentity;
use App\Models\IndustryOnboardingSetting;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestSendingSetting;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class GreplioOnboardingDashboardTest extends FeatureTest
{
    public function test_dashboard_primary_cta_points_to_google_connection_route(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $onboarding = (new Overview)->dashboardOnboarding();

        $this->assertSame('Add Location', $onboarding['next_action_label']);
        $this->assertSame(LocationResource::getUrl('add-from-google', [], true, 'dashboard', tenant: $tenant), $onboarding['next_action_url']);
    }

    public function test_rendered_panel_dashboard_prioritizes_onboarding_for_empty_setup(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = $this->get(Dashboard::getUrl(tenant: $tenant))->getContent();

        $this->assertStringContainsString('Finish setup to start monitoring', $html);
        $this->assertStringContainsString('data-greplio-activation-home', $html);
        $this->assertStringContainsString('Add your locations', $html);
        $this->assertStringContainsString('data-primary-onboarding-cta', $html);
        $this->assertStringContainsString('View setup guide', $html);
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
            ->assertSee('Ask an owner or admin to add a location.')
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

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    public function test_setup_card_says_monitoring_is_ready_when_complete(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $this->seedCompleteSetup($tenant, $user);

        $widget = new GreplioGettingStartedWidget;
        $summary = $widget->setupSummary();

        $this->assertNotNull($summary);
        $this->assertTrue($summary['complete']);

        $rendered = Livewire::test(GreplioGettingStartedWidget::class)
            ->html();

        $this->assertStringContainsString('Monitoring is ready', $rendered);
        $this->assertStringNotContainsString('Start by connecting Google', $rendered);
    }

    public function test_setup_card_says_start_by_connecting_google_when_incomplete(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $rendered = Livewire::test(GreplioGettingStartedWidget::class)
            ->html();

        $this->assertStringContainsString('Start by connecting Google', $rendered);
        $this->assertStringNotContainsString('Monitoring is ready', $rendered);
    }

    /**
     * Seed the minimum data needed for a complete onboarding checklist.
     */
    private function seedCompleteSetup($tenant, $user): void
    {
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        IndustryOnboardingSetting::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'email' => fake()->safeEmail(),
            'user_id' => $user->id,
        ]);
        ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'email_enabled' => true,
            'compliance_acknowledged_at' => now(),
        ]);
    }
}
