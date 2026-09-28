<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AiReplySettings\AiReplySettingResource;
use App\Filament\Dashboard\Resources\BrandVoiceSettings\BrandVoiceSettingResource;
use App\Filament\Dashboard\Resources\IndustryOnboardingSettings\IndustryOnboardingSettingResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\Location;
use App\Models\Review;
use App\Policies\LocationPolicy;
use App\Policies\ReviewPolicy;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

class GreplioBulkDeleteActionsTest extends FeatureTest
{
    public function test_customer_operational_resources_include_authorized_bulk_delete_actions(): void
    {
        Http::preventStrayRequests();

        foreach ($this->resourceSourcesWithBulkDelete() as $path => $expectedCopy) {
            $source = file_get_contents($path);

            $this->assertStringContainsString('BulkActionGroup::make', $source, $path);
            $this->assertStringContainsString($expectedCopy, $source, $path);
        }

        // Step 39A — the canonical Reportable Reviews queue is a human decision
        // workflow: its model is not deletable and it declares no bulk actions.
        $reportability = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewReportabilityAnalyses/ReviewReportabilityAnalysisResource.php'));
        $this->assertStringNotContainsString('BulkActionGroup::make', $reportability);
        $this->assertStringNotContainsString('DeleteBulkAction::make', $reportability);

        Http::assertNothingSent();
    }

    public function test_delete_policies_allow_owner_and_block_read_only_member(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        $this->actingAsDashboardUser($owner, $tenant);

        $this->assertTrue(app(LocationPolicy::class)->deleteAny($owner));
        $this->assertTrue(app(LocationPolicy::class)->delete($owner, $location));
        $this->assertTrue(app(ReviewPolicy::class)->deleteAny($owner));
        $this->assertTrue(app(ReviewPolicy::class)->delete($owner, $review));

        $member = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS, TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $this->actingAsDashboardUser($member, $tenant);

        $this->assertFalse(app(LocationPolicy::class)->deleteAny($member));
        $this->assertFalse(app(LocationPolicy::class)->delete($member, $location));
        $this->assertFalse(app(ReviewPolicy::class)->deleteAny($member));
        $this->assertFalse(app(ReviewPolicy::class)->delete($member, $review));
    }

    public function test_bulk_delete_removes_only_selected_tenant_scoped_records(): void
    {
        [$tenant, $owner] = $this->tenantOwner();
        $this->actingAsDashboardUser($owner, $tenant);
        $selected = Location::factory()->create(['tenant_id' => $tenant->id]);
        $unselected = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherTenant = Location::factory()->create();

        LocationResource::getEloquentQuery()
            ->whereKey($selected->id)
            ->delete();

        $this->assertDatabaseMissing('locations', ['id' => $selected->id]);
        $this->assertDatabaseHas('locations', ['id' => $unselected->id]);
        $this->assertDatabaseHas('locations', ['id' => $otherTenant->id]);
    }

    public function test_settings_and_billing_resources_do_not_get_new_bulk_delete_actions(): void
    {
        foreach ([AiReplySettingResource::class, BrandVoiceSettingResource::class, IndustryOnboardingSettingResource::class] as $resource) {
            $source = file_get_contents((new \ReflectionClass($resource))->getFileName());

            $this->assertStringNotContainsString('DeleteBulkAction::make', $source);
        }
    }

    /**
     * @return array<string, string>
     */
    private function resourceSourcesWithBulkDelete(): array
    {
        return [
            app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/Reviews/ReviewResource.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/ReviewRiskAlertResource.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/ReviewReplyDrafts/ReviewReplyDraftResource.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/ReviewRequestAssets/ReviewRequestAssetResource.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/ReviewRequestCampaignResource.php') => 'deleteSelectedCampaigns',
            app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/LocationSeoSuggestionResource.php') => 'Delete selected records?',
            app_path('Filament/Dashboard/Resources/LocationSeoEventOpportunities/LocationSeoEventOpportunityResource.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/LocationGrowthPlans/LocationGrowthPlanResource.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/ReputationTasks/ReputationTaskResource.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/GreplioAlerts/Tables/GreplioAlertsTable.php') => 'DeleteBulkAction::make',
            app_path('Filament/Dashboard/Resources/AlertNotificationDeliveries/Tables/AlertNotificationDeliveriesTable.php') => 'Delete selected notifications?',
        ];
    }

    private function tenantOwner(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $user];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
