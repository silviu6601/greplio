<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileManager;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 28B / 28B.1 — Google Profile Health production wiring.
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class GoogleProfileHealthProductionStep28BTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.google_profile_manager_canonical_enabled', true);
    }

    public function test_analysis_is_queued_asynchronously_only(): void
    {
        $service = app(GoogleProfileManagerProductionService::class);

        config()->set('queue.default', 'sync');
        $this->assertFalse($service->shouldQueueAnalysis());

        config()->set('queue.default', 'redis');
        $this->assertTrue($service->shouldQueueAnalysis());

        config()->set('services.greplio.google_profile_manager_canonical_enabled', false);
        $this->assertFalse($service->shouldQueueAnalysis());
    }

    public function test_capability_actions_are_truthful(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC', ['google_maps_url' => 'https://maps.google.com/?cid=123']);

        $phone = GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create([
            'title' => 'Add a phone number',
            'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
        ]);

        $post = GoogleProfileHealthIssue::factory()->forLocation($location, 'publish_google_post')->create([
            'title' => 'Publish a current update',
            'action_capability' => GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO,
            'priority' => GoogleProfileManager::PRIORITY_KEEP_FRESH,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        /*
         * Step 35B — the manager states the capability truthfully: a profile
         * field the customer must edit says so, and the Google Post cadence is
         * never a Profile Health task.
         */
        $contract = app(ProfileHealthCustomerContract::class);
        $detail = $contract->detail($location);

        $this->assertSame('Contact details', $detail['primary']['label']);
        $this->assertSame('Fix in Google', $detail['primary']['action_label']);
        $this->assertSame(ProfileHealthCustomerContract::GOOGLE_EDITOR_URL, $detail['primary']['destination']);
        $this->assertSame('CUSTOMER_ACTION_REQUIRED', $detail['primary']['capability']);
        $this->assertSame([], $detail['secondary'], 'a post cadence issue never becomes a Profile Health task');

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Add your phone number and website')
            ->assertDontSee('Publish a current update')
            ->assertDontSee('Create Google Post');

        $this->assertSame(GoogleProfileManager::CAPABILITY_OPEN_GOOGLE, $phone->action_capability);
        $this->assertSame(GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO, $post->action_capability);
    }

    public function test_rollback_switch_renders_the_legacy_checklist(): void
    {
        config()->set('services.greplio.google_profile_manager_canonical_enabled', false);

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Legacy Location');

        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'dataforseo',
            'missing_profile_fields' => ['phone'],
            'profile_completeness_score' => 80,
            'synced_at' => now(),
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Health issue')
            ->assertSee('Recommended action');
    }

    public function test_tenant_isolation_and_no_provider_calls_on_render(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Visible Location');
        $issue = GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create();

        [$otherTenant] = $this->actor();
        GoogleProfileHealthIssue::factory()
            ->forLocation($this->location($otherTenant, 'Hidden Location'), 'missing_hours')
            ->create(['title' => 'Add regular opening hours']);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Visible Location')
            ->assertDontSee('Hidden Location')
            ->mountAction('locationDetails', ['location' => $location->id])
            ->assertMountedActionModalSee(['Profile summary', 'Most important']);

        $this->assertSame(0, Http::recorded()->count());
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        return [$tenant, $user];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function location(Tenant $tenant, string $name, array $attributes = []): Location
    {
        return Location::factory()->create($attributes + [
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Iași',
            'state' => 'IS',
        ]);
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
