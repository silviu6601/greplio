<?php

namespace Tests\Feature;

use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioSetupProfile;
use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\SetupGoLive;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Locations\Pages\ImportLocations;
use App\Filament\Dashboard\Resources\Locations\Pages\ListLocations;
use App\Filament\Dashboard\Widgets\GreplioActivationStatusWidget;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Activation\LocationActivationSummaryService;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\GoLive\GreplioSetupProfileService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use ReflectionClass;

/**
 * Step 24H.2 — complete activation parity + Setup & Go-Live retirement.
 *
 * The three Step24H.1 blockers (bulk import, profile/default apply, Go live)
 * get contextual homes in Locations using the canonical services. Nothing is
 * reimplemented and the compatibility route stays routable.
 */
class GreplioActivationParityStep24H2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_import_locations_page_is_reachable_from_the_locations_resource(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->act($tenant, $admin);

        $this->get(ImportLocations::getUrl())->assertSuccessful();
        $this->assertTrue(ImportLocations::canAccess());

        $listSource = file_get_contents((new ReflectionClass(ListLocations::class))->getFileName());
        $this->assertStringContainsString("Action::make('importLocations')", $listSource);
        $this->assertStringContainsString('ImportLocations::getUrl()', $listSource);
    }

    public function test_import_page_reuses_the_canonical_import_service(): void
    {
        $source = file_get_contents((new ReflectionClass(ImportLocations::class))->getFileName());

        $this->assertStringContainsString('GreplioBulkLocationImportService', $source);
        $this->assertStringContainsString('->preview(', $source);
        $this->assertStringContainsString('->import(', $source);
    }

    public function test_import_is_denied_without_create_location_permission(): void
    {
        $tenant = $this->createTenant();
        $viewer = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->act($tenant, $viewer);

        $this->assertFalse(
            ImportLocations::canAccess(),
            'Import must require the create-locations permission.',
        );
    }

    public function test_business_settings_action_uses_the_canonical_profile_service(): void
    {
        $listSource = file_get_contents((new ReflectionClass(ListLocations::class))->getFileName());
        $this->assertStringContainsString("Action::make('businessSettings')", $listSource);
        $this->assertStringContainsString('GreplioSetupProfileService', $listSource);

        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);

        $result = app(GreplioSetupProfileService::class)->apply($tenant, $admin, GreplioSetupProfile::MANAGED);

        $this->assertTrue((bool) $result['applied']);
        $this->assertSame(GreplioSetupProfile::MANAGED, $tenant->fresh()->setup_profile);
    }

    public function test_go_live_action_is_available_before_activation_and_hidden_after(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->location($tenant);
        $this->act($tenant, $admin);

        Livewire::test(ListLocations::class)
            ->assertActionVisible('goLive');

        $tenant->update(['go_live_state' => GreplioGoLiveState::LIVE]);

        Livewire::test(ListLocations::class)
            ->assertActionHidden('goLive');
    }

    public function test_go_live_is_hidden_when_a_location_is_hard_blocked(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $location = $this->location($tenant);
        $this->act($tenant, $admin);

        Livewire::test(ListLocations::class)->assertActionVisible('goLive');

        app(GreplioAutonomyPolicyService::class)->setPolicy($tenant, $admin, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => GreplioAutonomyMode::PAUSED,
            'enabled' => true,
        ]);

        Livewire::test(ListLocations::class)->assertActionHidden('goLive');
    }

    public function test_setup_and_go_live_leaves_navigation_but_stays_routable(): void
    {
        $this->assertFalse(
            (new ReflectionClass(SetupGoLive::class))->getStaticPropertyValue('shouldRegisterNavigation'),
            'Setup & Go-Live must not be a primary navigation destination after parity.',
        );

        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $this->act($tenant, $admin);

        // Compatibility route remains reachable for old bookmarks/deep links.
        $this->get(SetupGoLive::getUrl())->assertSuccessful();
    }

    public function test_locations_navigation_still_contains_the_resource(): void
    {
        $this->assertSame('Locations', LocationResource::getNavigationLabel());
        $this->assertNull(LocationResource::getNavigationGroup());
    }

    public function test_notification_defaults_have_a_settings_home(): void
    {
        $path = app_path('Filament/Dashboard/Resources/AlertNotificationPreferences/Pages/ListAlertNotificationPreferences.php');
        $source = file_get_contents($path);

        $this->assertStringContainsString("Action::make('createDefaults')", $source);
        $this->assertStringContainsString('AlertNotificationPreferenceService', $source);
    }

    public function test_operational_failure_does_not_recreate_first_time_onboarding(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->admin($tenant);
        $location = $this->location($tenant);
        $this->act($tenant, $admin);

        // The tenant is already live; losing the Google connection must read as
        // a connection issue, never as brand-new onboarding.
        $tenant->update(['go_live_state' => GreplioGoLiveState::LIVE]);
        $location->update(['status' => LocationStatus::ACTIVE]);

        $summary = app(LocationActivationSummaryService::class)
            ->forLocation($location);

        $this->assertSame(
            LocationActivationSummaryService::STATUS_NEEDS_SETUP,
            $summary['status'],
        );
        $this->assertContains('Connect Google', $summary['reasons']);

        // The dashboard activation card is lifecycle-aware: it still points at
        // the operational fix, not a new onboarding wizard.
        $widget = new GreplioActivationStatusWidget;
        $activation = $widget->activation();
        $this->assertNotNull($activation);
        $this->assertTrue($activation['tenant_live']);
    }

    private function admin(Tenant $tenant): User
    {
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
            TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
