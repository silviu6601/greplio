<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ReviewGrowth;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioReviewGrowthModuleTest extends FeatureTest
{
    public function test_review_growth_module_page_renders_simple_card_hub_and_preserves_module_sidebar(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertSame($this->expectedModuleSidebarLabels(), $this->sidebarNavigationLabels());

        $this->get(ReviewGrowth::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Get more honest Google reviews with QR assets, safe request templates, and compliant request workflows.')
            ->assertSee('QR Review Assets')
            ->assertSee('Download location-specific QR signs and review links.')
            ->assertSee('Review Requests')
            ->assertSee('Create and manage honest-feedback request campaigns.')
            ->assertSee('Review Request Templates')
            ->assertSee('Create safe wording that asks for honest feedback only.')
            ->assertSee('Review Request Recipients')
            ->assertSee('Manage imported recipients for request campaigns.')
            ->assertSee('Sending Settings')
            ->assertSee('Configure compliant sender details and opt-out handling.')
            ->assertSee('Performance')
            ->assertSee('Track scans, requests, clicks, and review growth when real data is available.')
            ->assertSee('Requests must ask for honest feedback only.')
            ->assertSee('Do not offer incentives')
            ->assertSee('gate requests to happy customers')
            ->assertDontSee('Active QR assets')
            ->assertDontSee('Review requests</div>', false)
            ->assertDontSee('QR scans')
            ->assertDontSee('Tracking not implemented')
            ->assertDontSee('Conversion rate')
            ->assertDontSee('Review Syncs')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('OpenAI');
    }

    public function test_performance_card_is_informational_without_fake_tracking_metrics(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewGrowth::class)
            ->assertSee('Performance')
            ->assertSee('Informational')
            ->assertSee('Track scans, requests, clicks, and review growth when real data is available.')
            ->assertDontSee('QR scan tracking appears after QR assets are used.')
            ->assertDontSee('Tracking not implemented')
            ->assertDontSee('0% conversion')
            ->assertDontSee('Source: QR/link tracking')
            ->assertDontSee('Source: click tracking');
    }

    public function test_review_growth_card_links_are_permission_aware(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewGrowth::class)
            ->assertSee('QR Review Assets')
            ->assertSee('Review Requests')
            ->assertSee('Review Request Templates')
            ->assertSee('Review Request Recipients')
            ->assertSee('Sending Settings')
            ->assertSee('Performance')
            ->assertDontSee('Requires permission');

        $limited = $this->createUser($tenant);
        $this->actingAsDashboardUser($limited, $tenant);

        Livewire::test(ReviewGrowth::class)
            ->assertSee('Requires permission')
            ->assertSee('Informational')
            ->assertSee('QR Review Assets')
            ->assertSee('Review Requests')
            ->assertSee('Review Request Templates')
            ->assertSee('Review Request Recipients')
            ->assertSee('Sending Settings');
    }

    public function test_location_scoped_users_keep_scoped_review_growth_access(): void
    {
        Http::preventStrayRequests();

        $tenant = $this->createTenant();
        $visible = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
            'user_id' => $user->id,
        ]);

        ReviewRequestAsset::factory()->create(['location_id' => $visible->id]);
        ReviewRequestAsset::factory()->create(['location_id' => $hidden->id]);
        ReviewRequestCampaign::factory()->create(['location_id' => $visible->id]);
        ReviewRequestCampaign::factory()->create(['location_id' => $hidden->id]);
        ReviewRequestRecipient::factory()->create(['location_id' => $visible->id]);
        ReviewRequestRecipient::factory()->create(['location_id' => $hidden->id]);
        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame([$visible->id], ReviewRequestAssetResource::getEloquentQuery()->pluck('location_id')->unique()->values()->all());
        $this->assertSame([$visible->id], ReviewRequestCampaignResource::getEloquentQuery()->pluck('location_id')->unique()->values()->all());
        $this->assertSame([$visible->id], ReviewRequestRecipientResource::getEloquentQuery()->pluck('location_id')->unique()->values()->all());

        Livewire::test(ReviewGrowth::class)
            ->assertSee('QR Review Assets')
            ->assertSee('Review Requests');
    }

    public function test_existing_direct_routes_remain_accessible_for_authorized_users(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->get(ReviewRequestAssetResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewRequestCampaignResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewRequestTemplateResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewRequestRecipientResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewRequestSendingSettingResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantOwner(): array
    {
        $tenant = $this->createTenant();
        $owner = $this->createUser($tenant, TenancyPermissionConstants::ownerPermissions(), ['is_admin' => false]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $owner, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $owner];
    }

    /**
     * @return array<int, string>
     */
    private function sidebarNavigationLabels(): array
    {
        return collect(Filament::getCurrentPanel()->getNavigation())
            ->flatMap(fn ($group) => collect($group->getItems())->map(fn ($item): string => $item->getLabel()))
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function expectedModuleSidebarLabels(): array
    {
        return [
            'Command Center',
            'Reviews',
            'Review Growth',
            'Locations & Profiles',
            'Actions',
            'Reports',
            'Settings',
        ];
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
