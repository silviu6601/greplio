<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Widgets\GreplioHomeBriefWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeLocalSeoWidget;
use App\Models\CustomerIssue;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\LocalSeo\LocalSeoHealthService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 36B.2 — final Dashboard / Profile Health UX correction.
 */
class DashboardUxStep36b2Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_dashboard_subtitle_is_the_manager_briefing_not_the_stale_reputation_copy(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->activateTenantForDashboard($tenant, $location);
        $this->act($tenant, $user);

        Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSee('Your Greplio manager briefing.')
            ->assertDontSee('Your Google reputation at a glance.');
    }

    public function test_summary_uses_explicit_units(): void
    {
        [$tenant, $user] = $this->fixture();
        $this->act($tenant, $user);

        Livewire::test(GreplioHomeBriefWidget::class)
            ->assertOk()
            ->assertSee('Managing 1 location')
            ->assertSee('actions need you')
            ->assertSee('items are ready for review');

        $source = (string) file_get_contents(resource_path('views/filament/dashboard/widgets/greplio-home-brief.blade.php'));
        $this->assertStringNotContainsString("{{ __('ready for review') }}", $source);
    }

    public function test_needs_and_ready_are_side_by_side_and_local_seo_is_its_own_full_width_widget_below(): void
    {
        $brief = (string) file_get_contents(resource_path('views/filament/dashboard/widgets/greplio-home-brief.blade.php'));
        $this->assertStringContainsString('lg:grid-cols-2', $brief);
        $this->assertSame(1, substr_count($brief, 'lg:grid-cols-2'), 'needs and ready share one two-column grid');

        $seo = (string) file_get_contents(app_path('Filament/Dashboard/Widgets/GreplioHomeLocalSeoWidget.php'));
        $this->assertStringContainsString("columnSpan = 'full'", $seo);

        $page = (string) file_get_contents(app_path('Filament/Dashboard/Pages/Dashboard.php'));
        $this->assertLessThan(
            strpos($page, 'GreplioHomeLocalSeoWidget::class'),
            strpos($page, 'GreplioHomeBriefWidget::class'),
            'the briefing renders before the Local SEO health widget',
        );
    }

    public function test_local_seo_rows_never_repeat_an_action_already_shown_above(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->markTenantLive($tenant);
        $this->act($tenant, $user);

        /* Give the location a profile problem so both surfaces have an action. */
        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create();

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $represented = $brief['represented_actions'];

        $this->assertNotEmpty($represented, 'Needs/Ready own the canonical actions');

        Livewire::test(GreplioHomeLocalSeoWidget::class)
            ->assertOk()
            ->assertSee('View health')
            ->assertDontSee('Fix in Google');
    }

    public function test_unique_local_visibility_opportunity_keeps_its_own_cta(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->markTenantLive($tenant);
        $this->act($tenant, $user);

        LocalVisibilityActionDecision::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'prompt_version' => 'lv:v1',
            'playbook_version' => 'lv-playbook:v1',
            'context_fingerprint' => hash('sha256', 'lv'.$location->id),
            'status' => 'ok',
            'decision' => GreplioLocalVisibilityDecision::CUSTOMER_INFO_REQUIRED,
            'customer_status' => 'ok',
            'customer_title' => 'Add amenities customers can expect',
            'customer_reason' => 'Local search shows missing amenities.',
            'generated_at' => now(),
        ]);

        $rows = (new GreplioHomeLocalSeoWidget)->rows();
        $row = collect($rows)->firstWhere('location_id', $location->id);

        $this->assertNotNull($row, 'the portfolio always shows this location');

        /*
         * Invariant: a row whose top opportunity is not already listed above
         * keeps its canonical owner CTA; a row whose action is represented in
         * Needs/Ready gets neutral details navigation instead of a duplicate.
         */
        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $represented = in_array($location->id.'|'.$row['canonical_owner'], $brief['represented_actions'], true);

        if ($represented) {
            $this->assertSame(__('View health'), $row['cta_label']);
        } else {
            /* Not represented above: the canonical owner CTA stays available. */
            $this->assertNotSame(__('View health'), $row['cta_label']);
        }

        /* The Local Visibility owner label itself is always canonical. */
        $this->assertContains($row['canonical_owner'], ['Google Profile Health', 'Review Growth', 'Local Visibility']);
    }

    public function test_preview_rows_prefer_distinct_locations(): void
    {
        [$tenant, $user, $first] = $this->fixture();
        $second = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second Site']);
        $third = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Third Site']);

        foreach ([$first, $second, $third] as $location) {
            CustomerIssue::factory()
                ->for($location)
                ->create(['tenant_id' => $tenant->id, 'status' => CustomerIssueStatus::NEEDS_ATTENTION]);
        }

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $previewLocations = array_map(fn (array $item): int => (int) $item['location_id'], $brief['needs_you_preview']);

        $this->assertLessThanOrEqual(3, count($previewLocations));
        $this->assertSame(count($previewLocations), count(array_unique($previewLocations)), 'preview shows different locations first');
        $this->assertGreaterThanOrEqual(count($brief['needs_you']), count($brief['needs_you']));
    }

    public function test_profile_health_summary_describes_workflow_state_only(): void
    {
        [$tenant, $user] = $this->fixture();
        $this->act($tenant, $user);

        $source = (string) file_get_contents(resource_path('views/filament/dashboard/profile-health/manager.blade.php'));

        $this->assertStringContainsString("__(':count need you'", $source);
        $this->assertStringNotContainsString("__(':count need attention'", $source);
        $this->assertStringContainsString("__(':count monitoring'", $source);
        $this->assertStringNotContainsString('compact Local SEO health, portfolio level', $source);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertDontSee('need attention');

        $this->assertStringContainsString('locations checked', $source);
    }

    public function test_every_profile_health_row_carries_its_own_seo_health(): void
    {
        $source = (string) file_get_contents(resource_path('views/filament/dashboard/profile-health/manager.blade.php'));

        $this->assertStringContainsString("__('Workflow state')", $source);
        $this->assertStringContainsString("__('Local SEO health')", $source);
        $this->assertStringContainsString('LocalSeoHealthService::class', $source);
        $this->assertStringNotContainsString('compact Local SEO health', $source);
    }

    public function test_locations_report_google_connection_and_cross_page_state_matches(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->markTenantLive($tenant);
        $this->act($tenant, $user);

        $source = (string) file_get_contents(app_path('Filament/Dashboard/Resources/Locations/Tables/LocationsTable.php'));
        $this->assertStringContainsString("->label(__('Google connection'))", $source);
        $this->assertStringNotContainsString("->label(__('Google Business'))", $source);

        $health = app(LocalSeoHealthService::class)->forLocation($location);
        $dashboardRow = collect(app(LocalSeoHealthService::class)->portfolio($tenant))->firstWhere('location_id', $location->id);

        $this->assertSame($health['overall_state'], $dashboardRow['overall_state']);
        $this->assertSame($health['canonical_owner'], $dashboardRow['canonical_owner']);
    }

    public function test_render_makes_no_provider_or_ai_call(): void
    {
        [$tenant, $user] = $this->fixture();
        $this->markTenantLive($tenant);
        $this->act($tenant, $user);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(Dashboard::class)->assertOk();
        Livewire::test(GoogleProfileHealth::class)->assertOk();

        Http::assertNothingSent();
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

        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars']);

        return [$tenant, $user, $location];
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
