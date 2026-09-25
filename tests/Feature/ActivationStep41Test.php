<?php

namespace Tests\Feature;

use App\Constants\GreplioActivationState;
use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Activation\GreplioActivationStateService;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 41 — Activation & first value.
 */
class ActivationStep41Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_no_locations_reports_the_add_locations_state(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();

        $state = $this->stateFor($tenant, $admin);

        $this->assertSame(GreplioActivationState::NO_LOCATIONS, $state['state']);
        $this->assertSame(__('Add your locations'), $state['label']);
        $this->assertSame(0, $state['completed_steps']);
        $this->assertFalse($state['first_value_ready']);
        $this->assertStringContainsString('add-from-google', (string) $state['continue_url']);
    }

    public function test_location_without_monitoring_asks_the_customer_to_start_monitoring(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->location($tenant);

        $state = $this->stateFor($tenant, $admin);

        $this->assertSame(GreplioActivationState::LOCATIONS_NEED_MONITORING, $state['state']);
        // A single-owner workspace already has a sensible default responsible
        // person, so only "Add your locations" and "Choose who should get
        // alerts" are complete.
        $this->assertSame(2, $state['completed_steps']);
        $this->assertTrue($state['steps'][0]['completed']);
        $this->assertFalse($state['steps'][1]['completed']);
        $this->assertTrue($state['responsible_person']['resolved']);
        $this->assertSame(0, $state['monitored_count']);
        $this->assertSame('not_configured', $state['monitoring'][0]['state']);
    }

    public function test_monitoring_without_evidence_reports_syncing(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location);

        $state = $this->stateFor($tenant, $admin);

        $this->assertSame(GreplioActivationState::SYNCING, $state['state']);
        $this->assertSame(1, $state['monitored_count']);
        $this->assertFalse($state['first_value_ready']);
        $this->assertSame('running', $state['sync']['state']);
    }

    public function test_first_value_from_imported_reviews_reports_the_first_actions_state(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $state = $this->stateFor($tenant, $admin);

        $this->assertSame(GreplioActivationState::READY_FOR_FIRST_VALUE, $state['state']);
        $this->assertTrue($state['first_value_ready']);
        $this->assertTrue($state['can_confirm']);
        $this->assertSame(4, $state['completed_steps']);
        $this->assertContains(__('new Google reviews were imported'), $state['first_value']['signals']);
    }

    public function test_first_value_requires_real_evidence_not_a_location_row(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->location($tenant);

        $state = $this->stateFor($tenant, $admin);

        $this->assertFalse($state['first_value_ready']);
    }

    public function test_partial_data_on_one_location_is_enough_for_first_value(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $empty = $this->location($tenant);
        $this->connectMonitoring($empty);

        $populated = $this->location($tenant);
        $this->connectMonitoring($populated, withSyncedReviews: true);

        $state = $this->stateFor($tenant, $admin);

        $this->assertTrue($state['first_value_ready']);
        $this->assertSame(2, $state['locations_count']);
    }

    public function test_failed_sync_reports_needs_attention_without_provider_jargon(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewSyncStatus::FAILED,
            'error_message' => 'upstream failure',
        ]);

        $state = $this->stateFor($tenant, $admin);

        $this->assertSame('needs_attention', $state['monitoring'][0]['state']);
        $this->assertSame('needs_attention', $state['sync']['state']);
        $this->assertTrue($state['sync']['retrying']);
        $this->assertCount(1, $state['sync']['needs_attention']);
        $this->assertStringNotContainsString('DataForSEO', $state['sync']['message']);
        $this->assertStringContainsString('retry automatically', $state['sync']['message']);
    }

    public function test_activation_completes_once_and_persists_the_marker(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $state = (app(GreplioActivationStateService::class))->completeActivation($tenant->refresh(), $admin);

        $this->assertSame(GreplioActivationState::ACTIVE, $state['state']);
        $this->assertTrue($state['is_active']);
        $this->assertNotNull($tenant->refresh()->activation_completed_at);

        $first = $tenant->refresh()->activation_completed_at;

        (app(GreplioActivationStateService::class))->completeActivation($tenant->refresh(), $admin);

        $this->assertSame($first?->toIso8601String(), $tenant->refresh()->activation_completed_at?->toIso8601String());
        $this->assertSame(
            1,
            GreplioTrustRecord::query()
                ->where('tenant_id', $tenant->id)
                ->where('event_type', GreplioTrustEventType::ACTIVATION_COMPLETED)
                ->count(),
        );
    }

    public function test_activation_cannot_complete_without_first_value(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->location($tenant);

        $state = (app(GreplioActivationStateService::class))->completeActivation($tenant->refresh(), $admin);

        $this->assertSame(GreplioActivationState::LOCATIONS_NEED_MONITORING, $state['state']);
        $this->assertNull($tenant->refresh()->activation_completed_at);
    }

    public function test_responsible_person_quick_setup_uses_the_canonical_assignment_model(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $member = $this->createUser($tenant);
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $state = $this->stateFor($tenant, $admin);
        $this->assertFalse($state['responsible_person']['resolved']);

        $state = (app(GreplioActivationStateService::class))
            ->assignResponsiblePerson($tenant->refresh(), $admin, (int) $member->id);

        $this->assertTrue($state['responsible_person']['resolved']);
        $this->assertSame($member->name, $state['responsible_person']['name']);

        $this->assertDatabaseHas('location_user_assignments', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $member->id,
            'is_primary' => true,
        ]);

        $this->assertSame((int) $member->id, (int) $tenant->refresh()->operations_default_owner_user_id);
    }

    public function test_single_owner_workspace_is_already_resolved(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $state = $this->stateFor($tenant, $admin);

        $this->assertTrue($state['responsible_person']['resolved']);
        $this->assertSame('single_owner', $state['responsible_person']['source']);
    }

    public function test_notification_quick_setup_reuses_the_canonical_preference_store(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $this->assertFalse($this->stateFor($tenant, $admin)['notifications']['confirmed']);

        $state = (app(GreplioActivationStateService::class))
            ->useRecommendedAlertDefaults($tenant->refresh(), $admin);

        $this->assertTrue($state['notifications']['confirmed']);
        $this->assertDatabaseHas('alert_notification_preferences', [
            'tenant_id' => $tenant->id,
            'channel' => 'in_app',
            'enabled' => true,
        ]);
    }

    public function test_first_actions_reuse_the_canonical_dashboard_managers(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        $state = $this->stateFor($tenant, $admin);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $admin);

        $this->assertNotSame([], $state['first_actions'], json_encode([
            'state' => $state['state'],
            'drafts' => ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->count(),
            'needs_you' => count($brief['needs_you'] ?? []),
            'ready_for_you' => count($brief['ready_for_you'] ?? []),
        ]));
        $owners = array_column($state['first_actions'], 'owner');
        $this->assertLessThanOrEqual(3, count($state['first_actions']));

        $canonical = ($brief['needs_you'] ?? []) !== [] ? $brief['needs_you'] : ($brief['ready_for_you'] ?? []);
        $canonical = array_slice($canonical, 0, 3);

        $this->assertSame(array_column($canonical, 'source_id'), array_column($state['first_actions'], 'key'));
        $this->assertSame(array_column($canonical, 'canonical_owner'), $owners);
        $this->assertContains('Reviews', array_column($brief['ready_for_you'] ?? [], 'canonical_owner'));
    }

    public function test_render_derives_state_without_writes_or_external_calls(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->act($tenant, $admin);

        $this->get(DashboardPage::getUrl(tenant: $tenant))->assertSuccessful();

        $this->assertSame(0, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_new_tenant_dashboard_shows_one_activation_surface(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->assertSuccessful()->getContent();

        $this->assertSame(1, substr_count($html, 'data-greplio-activation-home'));
        $this->assertStringContainsString('Get Greplio working for you', $html);
        $this->assertStringNotContainsString('data-greplio-getting-started-card', $html);
    }

    public function test_mature_tenant_never_sees_the_onboarding_activation_card(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);
        $tenant->forceFill([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'activation_completed_at' => now(),
        ])->save();

        $this->act($tenant, $admin);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->assertSuccessful()->getContent();

        $this->assertStringNotContainsString('data-greplio-activation-home', $html);
        $this->assertStringNotContainsString('Get Greplio working for you', $html);
        $this->assertSame(GreplioActivationState::ACTIVE, $this->stateFor($tenant->refresh(), $admin)['state']);
    }

    public function test_state_is_tenant_isolated(): void
    {
        [$tenantA, $adminA] = $this->tenantWithAdmin();
        [$tenantB] = $this->tenantWithAdmin();
        $this->location($tenantB);

        $state = $this->stateFor($tenantB, $adminA);

        $this->assertSame(GreplioActivationState::NO_LOCATIONS, $state['state']);
        $this->assertSame(0, $state['locations_count']);
    }

    public function test_observed_milestones_use_real_timestamps_and_are_idempotent(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location, withSyncedReviews: true);

        $service = app(GreplioActivationStateService::class);
        $service->recordObservedMilestones($tenant);
        $service->recordObservedMilestones($tenant);

        $this->assertSame(1, GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('event_type', GreplioTrustEventType::LOCATION_ADDED)
            ->count());

        $record = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('event_type', GreplioTrustEventType::LOCATION_ADDED)
            ->first();

        $this->assertSame(
            $location->created_at?->toIso8601String(),
            $record?->occurred_at?->toIso8601String(),
        );

        $timings = $service->timingsFor($tenant->refresh());

        $this->assertNotNull($timings['time_to_first_location']);
        $this->assertNotNull($timings['time_to_monitoring_start']);
    }

    public function test_no_review_state_is_treated_as_unavailable_not_an_error(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $location = $this->location($tenant);
        $this->connectMonitoring($location);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReviewSyncStatus::COMPLETED,
        ]);

        $state = $this->stateFor($tenant, $admin);

        $this->assertSame(GreplioActivationState::SYNCING, $state['state']);
        $this->assertSame('complete', $state['sync']['state']);
        $this->assertSame([], $state['sync']['needs_attention']);
        $this->assertFalse($state['first_value_ready']);
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantWithAdmin(): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $admin];
    }

    private function location(Tenant $tenant): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
    }

    private function connectMonitoring(Location $location, bool $withSyncedReviews = false): void
    {
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
        ]);

        if (! $withSyncedReviews) {
            return;
        }

        ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'status' => ReviewSyncStatus::COMPLETED,
        ]);

        Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function stateFor(Tenant $tenant, User $user): array
    {
        return app(GreplioActivationStateService::class)->stateFor($tenant, $user);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
