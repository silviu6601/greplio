<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ReviewsModule;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioReviewsModuleTest extends FeatureTest
{
    public function test_reviews_module_renders_simple_card_hub_and_preserves_module_sidebar(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertSame($this->expectedModuleSidebarLabels(), $this->sidebarNavigationLabels());

        $this->get(ReviewsModule::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Manage reviews, risks, reportable content, and AI reply drafts.')
            ->assertSee('All Reviews')
            ->assertSee('Read, filter, and inspect imported Google reviews.')
            ->assertSee('Needs Reply')
            ->assertSee('Find reviews that need an owner response or reply draft.')
            ->assertSee('Risk Alerts')
            ->assertSee('Review urgent reputation risks before they escalate.')
            ->assertSee('AI Reply Drafts')
            ->assertSee('Review and copy safe, brand-aware draft replies.')
            ->assertSee('Reportable Reviews')
            ->assertSee('Assess reviews that may qualify for reporting.')
            ->assertDontSee('Average Google rating')
            ->assertDontSee('Google total reviews')
            ->assertDontSee('Reviews over time')
            ->assertDontSee('Rating distribution')
            ->assertDontSee('Alert severity split')
            ->assertDontSee('Reviews by location')
            ->assertDontSee('Review Syncs')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('Provider Tasks');
    }

    public function test_review_hub_card_links_are_permission_aware_and_direct_routes_remain_accessible(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewsModule::class)
            ->assertSee('All Reviews')
            ->assertSee('Needs Reply')
            ->assertSee('Risk Alerts')
            ->assertSee('AI Reply Drafts')
            ->assertSee('Reportable Reviews')
            ->assertDontSee('Requires permission');

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewReplyDraftResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewRiskAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewReportabilityAnalysisResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();

        $limited = $this->createUser($tenant);
        $this->actingAsDashboardUser($limited, $tenant);

        Livewire::test(ReviewsModule::class)
            ->assertSee('Requires permission')
            ->assertDontSee('Review Syncs')
            ->assertDontSee('DataForSEO');
    }

    public function test_location_scoped_users_keep_scoped_review_access(): void
    {
        Http::preventStrayRequests();

        $tenant = $this->createTenant();
        $visible = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
            'user_id' => $user->id,
        ]);
        Review::factory()->create(['location_id' => $visible->id]);
        Review::factory()->create(['location_id' => $hidden->id]);
        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame([$visible->id], ReviewResource::getEloquentQuery()->pluck('location_id')->unique()->values()->all());
        Livewire::test(ReviewsModule::class)
            ->assertSee('All Reviews')
            ->assertSee('Needs Reply')
            ->assertDontSee('Review Syncs');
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
