<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\ReviewsModule;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioReviewsModuleTest extends FeatureTest
{
    public function test_reviews_module_renders_workspace_sections_and_preserves_module_sidebar(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        $this->get(ReviewsModule::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Command Center')
            ->assertSee('Reviews')
            ->assertSee('Review Growth')
            ->assertSee('Locations &amp; Profiles', false)
            ->assertSee('Actions')
            ->assertSee('Reports')
            ->assertSee('Settings')
            ->assertSee('Performance')
            ->assertSee('Feed')
            ->assertSee('Needs Reply')
            ->assertSee('AI Drafts')
            ->assertSee('Risk Alerts')
            ->assertSee('Reportable')
            ->assertDontSee('Review Syncs')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('Provider Tasks');
    }

    public function test_reviews_module_uses_profile_snapshots_for_official_metrics_and_synced_reviews_for_activity(): void
    {
        Http::preventStrayRequests();

        [$tenant, $owner] = $this->tenantOwner();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Downtown']);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'rating' => 4.70,
            'review_count' => 321,
            'rating_distribution' => [5 => 200, 4 => 80, 3 => 25, 2 => 10, 1 => 6],
            'synced_at' => now(),
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewer_name' => 'Jamie Customer',
            'rating' => 1,
            'review_text' => 'The wait was long and the team never followed up.',
            'is_answered' => false,
            'is_risky' => true,
            'created_at' => now(),
            'reviewed_at' => now(),
        ]);
        Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 5,
            'created_at' => now()->subDay(),
            'reviewed_at' => now()->subDay(),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id, 'status' => ReviewReplyDraftStatus::PENDING_REVIEW]);
        ReviewRiskAlert::factory()->create(['review_id' => $review->id, 'status' => ReviewRiskAlertStatus::OPEN, 'severity' => 'critical']);
        ReviewReportabilityAnalysis::factory()->create(['review_id' => $review->id, 'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE]);
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewsModule::class)
            ->assertSee('Average Google rating')
            ->assertSee('4.70')
            ->assertSee('Google total reviews')
            ->assertSee('321')
            ->assertSee('Source: latest Business Profile snapshot')
            ->assertSee('New reviews in selected period')
            ->assertSee('Source: synced reviews')
            ->assertSee('Unanswered reviews')
            ->assertSee('Open risk alerts')
            ->assertSee('Source: synced review analysis')
            ->assertSee('Pending AI drafts')
            ->assertSee('Source: reply drafts')
            ->assertSee('Jamie Customer')
            ->assertSee('Draft ready')
            ->assertSee('Reviews over time')
            ->assertSee('Rating distribution')
            ->assertSee('Alert severity split')
            ->assertSee('Reviews by location')
            ->assertDontSee('0.00');
    }

    public function test_missing_business_profile_snapshot_shows_waiting_state_not_zero_rating(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->create(['location_id' => $location->id, 'rating' => 5]);
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewsModule::class)
            ->assertSee('Waiting for Business Profile sync')
            ->assertDontSee('0.00');
    }

    public function test_review_workspace_links_respect_permissions_and_direct_routes_remain_accessible(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);

        Livewire::test(ReviewsModule::class)
            ->assertSee('Open Reviews')
            ->assertSee('Open AI Drafts')
            ->assertSee('Open Risk Alerts')
            ->assertSee('Open Reportable');

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewReplyDraftResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewRiskAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewReportabilityAnalysisResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();
        $this->get(ReviewSyncRunResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();

        $limited = $this->createUser($tenant);
        $this->actingAsDashboardUser($limited, $tenant);

        Livewire::test(ReviewsModule::class)
            ->assertDontSee('Open AI Drafts')
            ->assertDontSee('Open Risk Alerts')
            ->assertDontSee('Open Reportable')
            ->assertDontSee('Review Syncs');
    }

    public function test_location_scoped_users_keep_scoped_review_access(): void
    {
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
            ->assertSee('Feed')
            ->assertSee('Needs Reply');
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

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
