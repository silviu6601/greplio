<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Notifications\GreplioNotificationRelatedRecordResolver;
use App\Services\Greplio\Reporting\LocationScorecardService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class LocationViewPageTest extends FeatureTest
{
    public function test_admin_can_view_tenant_location_page(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->admin($tenant);
        $this->addScorecardData($location);

        $this->actingAsDashboardUser($admin, $tenant);

        $this->get($this->viewUrl($tenant, $location))
            ->assertSuccessful()
            ->assertSee('Location scorecard')
            ->assertSee($location->name)
            ->assertSee('Location details');
    }

    public function test_assigned_manager_can_view_assigned_location_page(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $manager = $this->readOnlyUser($tenant);
        $this->assignLocation($tenant, $manager, $location);

        $this->actingAsDashboardUser($manager, $tenant);

        $this->get($this->viewUrl($tenant, $location))
            ->assertSuccessful()
            ->assertSee('Location scorecard')
            ->assertSee('Not synced');
    }

    public function test_assigned_manager_cannot_view_unassigned_location_page(): void
    {
        [$tenant, $assigned] = $this->tenantLocation();
        $unassigned = Location::factory()->create(['tenant_id' => $tenant->id]);
        $manager = $this->readOnlyUser($tenant);
        $this->assignLocation($tenant, $manager, $assigned);

        $this->withExceptionHandling();
        $this->actingAsDashboardUser($manager, $tenant);

        $response = $this->get($this->viewUrl($tenant, $unassigned));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_unassigned_user_cannot_view_location_page(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $user = $this->readOnlyUser($tenant);

        $this->withExceptionHandling();
        $this->actingAsDashboardUser($user, $tenant);

        $response = $this->get($this->viewUrl($tenant, $location));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_cross_tenant_location_view_is_blocked(): void
    {
        [$tenant] = $this->tenantLocation();
        $foreignLocation = Location::factory()->create();
        $admin = $this->admin($tenant);

        $this->withExceptionHandling();
        $this->actingAsDashboardUser($admin, $tenant);

        $response = $this->get($this->viewUrl($tenant, $foreignLocation));

        $this->assertContains($response->status(), [403, 404]);
    }

    public function test_read_only_user_sees_view_action_but_not_edit_action(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $user = $this->readOnlyUser($tenant);
        $this->assignLocation($tenant, $user, $location);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListLocations::class)
            ->assertTableActionVisible('view', $location)
            ->assertTableActionHidden('edit', $location);
    }

    public function test_scorecard_metrics_match_service_values_on_view_page(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $admin = $this->admin($tenant);
        $this->addScorecardData($location);
        ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
        ]);

        $this->actingAsDashboardUser($admin, $tenant);
        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($tenant, $location, $admin);
        $metrics = $scorecard['metrics'];
        $response = $this->get($this->viewUrl($tenant, $location));

        $response
            ->assertSuccessful()
            ->assertSee((string) $scorecard['score'])
            ->assertSee($scorecard['health_label'])
            ->assertSee(number_format((float) $metrics['average_rating'], 2))
            ->assertSee((string) $metrics['review_count'])
            ->assertSee((string) $metrics['new_reviews_30d'])
            ->assertSee((string) $metrics['low_rating_reviews_30d'])
            ->assertSee((string) $metrics['unanswered_reviews'])
            ->assertSee((string) $metrics['risky_reviews_open'])
            ->assertSee((string) $metrics['reply_drafts_pending_approval'])
            ->assertSee((string) $metrics['open_tasks'])
            ->assertSee((string) $metrics['overdue_tasks'])
            ->assertSee((string) $metrics['escalated_tasks'])
            ->assertSee((string) $metrics['notification_delivery_failures_30d'])
            ->assertSee('Completed')
            ->assertSee('Dataforseo');
    }

    public function test_location_related_record_resolver_prefers_view_url(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $user = $this->readOnlyUser($tenant);
        $this->assignLocation($tenant, $user, $location);
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::LOCATION_SCORE_HIGH_RISK,
            'metadata' => [
                'related_type' => 'location',
                'related_id' => $location->id,
            ],
        ]);
        $delivery = AlertNotificationDelivery::factory()->create([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $alert->id,
            'user_id' => $user->id,
            'channel' => AlertNotificationChannel::IN_APP,
            'status' => AlertNotificationDeliveryStatus::SENT,
        ]);

        $this->actingAsDashboardUser($user, $tenant);
        $resolver = app(GreplioNotificationRelatedRecordResolver::class);
        $url = $resolver->urlFor($user, $tenant, $resolver->resolve($delivery));

        $this->assertSame($this->viewUrl($tenant, $location), $url);
        $this->assertStringNotContainsString('/edit', $url);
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
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return $admin;
    }

    private function readOnlyUser(Tenant $tenant): User
    {
        return $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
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

        return [$tenant, Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Downtown Clinic'])];
    }

    private function viewUrl(Tenant $tenant, Location $location): string
    {
        return LocationResource::getUrl('view', ['record' => $location], true, 'dashboard', tenant: $tenant);
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
