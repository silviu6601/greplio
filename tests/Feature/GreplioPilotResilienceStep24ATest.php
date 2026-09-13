<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use App\Services\Greplio\GreplioDailyMonitoringService;
use App\Services\Greplio\Operations\GreplioProductionReadinessService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

class GreplioPilotResilienceStep24ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        config()->set('services.dataforseo.login', 'pilot-login');
        config()->set('services.dataforseo.password', 'pilot-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    public function test_provider_timeout_fails_visibly_once_and_keeps_the_canonical_retry_policy(): void
    {
        [$tenant, $location, $identity] = $this->tenantWithGoogleIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response('', 504),
        ]);

        try {
            app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);
            $this->fail('Expected the provider timeout to surface as a DataForSeoException.');
        } catch (DataForSeoException $exception) {
            $this->assertStringNotContainsString('pilot-password', $exception->getMessage());
        }

        Http::assertSentCount(1);

        $run = ReviewSyncRun::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertNotNull($run);
        $this->assertSame(ReviewSyncStatus::FAILED, $run->status);
        $this->assertNotNull($run->error_message);

        $job = new DataForSeoReviewSyncJob($location->id);
        $this->assertSame(3, $job->tries);
        $this->assertSame(180, $job->timeout);
        $this->assertSame([60, 300, 900], $job->backoff());
    }

    public function test_provider_rate_limit_is_bounded_and_operator_visible(): void
    {
        [$tenant, $location, $identity] = $this->tenantWithGoogleIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response([
                'status_code' => 40204,
                'status_message' => 'Too many requests, rate limit exceeded.',
            ], 429),
        ]);

        try {
            app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);
            $this->fail('Expected the provider rate limit to surface as a DataForSeoException.');
        } catch (DataForSeoException) {
            $this->assertTrue(true);
        }

        Http::assertSentCount(1);
        $this->assertSame(
            ReviewSyncStatus::FAILED,
            ReviewSyncRun::query()->where('tenant_id', $tenant->id)->latest('id')->value('status'),
        );
    }

    public function test_malformed_provider_payload_fails_safely_without_persisting_garbage(): void
    {
        [$tenant, $location, $identity] = $this->tenantWithGoogleIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response('not-json', 200, [
                'Content-Type' => 'application/json',
            ]),
        ]);

        try {
            app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);
            $this->fail('Expected the malformed provider payload to surface as a DataForSeoException.');
        } catch (DataForSeoException $exception) {
            $this->assertStringContainsString('invalid JSON', $exception->getMessage());
        }

        Http::assertSentCount(1);

        $run = ReviewSyncRun::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertSame(ReviewSyncStatus::FAILED, $run->status);
        $this->assertSame(0, Review::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_provider_authorization_failure_pauses_dependent_work_with_a_reconnect_signal(): void
    {
        [$tenant, $location, $identity] = $this->tenantWithGoogleIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response([
                'status_code' => 40100,
                'status_message' => 'Authorization failed. Invalid credentials for pilot-login and pilot-password.',
            ]),
        ]);

        try {
            app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);
            $this->fail('Expected the provider authorization failure to surface.');
        } catch (DataForSeoException $exception) {
            $this->assertStringNotContainsString('pilot-login', $exception->getMessage());
            $this->assertStringNotContainsString('pilot-password', $exception->getMessage());
        }

        $run = ReviewSyncRun::query()->where('tenant_id', $tenant->id)->latest('id')->first();
        $this->assertSame(ReviewSyncStatus::FAILED, $run->status);
        $this->assertStringNotContainsString('pilot-password', (string) $run->error_message);

        $health = app(GreplioProductionReadinessService::class)->evaluate($tenant);
        $this->assertSame('ATTENTION', $health['dimensions']['CONNECTION']['status']);
        $this->assertStringContainsString('Google Business connection', $health['dimensions']['CONNECTION']['detail']);
    }

    public function test_duplicate_dispatch_is_suppressed_for_review_profile_and_seo_work(): void
    {
        Queue::fake();

        $tenant = $this->createTenant();
        $tenant->update(['go_live_state' => GreplioGoLiveState::LIVE]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJN1t_tDeuEmsRUsoyG83frY4',
            'cid' => null,
        ]);
        LocationMonitoringSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);
        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHour(),
            'finished_at' => now()->subMinutes(50),
        ]);
        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider' => 'dataforseo',
            'source_type' => 'business_updates',
            'status' => 'pending',
        ]);

        $counts = app(GreplioDailyMonitoringService::class)->dispatchDailyMonitoring(1380, (int) $tenant->id);

        $this->assertSame(0, $counts['review_jobs_dispatched'], 'A fresh review sync must suppress a duplicate review job.');
        $this->assertSame(0, $counts['profile_jobs_dispatched'], 'A fresh profile sync must suppress a duplicate profile job.');
        $this->assertSame(0, $counts['seo_snapshot_jobs_dispatched'], 'A pending SEO provider task must suppress a duplicate scan.');
        $this->assertSame(1, $counts['review_jobs_skipped_recent']);
        $this->assertSame(1, $counts['profile_jobs_skipped_recent']);

        Queue::assertNotPushed(DataForSeoReviewSyncJob::class);

        $this->assertSame(3600, (new GenerateLocationSeoSuggestionsJob((int) $tenant->id, (int) $location->id))->uniqueFor);
        $this->assertSame($tenant->id.':'.$location->id, (new GenerateLocationSeoSuggestionsJob((int) $tenant->id, (int) $location->id))->uniqueId());
    }

    public function test_weekly_brief_and_monthly_review_generation_is_idempotent(): void
    {
        $tenant = $this->createTenant();
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(45)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(50)->toDateTimeString(),
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->seedSyncCoverage($tenant, $location);

        Artisan::call('greplio:customer-success:run', ['--tenant' => $tenant->id, '--now' => now()->toDateTimeString()]);
        Artisan::call('greplio:customer-success:run', ['--tenant' => $tenant->id, '--now' => now()->toDateTimeString()]);
        Artisan::call('greplio:monthly-value-review:run', ['--tenant' => $tenant->id, '--now' => now()->toDateTimeString()]);
        Artisan::call('greplio:monthly-value-review:run', ['--tenant' => $tenant->id, '--now' => now()->toDateTimeString()]);

        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', 'customer_weekly')
            ->count());
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', 'monthly_value_review')
            ->count());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_twenty_five_location_fixture_stays_fast_and_isolated(): void
    {
        $tenant = $this->createTenant();
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(45)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(50)->toDateTimeString(),
        ]);

        $user = $this->adminUserFor($tenant);
        $started = microtime(true);

        for ($i = 1; $i <= 25; $i++) {
            $location = Location::factory()->create([
                'tenant_id' => $tenant->id,
                'name' => 'Scale Location '.$i,
                'status' => LocationStatus::ACTIVE,
            ]);
            $identity = ExternalLocationIdentity::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'provider_slug' => 'google',
                'place_id' => 'ChIJN1t_tDeuEmsRUsoyG83fr'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'cid' => null,
            ]);
            $this->seedSyncCoverage($tenant, $location);

            BusinessProfileSnapshot::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 4.5,
                'review_count' => 100 + $i,
                'synced_at' => now()->subHour(),
            ]);

            for ($r = 1; $r <= 3; $r++) {
                Review::factory()->create([
                    'tenant_id' => $tenant->id,
                    'location_id' => $location->id,
                ]);
            }

            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'publish_status' => 'draft',
            ]);
        }

        $fixtureDuration = microtime(true) - $started;

        $readinessStarted = microtime(true);
        $readiness = app(GreplioProductionReadinessService::class)->evaluate($tenant);
        $readinessDuration = microtime(true) - $readinessStarted;

        $this->assertSame(25, $readiness['locations_total']);
        $this->assertSame('PASS', $readiness['dimensions']['PROVIDER_READS']['status']);

        $this->setDashboardTenant($tenant, $user);

        $renderStarted = microtime(true);
        $this->actingAs($user)->get('/dashboard/'.$tenant->uuid)->assertOk();
        $this->actingAs($user)->get(CustomerSummary::getUrl([], true, 'dashboard', tenant: $tenant))->assertOk();
        $this->actingAs($user)->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->assertOk();
        $renderDuration = microtime(true) - $renderStarted;

        $successStarted = microtime(true);
        Artisan::call('greplio:customer-success:run', ['--tenant' => $tenant->id, '--now' => now()->toDateTimeString()]);
        Artisan::call('greplio:monthly-value-review:run', ['--tenant' => $tenant->id, '--now' => now()->toDateTimeString()]);
        $successDuration = microtime(true) - $successStarted;

        Http::assertNothingSent();

        $this->assertLessThan(60.0, $fixtureDuration, 'The 25-location fixture build must not be pathologically slow.');
        $this->assertLessThan(30.0, $readinessDuration, 'Readiness evaluation must not be pathologically slow.');
        $this->assertLessThan(60.0, $renderDuration, 'Portfolio page renders must not be pathologically slow.');
        $this->assertLessThan(60.0, $successDuration, 'Portfolio report composition must not be pathologically slow.');
    }

    public function test_real_and_demo_tenants_cannot_cross_read_reports(): void
    {
        $tenantA = $this->liveTenant();
        $userA = $this->adminUserFor($tenantA);
        $locationA = $this->activeLocation($tenantA, 'Tenant A Location');
        $this->seedSyncCoverage($tenantA, $locationA);

        $review = app(GreplioMonthlyValueReviewService::class)->generateForMonth(
            $tenantA,
            CarbonImmutable::parse('2026-08-15'),
            $userA,
            CarbonImmutable::now(),
        )['review'];

        $tenantB = $this->liveTenant();
        $userB = $this->adminUserFor($tenantB);
        $this->activeLocation($tenantB, 'Tenant B Location');

        $this->setDashboardTenant($tenantA, $userA);
        $this->actingAs($userA)
            ->get(MonthlyValueReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenantA))
            ->assertOk();

        $this->setDashboardTenant($tenantB, $userB);

        $denied = false;

        try {
            $response = $this->actingAs($userB)
                ->get(MonthlyValueReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenantB));
            $denied = $response->status() === 404;
        } catch (ModelNotFoundException|AuthenticationException) {
            $denied = true;
        }

        $this->assertTrue($denied, 'Cross-tenant report access must be denied.');

        $demoTenant = Tenant::factory()->create(['is_demo' => true]);
        $demoReadiness = app(GreplioProductionReadinessService::class)->evaluate($demoTenant);
        $this->assertSame(0, $demoReadiness['real_locations']);
        $this->assertFalse($demoReadiness['pilot_ready']);
    }

    public function test_readiness_command_does_not_consume_queue_or_provider_capacity(): void
    {
        Queue::fake();
        $tenant = $this->liveTenant();
        $location = $this->activeLocation($tenant, 'Quiet Location');
        $this->seedSyncCoverage($tenant, $location);

        $alertsBefore = GreplioAlert::query()->count();
        $subscriptionsBefore = Subscription::query()->count();

        Artisan::call('greplio:production-readiness', ['--tenant' => $tenant->uuid]);

        Queue::assertNothingPushed();
        $this->assertSame($alertsBefore, GreplioAlert::query()->count());
        $this->assertSame($subscriptionsBefore, Subscription::query()->count());
        Http::assertNothingSent();
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: ExternalLocationIdentity}
     */
    private function tenantWithGoogleIdentity(): array
    {
        $tenant = $this->liveTenant();
        $location = $this->activeLocation($tenant, 'Provider Test Location');
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJN1t_tDeuEmsRUsoyG83frY4',
            'cid' => null,
        ]);

        return [$tenant, $location, $identity];
    }

    private function liveTenant(): Tenant
    {
        $tenant = $this->createTenant();
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(40)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(45)->toDateTimeString(),
        ]);

        return $tenant;
    }

    private function activeLocation(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Testville',
            'state' => 'TX',
            'country' => 'US',
            'timezone' => 'UTC',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }

    private function seedSyncCoverage(Tenant $tenant, Location $location): void
    {
        LocationMonitoringSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHours(2),
            'finished_at' => now()->subHour(),
        ]);

        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'started_at' => now()->subHours(2),
            'finished_at' => now()->subHour(),
        ]);
    }

    private function adminUserFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function setDashboardTenant(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
