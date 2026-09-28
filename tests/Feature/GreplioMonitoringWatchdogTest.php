<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GreplioMonitoringWatchdogTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Review::query()->delete();
        BusinessProfileSnapshot::query()->delete();
        ReviewSyncRun::query()->delete();
        ExternalLocationIdentity::query()->delete();
        Location::query()->delete();

        Bus::fake();
        Http::preventStrayRequests();
        Cache::flush();
    }

    public function test_watchdog_dry_run_does_not_dispatch_jobs(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        // Stale data triggers watchdog, but dry-run prevents dispatch
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);

        $this->artisan('greplio:monitoring-watchdog --dry-run --max-age-hours=24')
            ->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    public function test_watchdog_skips_when_data_is_fresh(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subHour(),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subHour(),
        ]);

        $this->artisan('greplio:monitoring-watchdog --max-age-hours=24')
            ->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    public function test_watchdog_triggers_catch_up_when_stale(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);

        Cache::forget('greplio.monitoring_watchdog.last_dispatched');

        $this->artisan('greplio:monitoring-watchdog --max-age-hours=24 --cooldown-hours=1')
            ->assertSuccessful();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class);
    }

    public function test_watchdog_respects_cooldown_lock(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);

        Cache::put('greplio.monitoring_watchdog.last_dispatched', now()->subMinutes(30)->toISOString(), now()->addDay());

        $this->artisan('greplio:monitoring-watchdog --max-age-hours=24 --cooldown-hours=6')
            ->assertSuccessful();

        Bus::assertNothingDispatched();
    }

    public function test_watchdog_force_bypasses_cooldown(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->googleIdentity($location);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => now()->subDays(3),
        ]);

        Cache::put('greplio.monitoring_watchdog.last_dispatched', now()->subMinutes(30)->toISOString(), now()->addDay());

        $this->artisan('greplio:monitoring-watchdog --max-age-hours=24 --cooldown-hours=6 --force')
            ->assertSuccessful();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class);
    }

    public function test_watchdog_is_registered_in_scheduler(): void
    {
        $scheduleSource = file_get_contents(base_path('routes/console.php'));

        $this->assertStringContainsString("Schedule::command('greplio:advanced-monitoring-watchdog", $scheduleSource);
        $this->assertStringContainsString('--max-review-age-hours=30', $scheduleSource);
        $this->assertStringContainsString('--max-profile-age-hours=30', $scheduleSource);
        $this->assertStringContainsString('--cooldown-hours=6', $scheduleSource);
        $this->assertStringContainsString('hourly()', $scheduleSource);
        $this->assertStringContainsString('withoutOverlapping()', $scheduleSource);
    }

    private function googleIdentity(Location $location): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJWatchdog'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJWatchdog'.$location->id,
            'place_id' => 'ChIJWatchdog'.$location->id,
            'cid' => '30000000000000000'.$location->id,
            'last_verified_at' => now(),
        ]);
    }
}
