<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ReviewGrowth;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewRequestTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioReviewGrowthModuleTest extends FeatureTest
{
    public function test_review_growth_module_page_renders_workspace_sections_and_preserves_module_sidebar(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertSame($this->expectedModuleSidebarLabels(), $this->sidebarNavigationLabels());

        $this->get(ReviewGrowth::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Overview')
            ->assertSee('QR Assets')
            ->assertSee('Requests')
            ->assertSee('Templates')
            ->assertSee('Recipients')
            ->assertSee('Performance')
            ->assertSee('Sending Settings')
            ->assertSee('Get more honest Google reviews with QR assets, safe request templates, and compliant request workflows.')
            ->assertSee('honest feedback')
            ->assertSee('Do not offer incentives')
            ->assertDontSee('Review Syncs')
            ->assertDontSee('Profile Syncs')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('Provider Tasks');
    }

    public function test_review_growth_links_respect_permissions(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewGrowth::class)
            ->assertSee('Create QR asset')
            ->assertSee('Download assets')
            ->assertSee('Create request campaign')
            ->assertSee('Manage request campaigns')
            ->assertSee('Create template')
            ->assertSee('Manage templates')
            ->assertSee('Add recipient')
            ->assertSee('Manage recipients')
            ->assertSee('Configure sending settings');

        $limited = $this->createUser($tenant);
        $this->actingAsDashboardUser($limited, $tenant);

        Livewire::test(ReviewGrowth::class)
            ->assertSee('QR asset tools appear when your role can view review growth assets.')
            ->assertSee('Review request campaigns appear when your role can view review request workflows.')
            ->assertSee('Requires permission')
            ->assertDontSee('Download assets')
            ->assertDontSee('Manage request campaigns')
            ->assertDontSee('Manage templates')
            ->assertDontSee('Manage recipients');
    }

    public function test_review_growth_uses_real_review_request_data_and_synced_reviews(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestAsset::factory()->create(['location_id' => $location->id]);
        $template = ReviewRequestTemplate::factory()->create(['location_id' => $location->id, 'is_default' => true]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'source' => ReviewRequestRecipientSource::CSV,
        ]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'review_request_template_id' => $template->id,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
        ]);
        ReviewRequestCampaignRecipient::factory()->create([
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
            'status' => ReviewRequestRecipientStatus::SENT,
            'sent_at' => now(),
        ]);
        Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now(),
            'provider_slug' => 'google-business-profile',
        ]);
        Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subMonths(2),
            'provider_slug' => 'google-business-profile',
        ]);
        $this->actingAsDashboardUser($owner, $tenant);

        $data = Livewire::test(ReviewGrowth::class)->instance()->growthData();

        $this->assertSame(1, $data['qr_assets']['total']);
        $this->assertSame(1, $data['qr_assets']['locations_covered']);
        $this->assertSame(1, $data['requests']['total']);
        $this->assertSame(1, $data['requests']['scheduled']);
        $this->assertSame(1, $data['requests']['sent']);
        $this->assertSame(1, $data['templates']['total']);
        $this->assertSame(1, $data['templates']['default']);
        $this->assertSame(1, $data['recipients']['total']);
        $this->assertSame(1, $data['recipients']['imported']);
        $this->assertSame(1, $data['performance']['new_reviews']);
        $this->assertTrue($data['sending_settings']['configured']);
    }

    public function test_performance_does_not_fake_qr_scans_clicks_or_conversion_when_tracking_is_missing(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewGrowth::class)
            ->assertSee('QR scan tracking appears after QR assets are used.')
            ->assertSee('Performance appears after QR assets or review requests are used.')
            ->assertSee('Tracking not implemented')
            ->assertSee('Conversion rate appears only after both numerator and denominator are tracked from real request or QR data.')
            ->assertDontSee('0% conversion')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('OpenAI');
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
        Review::factory()->create(['location_id' => $visible->id, 'reviewed_at' => now()]);
        Review::factory()->create(['location_id' => $hidden->id, 'reviewed_at' => now()]);
        $this->actingAsDashboardUser($user, $tenant);

        $data = Livewire::test(ReviewGrowth::class)->instance()->growthData();

        $this->assertSame(1, $data['qr_assets']['total']);
        $this->assertSame(1, $data['requests']['total']);
        $this->assertSame(1, $data['recipients']['total']);
        $this->assertSame(1, $data['performance']['new_reviews']);
        $this->assertSame([$visible->id], ReviewRequestAssetResource::getEloquentQuery()->pluck('location_id')->unique()->values()->all());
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
