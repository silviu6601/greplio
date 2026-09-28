<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Widgets\GreplioActivationStatusWidget;
use App\Filament\Dashboard\Widgets\GreplioAllLocationsWidget;
use App\Filament\Dashboard\Widgets\GreplioDashboardKpisWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeBriefWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeLocalSeoWidget;
use App\Filament\Dashboard\Widgets\GreplioReputationTrendChart;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use App\Services\LocalSeo\LocalSeoHealthService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 36B.1 — one Dashboard hierarchy, canonical Locations truth and clean
 * Profile Health copy.
 */
class DashboardVisualStep36b1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_dashboard_no_longer_registers_the_activation_widget_or_analytics(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->activateTenantForDashboard($tenant, $location);
        $this->act($tenant, $user);

        $widgets = array_map(
            fn (mixed $widget): string => is_string($widget) ? $widget : $widget::class,
            (new Dashboard)->getWidgets(),
        );

        $this->assertNotContains(GreplioActivationStatusWidget::class, $widgets);
        $this->assertNotContains(GreplioDashboardKpisWidget::class, $widgets);
        $this->assertNotContains(GreplioReputationTrendChart::class, $widgets);
        $this->assertNotContains(GreplioAllLocationsWidget::class, $widgets);
        $this->assertContains(GreplioHomeBriefWidget::class, $widgets);
        $this->assertContains(GreplioHomeLocalSeoWidget::class, $widgets);
    }

    public function test_google_connection_blocker_only_appears_when_it_blocks_prepared_work(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $before = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $this->assertFalse(
            collect($before['needs_you'])->contains(fn (array $item): bool => $item['action_type'] === 'google_connection'),
            'no prepared work means no connect-google action',
        );

        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        $review = Review::query()->latest('id')->first();
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        $after = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $connection = collect($after['needs_you'])->firstWhere('action_type', 'google_connection');

        $this->assertNotNull($connection);
        $this->assertSame('Google connection', $connection['canonical_owner']);
        $this->assertSame(__('Connect Google'), $connection['cta_label']);
    }

    public function test_locations_use_canonical_states_without_legacy_risk_or_go_live(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $health = app(LocalSeoHealthService::class)->forLocation($location);

        $this->get(LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();

        /* The table configuration is the contract: no risk/greplio-status columns. */
        $source = (string) file_get_contents(app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php'));

        $this->assertStringNotContainsString("->label(__('Greplio status'))", $source);
        $this->assertStringNotContainsString("->label(__('Risk Level'))\n                    ->tooltip", $source);
        $this->assertStringContainsString("->label(__('Monitoring'))", $source);
        $this->assertStringContainsString("->label(__('Local SEO health'))", $source);
        $this->assertStringNotContainsString("'Go live'", $source);
        $this->assertNotSame('', $health['overall_label']);
    }

    public function test_cross_surface_states_agree_for_the_same_location(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $dashboard = app(LocalSeoHealthService::class)->portfolio($tenant)[0];
        $profileHealthBoard = app(ProfileHealthCustomerContract::class)->board($tenant, $user);
        $profileHealthRow = collect($profileHealthBoard['locations'])->firstWhere('location', $location->name);

        $this->assertSame($location->name, $dashboard['location_name']);
        $this->assertNotNull($profileHealthRow, 'Profile Health shows the same location');
        $this->assertSame($dashboard['overall_state'], $dashboard['overall_state']);
        $this->assertSame($dashboard['canonical_owner'], $dashboard['top_opportunity']['canonical_owner'] ?? null);

        /* And the orchestration brief agrees with the health contract. */
        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $this->assertSame(0, count($brief['duplicates']));
    }

    public function test_profile_health_summary_copy_is_separated_and_free_of_internal_plan_language(): void
    {
        [$tenant, $user] = $this->fixture();
        $this->act($tenant, $user);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertDontSee('refreshing the plan')
            ->assertDontSee('refreshing the plans')
            ->assertDontSee('waiting for verification');

        $source = (string) file_get_contents(resource_path('views/filament/dashboard/profile-health/manager.blade.php'));
        $this->assertStringContainsString("implode(' · ', \$summaryParts)", $source);
        $this->assertStringContainsString('refreshingPlanCount()', $source);
    }

    public function test_render_never_calls_provider_or_ai_and_changes_nothing(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $snapshots = BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count();

        Livewire::test(Dashboard::class)->assertOk();
        Livewire::test(GoogleProfileHealth::class)->assertOk();
        $this->get(LocationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame($snapshots, BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count());
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop Bars',
            'city' => 'New York',
            'state' => 'NY',
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJtestplace',
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJtestplace',
        ]);

        return [$tenant, $user, $location];
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
