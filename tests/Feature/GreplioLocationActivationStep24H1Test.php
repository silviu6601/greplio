<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource;
use App\Filament\Dashboard\Widgets\GreplioActivationStatusWidget;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Activation\LocationActivationSummaryService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 24H.1 — KISS activation + responsibility.
 *
 * Presentation-level activation read model over existing readiness,
 * responsibility and QR data. No new schema. No provider calls.
 */
class GreplioLocationActivationStep24H1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_workspace_owner_resolves_as_default_responsible_person(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $location = $this->location($tenant);

        $people = app(LocationActivationSummaryService::class)->responsiblePeople($location);

        $this->assertCount(1, $people);
        $this->assertSame($admin->id, $people->first()->id);
    }

    public function test_assigned_manager_is_returned_and_receives_flags_are_preserved(): void
    {
        $tenant = $this->createTenant();
        $this->admin($tenant);
        $location = $this->location($tenant);
        $manager = $this->createUser($tenant, [], ['name' => 'Location Manager']);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $manager->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            'receives_alerts' => true,
            'receives_tasks' => false,
            'receives_reports' => true,
            'is_primary' => true,
        ]);

        $people = app(LocationActivationSummaryService::class)->responsiblePeople($location);

        $this->assertSame([$manager->id], $people->pluck('id')->all());

        $assignment = LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('user_id', $manager->id)
            ->firstOrFail();
        $this->assertTrue((bool) $assignment->receives_alerts);
        $this->assertFalse((bool) $assignment->receives_tasks);
        $this->assertTrue((bool) $assignment->receives_reports);
        $this->assertTrue((bool) $assignment->is_primary);
    }

    public function test_paused_location_reports_paused_status(): void
    {
        $tenant = $this->createTenant();
        $this->admin($tenant);
        $location = $this->location($tenant, ['status' => LocationStatus::INACTIVE]);

        $summary = app(LocationActivationSummaryService::class)->forLocation($location);

        $this->assertSame(LocationActivationSummaryService::STATUS_PAUSED, $summary['status']);
    }

    public function test_active_location_without_google_connection_needs_setup(): void
    {
        $tenant = $this->createTenant();
        $this->admin($tenant);
        $location = $this->location($tenant);

        $summary = app(LocationActivationSummaryService::class)->forLocation($location);

        $this->assertSame(LocationActivationSummaryService::STATUS_NEEDS_SETUP, $summary['status']);
        $this->assertContains('Connect Google', $summary['reasons']);
        $this->assertFalse($summary['google_connected']);
    }

    public function test_activated_location_with_connection_owner_and_review_data_is_ready(): void
    {
        $tenant = $this->createTenant();
        $this->admin($tenant);
        $location = $this->location($tenant);
        $this->googleConnect($location);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $summary = app(LocationActivationSummaryService::class)->forLocation($location);

        $this->assertSame(LocationActivationSummaryService::STATUS_READY, $summary['status']);
        $this->assertSame([], $summary['reasons']);
        $this->assertTrue($summary['google_connected']);
        // Activation is complete; the only remaining suggestion is the
        // recommended (non-blocking) QR review sign.
        $this->assertNotNull($summary['next_action']);
        $this->assertSame('Create QR review sign', $summary['next_action']['label']);
    }

    public function test_qr_review_asset_is_recommended_never_required_and_stops_when_it_exists(): void
    {
        $tenant = $this->createTenant();
        $this->admin($tenant);
        $location = $this->location($tenant);

        $service = app(LocationActivationSummaryService::class);
        $before = $service->forLocation($location);

        $requiredKeys = array_column($before['required'], 'key');
        $this->assertNotContains('qr_review_asset', $requiredKeys, 'QR must never be a required activation step.');
        $this->assertSame(['qr_review_asset'], array_column($before['recommended'], 'key'));
        $this->assertStringContainsString('Not required to go live', $before['recommended'][0]['message']);

        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        $after = $service->forLocation($location->fresh());

        $this->assertTrue($after['has_qr_asset']);
        $this->assertSame([], $after['recommended']);
    }

    public function test_lightweight_status_reflects_connection_responsibility_and_reviews(): void
    {
        $tenant = $this->createTenant();
        $this->admin($tenant);
        $connected = $this->location($tenant, ['name' => 'Connected Venue']);
        $this->googleConnect($connected);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $connected->id]);
        ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $connected->id]);

        // Connected + reviewed but no QR asset yet → recommended next step.
        $noQr = $this->location($tenant, ['name' => 'No QR Venue']);
        $this->googleConnect($noQr);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $noQr->id]);

        $waiting = $this->location($tenant, ['name' => 'Waiting Venue']);
        $this->googleConnect($waiting);

        $plain = $this->location($tenant, ['name' => 'Plain Venue']);

        $rows = app(LocationActivationSummaryService::class)
            ->lightweightForLocations(collect([$connected, $noQr, $waiting, $plain]));

        $this->assertSame(LocationActivationSummaryService::STATUS_READY, $rows[$connected->id]['status']);
        $this->assertSame(LocationActivationSummaryService::STATUS_READY, $rows[$noQr->id]['status']);
        $this->assertSame(LocationActivationSummaryService::STATUS_WAITING_FOR_DATA, $rows[$waiting->id]['status']);
        $this->assertSame(LocationActivationSummaryService::STATUS_NEEDS_SETUP, $rows[$plain->id]['status']);
        $this->assertNotSame('Not set', $rows[$connected->id]['responsible']);
        $this->assertSame('Create a QR review sign', $rows[$noQr->id]['next_label']);
        $this->assertSame('Connect Google', $rows[$plain->id]['next_label']);
    }

    public function test_dashboard_activation_widget_only_appears_while_activation_is_incomplete(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->act($tenant, $admin);

        // No locations yet → no activation card.
        $this->assertNull((new GreplioActivationStatusWidget)->activation());

        $location = $this->location($tenant);
        $incomplete = (new GreplioActivationStatusWidget)->activation();
        $this->assertNotNull($incomplete);
        $this->assertSame($location->id, $incomplete['location']->id);

        // Complete activation → the card disappears.
        $this->googleConnect($location);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);

        $this->assertNull((new GreplioActivationStatusWidget)->activation());
    }

    public function test_responsible_person_action_assigns_a_tenant_member_and_respects_scope(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $location = $this->location($tenant);
        $manager = $this->createUser($tenant, [], ['name' => 'Acting Manager']);
        $outsider = $this->createUser($this->createTenant(), [], ['name' => 'Outsider']);

        $service = app(LocationActivationSummaryService::class);

        $assigned = $service->assignResponsiblePerson($tenant, $location, $manager->id, [
            'is_primary' => true,
            'receives_alerts' => true,
            'receives_tasks' => true,
            'receives_reports' => true,
        ]);

        $this->assertTrue($assigned);

        $this->assertDatabaseHas('location_user_assignments', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $manager->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            'is_primary' => true,
            'receives_alerts' => true,
            'receives_tasks' => true,
            'receives_reports' => true,
        ]);

        // A user from another tenant can never be assigned.
        $refused = $service->assignResponsiblePerson($tenant, $location, $outsider->id, [
            'is_primary' => true,
            'receives_alerts' => true,
            'receives_tasks' => true,
            'receives_reports' => true,
        ]);

        $this->assertFalse($refused);
        $this->assertDatabaseMissing('location_user_assignments', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $outsider->id,
        ]);

        // Primary assignment is unique per location.
        $secondary = $this->createUser($tenant, [], ['name' => 'Second Manager']);
        $service->assignResponsiblePerson($tenant, $location, $secondary->id, ['is_primary' => true]);

        $this->assertSame(
            1,
            LocationUserAssignment::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('is_primary', true)
                ->count(),
        );
    }

    public function test_review_request_asset_create_prefills_only_accessible_location(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $location = $this->location($tenant);
        $this->act($tenant, $admin);

        $url = ReviewRequestAssetResource::getUrl(
            'create',
            ['location_id' => $location->id],
            true,
            'dashboard',
            tenant: $tenant,
        );

        $this->get($url)->assertSuccessful()->assertSee((string) $location->name, false);
    }

    private function admin(Tenant $tenant): User
    {
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, array $attributes = []): Location
    {
        return Location::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ], $attributes));
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function googleConnect(Location $location): void
    {
        $workspace = SocialWorkspace::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'bundle_social',
            'external_team_id' => 'team_'.fake()->uuid(),
            'role' => 'primary',
            'status' => 'active',
            'name' => 'WS',
        ]);
        $connection = SocialConnection::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => 'GOOGLE_BUSINESS',
            'external_social_account_id' => 'sa_'.fake()->uuid(),
            'selected_channel_id' => 'accounts/1/locations/'.$location->id,
            'status' => 'connected',
            'last_reconciled_at' => now(),
        ]);
        $destination = SocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => 'GOOGLE_BUSINESS',
            'external_channel_id' => 'accounts/1/locations/'.$location->id,
            'external_destination_id' => 'accounts/1/locations/'.$location->id,
            'name' => $location->name,
            'address' => 'Test address',
            'destination_identity_hash' => hash('sha256', (string) $location->id),
            'status' => 'discovered',
            'last_seen_at' => now(),
        ]);
        LocationSocialDestination::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => 'GOOGLE_BUSINESS',
            'provider_channel_id' => 'accounts/1/locations/'.$location->id,
            'role' => 'primary',
            'status' => 'verified',
            'verified_at' => now(),
        ]);

        ExternalLocationIdentity::query()->firstOrCreate(
            [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'provider_slug' => 'google',
            ],
            [
                'provider_location_id' => 'places/'.$location->id,
                'external_id_type' => 'place_id',
                'external_id_value' => 'places/'.$location->id,
                'place_id' => 'places/'.$location->id,
            ],
        );
    }
}
