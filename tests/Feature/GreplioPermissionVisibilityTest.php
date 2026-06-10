<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class GreplioPermissionVisibilityTest extends FeatureTest
{
    public function test_assigned_manager_sees_assigned_location_resources_only(): void
    {
        [$tenant, $assigned, $hidden] = $this->tenantLocations();
        $manager = $this->createUser($tenant, $this->permissions());
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $assigned->id,
            'user_id' => $manager->id,
        ]);
        $records = $this->records($assigned, $hidden);

        $this->actingAsDashboardUser($manager, $tenant);

        $this->assertSame([$assigned->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['reviews'][0]], ReviewResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['drafts'][0]], ReviewReplyDraftResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['risk_alerts'][0]], ReviewRiskAlertResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['campaigns'][0]], ReviewRequestCampaignResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['assets'][0]], ReviewRequestAssetResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['tasks'][0]], ReputationTaskResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['alerts'][0]], GreplioAlertResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_unassigned_user_sees_no_location_scoped_records(): void
    {
        [$tenant, $assigned, $hidden] = $this->tenantLocations();
        $user = $this->createUser($tenant, $this->permissions());
        $this->records($assigned, $hidden);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertTrue(LocationResource::getEloquentQuery()->pluck('id')->isEmpty());
        $this->assertTrue(ReviewResource::getEloquentQuery()->pluck('id')->isEmpty());
        $this->assertTrue(ReputationTaskResource::getEloquentQuery()->pluck('id')->isEmpty());
        $this->assertSame([], (new Overview)->atRiskLocationScorecards());
    }

    public function test_cross_tenant_records_are_blocked_in_key_resources(): void
    {
        [$tenant, $assigned] = $this->tenantLocations();
        $foreignLocation = Location::factory()->create(['name' => 'Foreign']);
        $admin = $this->createUser($tenant, $this->permissions());
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);
        $records = $this->records($assigned, $foreignLocation);

        $this->actingAsDashboardUser($admin, $tenant);

        $this->assertContains($records['reviews'][0], ReviewResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($records['reviews'][1], ReviewResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($records['tasks'][1], ReputationTaskResource::getEloquentQuery()->pluck('id')->all());
        $this->assertNotContains($records['alerts'][1], GreplioAlertResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_location_scorecard_widget_is_location_scoped(): void
    {
        [$tenant, $assigned, $hidden] = $this->tenantLocations();
        $manager = $this->createUser($tenant, $this->permissions());
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $assigned->id,
            'user_id' => $manager->id,
        ]);
        Review::factory()->create(['location_id' => $assigned->id, 'rating' => 1, 'is_answered' => false]);
        Review::factory()->create(['location_id' => $hidden->id, 'rating' => 1, 'is_answered' => false]);

        $this->actingAsDashboardUser($manager, $tenant);

        $this->assertSame([$assigned->name], collect((new Overview)->atRiskLocationScorecards())->pluck('location_name')->all());
    }

    /**
     * @return array<string, array<int, int>>
     */
    private function records(Location $visible, Location $hidden): array
    {
        $visibleReview = Review::factory()->create(['location_id' => $visible->id]);
        $hiddenReview = Review::factory()->create(['location_id' => $hidden->id]);

        return [
            'reviews' => [$visibleReview->id, $hiddenReview->id],
            'drafts' => [
                ReviewReplyDraft::factory()->create(['review_id' => $visibleReview->id])->id,
                ReviewReplyDraft::factory()->create(['review_id' => $hiddenReview->id])->id,
            ],
            'risk_alerts' => [
                ReviewRiskAlert::factory()->create(['review_id' => $visibleReview->id])->id,
                ReviewRiskAlert::factory()->create(['review_id' => $hiddenReview->id])->id,
            ],
            'campaigns' => [
                ReviewRequestCampaign::factory()->create(['location_id' => $visible->id])->id,
                ReviewRequestCampaign::factory()->create(['location_id' => $hidden->id])->id,
            ],
            'assets' => [
                ReviewRequestAsset::factory()->create(['location_id' => $visible->id])->id,
                ReviewRequestAsset::factory()->create(['location_id' => $hidden->id])->id,
            ],
            'tasks' => [
                ReputationTask::factory()->create(['location_id' => $visible->id])->id,
                ReputationTask::factory()->create(['location_id' => $hidden->id])->id,
            ],
            'alerts' => [
                GreplioAlert::factory()->forLocation($visible)->create()->id,
                GreplioAlert::factory()->forLocation($hidden)->create()->id,
            ],
        ];
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: Location}
     */
    private function tenantLocations(): array
    {
        $tenant = $this->createTenant();

        return [
            $tenant,
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Assigned']),
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hidden']),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function permissions(): array
    {
        return [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
        ];
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
