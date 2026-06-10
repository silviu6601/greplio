<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessProfileSyncRun;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

class LocationScorecardLocationPageTest extends FeatureTest
{
    public function test_admin_sees_scorecard_section_on_tenant_location_page(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->admin($tenant);
        $this->addScorecardData($location);

        $this->actingAsDashboardUser($admin, $tenant);

        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($tenant, $location, $admin);

        $this->get($this->editUrl($tenant, $location))
            ->assertSuccessful()
            ->assertSee('Location scorecard')
            ->assertSee((string) $scorecard['score'])
            ->assertSee($scorecard['health_label'])
            ->assertSee(number_format((float) $scorecard['metrics']['average_rating'], 2))
            ->assertSee((string) $scorecard['metrics']['review_count'])
            ->assertSee('Completed')
            ->assertDontSee('Open location');
    }

    public function test_assigned_manager_sees_scorecard_for_assigned_location(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->manager($tenant);
        $this->assignLocation($tenant, $manager, $location);
        $this->addScorecardData($location);

        $this->actingAsDashboardUser($manager, $tenant);

        $this->get($this->editUrl($tenant, $location))
            ->assertSuccessful()
            ->assertSee('Location scorecard')
            ->assertSee('Open risk alerts')
            ->assertSee('Pending reply drafts')
            ->assertDontSee('Open location');
    }

    public function test_assigned_manager_cannot_access_unassigned_location_scorecard(): void
    {
        [$tenant, $assigned] = $this->tenantLocation();
        $unassigned = Location::factory()->create(['tenant_id' => $tenant->id]);
        $manager = $this->manager($tenant);
        $this->assignLocation($tenant, $manager, $assigned);

        $this->withExceptionHandling();
        $this->actingAsDashboardUser($manager, $tenant);

        $response = $this->get($this->editUrl($tenant, $unassigned));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_cross_tenant_location_scorecard_is_blocked(): void
    {
        [$tenant] = $this->tenantLocation();
        $otherLocation = Location::factory()->create();
        $admin = $this->admin($tenant);

        $this->withExceptionHandling();
        $this->actingAsDashboardUser($admin, $tenant);

        $response = $this->get($this->editUrl($tenant, $otherLocation));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_scorecard_metrics_match_service_values(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->admin($tenant);
        $this->addScorecardData($location);

        $this->actingAsDashboardUser($admin, $tenant);
        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($tenant, $location, $admin);
        $metrics = $scorecard['metrics'];
        $response = $this->get($this->editUrl($tenant, $location));

        foreach ([
            'new_reviews_30d',
            'low_rating_reviews_30d',
            'unanswered_reviews',
            'risky_reviews_open',
            'reply_drafts_pending_approval',
            'open_tasks',
            'overdue_tasks',
            'escalated_tasks',
            'notification_delivery_failures_30d',
        ] as $key) {
            $response->assertSee((string) $metrics[$key]);
        }
    }

    public function test_empty_new_location_shows_safe_zero_metrics(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->admin($tenant);

        $this->actingAsDashboardUser($admin, $tenant);

        $this->get($this->editUrl($tenant, $location))
            ->assertSuccessful()
            ->assertSee('Location scorecard')
            ->assertSee('0.00')
            ->assertSee('Not synced')
            ->assertDontSee('Open location');
    }

    private function addScorecardData(Location $location): void
    {
        $recentLowReview = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 2,
            'is_answered' => false,
            'created_at' => now(),
        ]);
        Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 5,
            'is_answered' => true,
            'created_at' => now()->subDays(40),
        ]);
        ReviewRiskAlert::factory()->create(['review_id' => $recentLowReview->id, 'status' => ReviewRiskAlertStatus::OPEN]);
        ReviewReplyDraft::factory()->create(['review_id' => $recentLowReview->id, 'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL]);
        ReputationTask::factory()->create(['location_id' => $location->id, 'status' => ReputationTaskStatus::OPEN]);
        ReputationTask::factory()->create(['location_id' => $location->id, 'status' => ReputationTaskStatus::OPEN, 'due_at' => now()->subDay(), 'metadata' => ['escalated' => true]]);
        BusinessProfileSyncRun::factory()->create(['location_id' => $location->id, 'status' => 'completed', 'started_at' => now()->subHour(), 'finished_at' => now()]);
        $alert = GreplioAlert::factory()->forLocation($location)->create();
        AlertNotificationDelivery::factory()->create([
            'greplio_alert_id' => $alert->id,
            'status' => AlertNotificationDeliveryStatus::FAILED,
            'created_at' => now(),
        ]);
    }

    private function admin(Tenant $tenant): User
    {
        $admin = $this->createUser($tenant, $this->permissions());
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return $admin;
    }

    private function manager(Tenant $tenant): User
    {
        return $this->createUser($tenant, $this->permissions());
    }

    /**
     * @return array<int, string>
     */
    private function permissions(): array
    {
        return [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ];
    }

    private function assignLocation(Tenant $tenant, User $user, Location $location): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id])];
    }

    private function editUrl(Tenant $tenant, Location $location): string
    {
        return LocationResource::getUrl('edit', ['record' => $location], true, 'dashboard', tenant: $tenant);
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
