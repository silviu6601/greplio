<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRiskAlert;
use App\Models\Team;
use App\Services\TeamService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class LocationScopedResourceAccessTest extends FeatureTest
{
    public function test_hq_admin_sees_all_tenant_location_records(): void
    {
        [$tenant, $locationA, $locationB] = $this->tenantLocations();
        $user = $this->createUser($tenant, $this->resourcePermissions());
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $records = $this->createLocationRecords($locationA, $locationB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertEqualsCanonicalizing([$locationA->id, $locationB->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertEqualsCanonicalizing($records['reviews'], ReviewResource::getEloquentQuery()->pluck('id')->all());
        $this->assertEqualsCanonicalizing($records['campaigns'], ReviewRequestCampaignResource::getEloquentQuery()->pluck('id')->all());
        $this->assertEqualsCanonicalizing($records['assets'], ReviewRequestAssetResource::getEloquentQuery()->pluck('id')->all());
        $this->assertEqualsCanonicalizing($records['tasks'], ReputationTaskResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_location_manager_only_sees_assigned_location_records(): void
    {
        [$tenant, $locationA, $locationB] = $this->tenantLocations();
        $user = $this->createUser($tenant, $this->resourcePermissions());
        $records = $this->createLocationRecords($locationA, $locationB);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertSame([$locationA->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['reviews'][0]], ReviewResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['alerts'][0]], ReviewRiskAlertResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['campaigns'][0]], ReviewRequestCampaignResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['assets'][0]], ReviewRequestAssetResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['tasks'][0]], ReputationTaskResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$locationA->id => $locationA->name], LocationScopedDashboardResource::locationOptions());
    }

    public function test_team_assignment_grants_location_access_when_teams_enabled(): void
    {
        config(['app.teams_enabled' => true]);

        [$tenant, $locationA, $locationB] = $this->tenantLocations();
        $user = $this->createUser($tenant, $this->resourcePermissions());
        $records = $this->createLocationRecords($locationA, $locationB);
        $team = Team::factory()->create(['tenant_id' => $tenant->id]);
        app(TeamService::class)->addUserToTeam($user, $team, $tenant);
        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationB->id,
            'team_id' => $team->id,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertSame([$locationB->id], LocationResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$records['reviews'][1]], ReviewResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_unassigned_tenant_user_sees_no_location_scoped_records(): void
    {
        [$tenant, $locationA, $locationB] = $this->tenantLocations();
        $user = $this->createUser($tenant, $this->resourcePermissions());
        $this->createLocationRecords($locationA, $locationB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertTrue(LocationResource::getEloquentQuery()->pluck('id')->isEmpty());
        $this->assertTrue(ReviewResource::getEloquentQuery()->pluck('id')->isEmpty());
        $this->assertTrue(ReviewRequestCampaignResource::getEloquentQuery()->pluck('id')->isEmpty());
    }

    public function test_detail_page_queries_are_location_scoped(): void
    {
        [$tenant, $locationA, $locationB] = $this->tenantLocations();
        $user = $this->createUser($tenant, $this->resourcePermissions());
        $records = $this->createLocationRecords($locationA, $locationB);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'user_id' => $user->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
        ]);
        $visibleDraft = ReviewReplyDraft::factory()->create(['review_id' => $records['reviews'][0]]);
        $hiddenDraft = ReviewReplyDraft::factory()->create(['review_id' => $records['reviews'][1]]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->assertTrue(ReviewResource::getEloquentQuery()->whereKey($records['reviews'][0])->exists());
        $this->assertFalse(ReviewResource::getEloquentQuery()->whereKey($records['reviews'][1])->exists());
        $this->assertTrue(ReviewRiskAlertResource::getEloquentQuery()->whereKey($records['alerts'][0])->exists());
        $this->assertFalse(ReviewRiskAlertResource::getEloquentQuery()->whereKey($records['alerts'][1])->exists());
        $this->assertTrue(ReviewReplyDraftResource::getEloquentQuery()->whereKey($visibleDraft->id)->exists());
        $this->assertFalse(ReviewReplyDraftResource::getEloquentQuery()->whereKey($hiddenDraft->id)->exists());
    }

    private function tenantLocations(): array
    {
        $tenant = $this->createTenant();

        return [
            $tenant,
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Downtown']),
            Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Airport']),
        ];
    }

    private function createLocationRecords(Location $locationA, Location $locationB): array
    {
        $reviewA = Review::factory()->create(['location_id' => $locationA->id]);
        $reviewB = Review::factory()->create(['location_id' => $locationB->id]);

        return [
            'reviews' => [$reviewA->id, $reviewB->id],
            'alerts' => [
                ReviewRiskAlert::factory()->create(['review_id' => $reviewA->id])->id,
                ReviewRiskAlert::factory()->create(['review_id' => $reviewB->id])->id,
            ],
            'campaigns' => [
                ReviewRequestCampaign::factory()->create(['location_id' => $locationA->id])->id,
                ReviewRequestCampaign::factory()->create(['location_id' => $locationB->id])->id,
            ],
            'assets' => [
                ReviewRequestAsset::factory()->create(['location_id' => $locationA->id])->id,
                ReviewRequestAsset::factory()->create(['location_id' => $locationB->id])->id,
            ],
            'tasks' => [
                ReputationTask::factory()->create(['location_id' => $locationA->id])->id,
                ReputationTask::factory()->create(['location_id' => $locationB->id])->id,
            ],
        ];
    }

    private function resourcePermissions(): array
    {
        return [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
        ];
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
