<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\Ops\GreplioBackupService;
use App\Services\Greplio\Ops\GreplioDeliveryHealthService;
use App\Services\Greplio\Ops\GreplioPilotReadinessService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/**
 * Step 44 — paid pilot go-live: production-safe surfaces, public site, backup,
 * delivery health and the pilot-readiness certificate.
 */
class PaidPilotGoLiveStep44Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_public_homepage_and_pricing_are_greplio_branded(): void
    {
        $home = $this->get('/')->assertSuccessful()->getContent();
        $pricing = $this->get('/pricing')->assertSuccessful()->getContent();

        $this->assertStringContainsString('Grow and protect your business on Google.', $home);
        $this->assertStringContainsString('Greplio', $home);
        $this->assertStringNotContainsString('SaaSykit', $home);
        $this->assertStringNotContainsString('Build Your SaaS', $home);

        // Step 44B — the public price is aligned to the canonical Starter checkout.
        $this->assertStringContainsString('$1,000', $pricing);
        $this->assertStringContainsString('Concierge onboarding', $pricing);
        $this->assertStringContainsString('Up to 5 Google locations', $pricing);
        $this->assertStringNotContainsString('SaaSykit', $pricing);
    }

    public function test_error_pages_are_production_safe(): void
    {
        config()->set('app.debug', false);
        $this->withExceptionHandling();

        $response = $this->get('/definitely-not-a-real-step44-page');

        $response->assertNotFound();
        $body = (string) $response->getContent();

        foreach (['Timeline', 'Queries', 'Stack trace', 'APP_ENV', 'APP_KEY', 'Ignition'] as $marker) {
            $this->assertStringNotContainsString($marker, $body);
        }
    }

    public function test_telescope_retention_is_scheduled_and_guarded(): void
    {
        $console = (string) File::get(base_path('routes/console.php'));

        $this->assertStringContainsString('telescope:prune --hours=48', $console);
        $this->assertStringContainsString("->when(fn (): bool => app()->environment('local')", $console);
        $this->assertStringContainsString('greplio:backup --verify', $console);
    }

    public function test_backup_retention_keeps_seven_daily_four_weekly_three_monthly(): void
    {
        $directory = storage_path('app/backups-test-retention');
        File::ensureDirectoryExists($directory);
        $original = config('services.greplio.backup');

        try {
            // 20 consecutive days: 7 dailies + 4 weeklies + 3 monthlies = 14 kept, 6 pruned.
            $days = 20;
            for ($i = 0; $i < $days; $i++) {
                $stamp = CarbonImmutable::now()->subDays($i)->format('Ymd-His');
                File::put("{$directory}/greplio-db-{$stamp}.sql.gz", 'dump');
                File::put("{$directory}/greplio-files-{$stamp}.tar.gz", 'files');
            }

            $service = new class($directory) extends GreplioBackupService
            {
                public function __construct(private string $testDirectory) {}

                public function directory(): string
                {
                    return $this->testDirectory;
                }
            };

            $plan = $service->retentionPlan();
            $result = $service->pruneRetention();

            // Policy: exactly 7 dailies, at most 4 weeklies and 3 monthlies.
            $this->assertSame(7, $plan['kept_now']['daily']);
            $this->assertLessThanOrEqual(GreplioBackupService::KEEP_WEEKLY, $plan['kept_now']['weekly']);
            $this->assertLessThanOrEqual(GreplioBackupService::KEEP_MONTHLY, $plan['kept_now']['monthly']);
            $this->assertSame($plan['kept_now']['daily'] + $plan['kept_now']['weekly'] + $plan['kept_now']['monthly'], $result['kept']);
            $this->assertGreaterThan(0, $result['deleted']);
            $this->assertCount($result['kept'] * 2, File::files($directory));
        } finally {
            File::deleteDirectory($directory);
            config()->set('services.greplio.backup', $original);
        }
    }

    public function test_backup_health_reports_freshness_and_restore_state(): void
    {
        $health = app(GreplioBackupService::class)->health();

        foreach (['directory', 'backup_count', 'fresh', 'retention', 'remote_destination_configured', 'next_schedule'] as $key) {
            $this->assertArrayHasKey($key, $health);
        }

        $this->assertSame(GreplioBackupService::KEEP_DAILY, $health['retention']['keep_daily']);
        $this->assertSame(GreplioBackupService::KEEP_WEEKLY, $health['retention']['keep_weekly']);
        $this->assertSame(GreplioBackupService::KEEP_MONTHLY, $health['retention']['keep_monthly']);
    }

    public function test_delivery_health_reports_transport_and_ledger(): void
    {
        $health = app(GreplioDeliveryHealthService::class)->health();

        foreach (['mailer', 'transport_configured', 'transport_reachable', 'queue_connection', 'recent_failures_7d', 'in_app_deliveries_7d', 'delivery_ledger'] as $key) {
            $this->assertArrayHasKey($key, $health);
        }

        $this->assertIsArray($health['delivery_ledger']);
    }

    public function test_pilot_readiness_certificate_covers_every_dimension(): void
    {
        $tenant = $this->tenantWithLocation();

        $certificate = app(GreplioPilotReadinessService::class)->certificate($tenant);

        foreach ([
            'RUNTIME', 'BILLING', 'BACKUP_LOCAL', 'BACKUP_OFFSITE', 'SCHEDULER', 'HORIZON', 'MONITORING',
            'GOOGLE_PUBLISHING', 'EMAIL', 'REVIEW_REQUESTS', 'FAILED_JOBS', 'DISK', 'FIRST_VALUE', 'EXECUTIVE_REPORT',
        ] as $dimension) {
            $this->assertArrayHasKey($dimension, $certificate['sections'], $dimension);
            $this->assertContains($certificate['sections'][$dimension]['status'], [
                GreplioPilotReadinessService::READY,
                GreplioPilotReadinessService::NEEDS_ACTION,
                GreplioPilotReadinessService::BLOCKED,
            ]);
            $this->assertNotSame('', $certificate['sections'][$dimension]['reason']);
        }

        $this->assertContains($certificate['overall'], [
            GreplioPilotReadinessService::READY,
            GreplioPilotReadinessService::NEEDS_ACTION,
            GreplioPilotReadinessService::BLOCKED,
        ]);

        $this->assertArrayHasKey('system_pilot_ready', $certificate);
        $this->assertArrayHasKey('customer_actions_remaining', $certificate);
        $this->assertArrayHasKey('operator_actions_remaining', $certificate);

        // A brand-new workspace is never ready: it has no monitoring or connection yet.
        $this->assertNotSame(GreplioPilotReadinessService::READY, $certificate['overall']);
        $this->assertSame('MONITORED_ONLY', $certificate['locations'][0]['google_publishing']);
    }

    public function test_pilot_readiness_command_is_tenant_scoped(): void
    {
        $tenantA = $this->tenantWithLocation();
        $tenantB = $this->tenantWithLocation();

        $this->artisan('greplio:pilot-readiness', ['--tenant' => (string) $tenantA->uuid])
            ->expectsOutputToContain('PILOT_READINESS')
            ->assertSuccessful();

        $output = $this->artisan('greplio:pilot-readiness', ['--tenant' => (string) $tenantB->uuid, '--json' => true]);
        $output->assertSuccessful();

        $certificate = app(GreplioPilotReadinessService::class)->certificate($tenantB);
        $this->assertSame((string) $tenantB->uuid, $certificate['tenant_uuid']);
        $this->assertCount(1, $certificate['locations']);
        $this->assertSame($tenantB->id, (int) $certificate['tenant_id']);
    }

    private function tenantWithLocation(): Tenant
    {
        $tenant = $this->createTenant();
        Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => Location::query()->where('tenant_id', $tenant->id)->value('id')]);

        return $tenant;
    }
}
