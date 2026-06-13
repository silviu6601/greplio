<?php

namespace Tests\Feature;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Overview;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class LocationScorecardDashboardTest extends FeatureTest
{
    public function test_overview_widget_shows_top_three_accessible_at_risk_locations(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $locations = collect(['Alpha', 'Beta', 'Gamma', 'Delta'])
            ->map(fn (string $name): Location => Location::factory()->create(['tenant_id' => $tenant->id, 'name' => $name]));
        $locations->each(fn (Location $location): Review => $this->makeLocationAtRisk($location));

        $this->actingAsDashboardUser($admin, $tenant);
        $overview = new Overview;
        $overview->mount();
        $scorecards = $overview->atRiskLocationScorecards();

        $this->assertCount(3, $scorecards);
        $this->assertContains('At Risk', collect($scorecards)->pluck('health_label')->all());

        $this->get(Overview::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('data-overview-chart="location-performance-bar"', false)
            ->assertSee('Location performance')
            ->assertSee('Sources / Profile');
    }

    public function test_overview_widget_only_uses_assigned_locations_for_manager(): void
    {
        $tenant = $this->createTenant();
        $alpha = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Assigned Alpha']);
        $beta = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hidden Beta']);
        $manager = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $alpha->id,
            'user_id' => $manager->id,
        ]);
        $this->makeLocationAtRisk($alpha);
        $this->makeLocationAtRisk($beta);

        $this->actingAsDashboardUser($manager, $tenant);
        $overview = new Overview;
        $overview->mount();
        $scorecards = $overview->atRiskLocationScorecards();

        $this->assertSame(['Assigned Alpha'], collect($scorecards)->pluck('location_name')->all());
        $this->get(Overview::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertSuccessful()
            ->assertSee('Assigned Alpha')
            ->assertDontSee('Hidden Beta');
    }

    private function makeLocationAtRisk(Location $location): Review
    {
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'created_at' => now(),
        ]);

        ReviewRiskAlert::factory()->create(['review_id' => $review->id, 'status' => ReviewRiskAlertStatus::OPEN]);
        ReputationTask::factory()->count(2)->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->subDay(),
            'metadata' => ['escalated' => true],
        ]);

        return $review;
    }

    private function admin(Tenant $tenant): User
    {
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return $admin;
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
