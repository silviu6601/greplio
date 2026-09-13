<?php

namespace Tests\Feature;

use App\Constants\GreplioGoLiveState;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Models\AlertNotificationPreference;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSocialDestination;
use App\Models\ReviewSyncRun;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Operations\GreplioProductionReadinessService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class GreplioProductionReadinessStep24ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    public function test_readiness_command_is_read_only_and_reports_every_dimension(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location);

        $subscriptions = Subscription::query()->count();

        $this->artisan('greplio:production-readiness', ['--tenant' => $tenant->uuid])
            ->expectsOutputToContain('PILOT_READY')
            ->expectsOutputToContain('CONNECTION')
            ->expectsOutputToContain('PROVIDER_READS')
            ->expectsOutputToContain('EXTERNAL_WRITE_SAFETY')
            ->assertExitCode(0);

        $this->assertSame($subscriptions, Subscription::query()->count());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_healthy_connection_and_fresh_reads_are_pilot_ready(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location);

        $report = $this->evaluate($tenant);

        $this->assertSame('PASS', $report['dimensions']['CONNECTION']['status']);
        $this->assertSame('PASS', $report['dimensions']['PROVIDER_READS']['status']);
        $this->assertSame('PASS', $report['dimensions']['EXTERNAL_WRITE_SAFETY']['status']);
        $this->assertTrue($report['pilot_ready'], 'Expected a fully healthy tenant to be pilot ready.');
        $this->assertSame([], $report['blockers']);
    }

    public function test_expired_google_connection_blocks_readiness(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location);

        SocialConnection::query()
            ->where('tenant_id', $tenant->id)
            ->update(['status' => SocialConnectionStatus::NEEDS_ATTENTION]);

        $report = $this->evaluate($tenant);

        $this->assertSame('BLOCKED', $report['dimensions']['CONNECTION']['status']);
        $this->assertFalse($report['pilot_ready']);
        $this->assertNotEmpty($report['blockers']);
    }

    public function test_stale_provider_data_reports_attention_not_a_false_pass(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location, fresh: false);

        $report = $this->evaluate($tenant);

        $this->assertSame('ATTENTION', $report['dimensions']['PROVIDER_READS']['status']);
        $this->assertFalse($report['pilot_ready']);
    }

    public function test_tenant_without_a_real_location_is_blocked_and_demo_names_are_not_real_evidence(): void
    {
        $tenant = $this->createTenant();
        $tenant->update(['go_live_state' => GreplioGoLiveState::LIVE]);

        $demoLocation = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Sample Business (Demo)',
            'status' => LocationStatus::ACTIVE,
        ]);
        $this->seedReadinessBaseline($tenant, $demoLocation);

        $report = $this->evaluate($tenant);

        $this->assertSame(0, $report['real_locations']);
        $this->assertSame(1, $report['sample_locations']);
        $this->assertSame('BLOCKED', $report['dimensions']['CONNECTION']['status']);
        $this->assertFalse($report['pilot_ready']);

        $demoTenant = Tenant::factory()->create(['is_demo' => true]);
        $demoTenantLocation = Location::factory()->create([
            'tenant_id' => $demoTenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $demoReport = $this->evaluate($demoTenant, $demoTenantLocation);
        $this->assertSame(0, $demoReport['real_locations']);
        $this->assertSame(1, $demoReport['sample_locations']);
    }

    public function test_queue_failure_visibility_marks_background_jobs_attention(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location);

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'redis',
            'queue' => 'seo',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\Greplio\\GenerateLocationSeoSuggestionsJob',
                'data' => ['command' => 'O:50:"App\\\\Jobs\\\\Greplio\\\\GenerateLocationSeoSuggestionsJob":4:{s:8:"tenantId";i:'.$tenant->id.';s:10:"locationId";i:'.$location->id.';}'],
            ]),
            'exception' => 'Synthetic failure for Step 24A visibility test.',
            'failed_at' => now()->subHour(),
        ]);

        $report = $this->evaluate($tenant);

        $this->assertSame('ATTENTION', $report['dimensions']['BACKGROUND_JOBS']['status']);
    }

    public function test_scheduler_contains_customer_success_and_monthly_review_with_no_duplicates(): void
    {
        $artisan = Artisan::call('schedule:list');
        $output = Artisan::output();

        $this->assertSame(0, $artisan);
        $this->assertStringContainsString('greplio:customer-success:run --all-tenants', $output);
        $this->assertStringContainsString('greplio:monthly-value-review:run --all-tenants', $output);
        $this->assertStringContainsString('greplio:monitor-daily', $output);
        $this->assertStringContainsString('greplio:advanced-monitoring-watchdog', $output);

        $audit = app(GreplioProductionReadinessService::class)->schedulerAudit();

        $this->assertSame([], $audit['duplicate_registrations'], 'No scheduler command may be registered twice.');
        $this->assertSame([], $audit['commands_without_overlap_lock'], 'Every scheduled command must carry an overlap lock.');

        $registered = collect(app(Schedule::class)->events())
            ->map(fn ($event): string => (string) ($event->command ?? ''))
            ->filter()
            ->values();

        $this->assertSame(1, $registered->filter(fn (string $command): bool => str_contains($command, 'greplio:monitor-daily'))->count());
        $this->assertSame(1, $registered->filter(fn (string $command): bool => str_contains($command, 'greplio:send-overdue-task-reminders'))->count());
    }

    public function test_operational_health_integration_keeps_greplio_and_business_health_separate(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location);

        $report = $this->evaluate($tenant);

        $this->assertArrayHasKey('operational', $report['operational_health']);
        $this->assertTrue($report['operational_health']['business_health']['separate']);
        $this->assertNotEmpty(collect($report['operational_health']['operational'])->firstWhere('type', 'google_connection'));
    }

    public function test_readiness_never_writes_saasykit_billing_state(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location);

        $counts = [
            'subscriptions' => Subscription::query()->count(),
            'orders' => DB::table('orders')->count(),
            'transactions' => DB::table('transactions')->count(),
            'invoices' => DB::table('invoices')->count(),
        ];

        app(GreplioProductionReadinessService::class)->evaluate($tenant);

        $this->assertSame($counts['subscriptions'], Subscription::query()->count());
        $this->assertSame($counts['orders'], DB::table('orders')->count());
        $this->assertSame($counts['transactions'], DB::table('transactions')->count());
        $this->assertSame($counts['invoices'], DB::table('invoices')->count());
        $this->assertSame(GreplioGoLiveState::LIVE, $tenant->fresh()->go_live_state);
    }

    public function test_page_render_makes_zero_provider_and_ai_calls(): void
    {
        [$tenant, $location] = $this->liveTenantWithLocation(connected: true);
        $this->seedReadinessBaseline($tenant, $location);

        $user = $this->adminUserFor($tenant);
        $this->setDashboardTenant($tenant, $user);

        $this->actingAs($user)
            ->get(CustomerSummary::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertOk();

        $this->actingAs($user)
            ->get('/dashboard/'.$tenant->uuid)
            ->assertOk();

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluate(Tenant $tenant): array
    {
        return app(GreplioProductionReadinessService::class)->evaluate($tenant, CarbonImmutable::now());
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function liveTenantWithLocation(bool $connected, bool $fresh = true): array
    {
        $tenant = $this->createTenant();
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(20)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(25)->toDateTimeString(),
        ]);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Real Pilot Location '.Str::random(4),
            'status' => LocationStatus::ACTIVE,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJN1t_tDeuEmsRUsoyG83frY4',
            'cid' => null,
            'last_verified_at' => now(),
        ]);

        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'finished_at' => $fresh ? now()->subHour() : now()->subDays(5),
        ]);

        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'finished_at' => $fresh ? now()->subHour() : now()->subDays(5),
        ]);

        if ($connected) {
            $this->verifiedGoogleDestination($location);
        }

        return [$tenant, $location];
    }

    private function seedReadinessBaseline(Tenant $tenant, Location $location, bool $fresh = true): void
    {
        if (! $fresh) {
            ReviewSyncRun::query()->where('tenant_id', $tenant->id)->update(['finished_at' => now()->subDays(5)]);
            BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->update(['finished_at' => now()->subDays(5)]);
        }

        AlertNotificationPreference::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => null,
            'preference_scope_key' => 'tenant',
            'channel' => 'in_app',
            'alert_type' => 'new_review_detected',
            'enabled' => true,
        ]);

        WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'customer_weekly',
            'period_start' => now()->startOfWeek()->toDateString(),
            'period_end' => now()->endOfWeek()->toDateString(),
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Step 24A readiness baseline brief.',
            'metrics' => [],
            'recommended_actions' => [],
            'location_ids' => [$location->id],
            'facts' => [],
            'generated_at' => now(),
            'status' => 'current',
            'ai_used' => false,
        ]);

        WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'monthly_value_review',
            'period_start' => now()->startOfMonth()->subMonth()->toDateString(),
            'period_end' => now()->startOfMonth()->subDay()->toDateString(),
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Step 24A readiness baseline monthly review.',
            'metrics' => [],
            'recommended_actions' => [],
            'location_ids' => [$location->id],
            'facts' => [],
            'generated_at' => now(),
            'status' => 'current',
            'ai_used' => false,
        ]);
    }

    private function verifiedGoogleDestination(Location $location): void
    {
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
        ]);
        $channelId = 'channel_'.Str::uuid();
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'status' => SocialConnectionStatus::CONNECTED,
            'selected_channel_id' => $channelId,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
        ]);
        LocationSocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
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
