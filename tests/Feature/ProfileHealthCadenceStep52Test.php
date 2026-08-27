<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\LocationSeoSuggestionService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class ProfileHealthCadenceStep52Test extends FeatureTest
{
    use DatabaseTransactions;

    private GoogleProfileHealthService $health;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('app.teams_enabled', false);
        $this->health = app(GoogleProfileHealthService::class);
    }

    private function dashboardActor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }

    // ── Canonical age semantics ──────────────────────────────

    public function test_post_today_is_zero_days(): void
    {
        $this->assertSame(0, LocationSeoSnapshot::daysSinceLatestPost(now(), now()));
    }

    public function test_post_eight_days_ago_is_positive_eight(): void
    {
        $this->assertSame(8, LocationSeoSnapshot::daysSinceLatestPost(now()->subDays(8), now()));
    }

    public function test_post_45_days_ago_is_45(): void
    {
        $this->assertSame(45, LocationSeoSnapshot::daysSinceLatestPost(now()->subDays(45), now()));
    }

    public function test_post_60_days_ago_is_60(): void
    {
        $this->assertSame(60, LocationSeoSnapshot::daysSinceLatestPost(now()->subDays(60), now()));
    }

    public function test_future_timestamp_never_negative(): void
    {
        $this->assertSame(0, LocationSeoSnapshot::daysSinceLatestPost(now()->addDay(), now()));

        // Legacy reversed-sign rows derive the correct positive age from
        // timestamps.
        $snapshot = LocationSeoSnapshot::factory()->create([
            'latest_post_at' => now()->subDays(8),
            'synced_at' => now(),
            'days_since_latest_post' => -8,
        ]);

        $this->assertSame(8, $snapshot->effectiveDaysSinceLatestPost());
        $this->assertGreaterThanOrEqual(0, $snapshot->effectiveDaysSinceLatestPost());
    }

    public function test_no_post_case_preserved(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 0,
            'latest_post_at' => null,
            'days_since_latest_post' => null,
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'no_google_posts');

        $this->assertNotNull($issue);
        $this->assertSame('No Google posts yet', $issue['title']);
        $this->assertSame(GoogleProfileHealthService::ACTION_CREATE_GOOGLE_POST, $issue['action_type']);
    }

    // ── Health firing ────────────────────────────────────────

    public function test_stale_cadence_fires_at_60_days(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 3,
            'latest_post_at' => now()->subDays(60),
            'synced_at' => now(),
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'no_recent_google_post');

        $this->assertNotNull($issue);
        $this->assertStringContainsString('60', (string) $issue['title']);
        $this->assertSame('Publish a current business update', $issue['action']);
    }

    public function test_fresh_cadence_does_not_fire(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 3,
            'latest_post_at' => now()->subDays(8),
            'synced_at' => now(),
        ]);

        $issues = $this->health->issuesForTenant($tenant->id);

        $this->assertNull($issues->firstWhere('code', 'no_recent_google_post'));
        $this->assertNull($issues->firstWhere('code', 'no_google_posts'));
    }

    public function test_dental_clinic_example_resolves_to_positive_and_stays_healthy(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Dental Clinic Demo Postify']);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 39,
            'latest_post_at' => now()->parse('2026-08-19 11:00:12'),
            'synced_at' => now()->parse('2026-08-27 03:00:32'),
            'days_since_latest_post' => -8,
        ]);

        $snapshot = LocationSeoSnapshot::query()->where('location_id', $location->id)->first();
        $days = $snapshot->effectiveDaysSinceLatestPost();

        $this->assertNotNull($days);
        $this->assertGreaterThanOrEqual(7, $days);
        $this->assertLessThanOrEqual(8, $days);

        $issues = $this->health->issuesForTenant($tenant->id);
        $this->assertNull($issues->firstWhere('code', 'no_recent_google_post'));
        $this->assertNull($issues->firstWhere('code', 'no_google_posts'));
    }

    // ── Generator input ──────────────────────────────────────

    public function test_generator_post_cadence_input_uses_corrected_semantics(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 2,
            'latest_post_at' => now()->subDays(60),
            'synced_at' => now(),
            'days_since_latest_post' => -60,
        ]);

        $input = app(LocationSeoSuggestionService::class)->safeInput($location);

        $this->assertSame(60, $input['post_cadence']['days_since_latest_post']);
    }

    // ── Display safety ───────────────────────────────────────

    public function test_profile_health_never_displays_negative_days(): void
    {
        $tenant = $this->createTenant();
        $stale = Location::factory()->create(['tenant_id' => $tenant->id]);
        $future = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $stale->id,
            'posts_count' => 3,
            'latest_post_at' => now()->subDays(60),
            'synced_at' => now(),
            'days_since_latest_post' => -60,
        ]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $future->id,
            'posts_count' => 3,
            'latest_post_at' => now()->addDay(),
            'synced_at' => now(),
            'days_since_latest_post' => 1,
        ]);

        $issues = $this->health->issuesForTenant($tenant->id);
        $titles = $issues->pluck('title')->implode('|');

        $this->assertStringNotContainsString('-', $titles);
        $this->assertStringContainsString('60', $titles);
        $this->assertStringNotContainsString('No Google post in 1 days', $titles);
    }

    // ── Tenant / regression ──────────────────────────────────

    public function test_tenant_and_location_scoping_unchanged(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);

        foreach ([[$tenantA, $locationA], [$tenantB, $locationB]] as [$tenant, $location]) {
            LocationSeoSnapshot::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'posts_count' => 2,
                'latest_post_at' => now()->subDays(60),
                'synced_at' => now(),
            ]);
        }

        $issues = $this->health->issuesForTenant($tenantA->id);

        $this->assertSame(1, $issues->count());
        $this->assertSame($locationA->id, $issues->first()['location_id']);
    }

    public function test_no_provider_write_during_pages(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 2,
            'latest_post_at' => now()->subDays(60),
            'synced_at' => now(),
        ]);

        Http::preventStrayRequests();

        Livewire::test(ListLocationSeoSuggestions::class)->assertOk();
        Livewire::test(GoogleProfileHealth::class)->assertOk();
    }
}
