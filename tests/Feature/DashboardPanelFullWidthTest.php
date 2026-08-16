<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Http;

class DashboardPanelFullWidthTest extends FeatureTest
{
    public function test_dashboard_panel_uses_full_content_width(): void
    {
        $this->assertSame(
            Width::Full,
            Filament::getPanel('dashboard')->getMaxContentWidth(),
        );
    }

    public function test_non_review_resource_pages_render_at_full_content_width(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->get(LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSee('fi-width-full', false)
            ->assertDontSee('fi-width-7xl', false);

        Http::assertNothingSent();
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
