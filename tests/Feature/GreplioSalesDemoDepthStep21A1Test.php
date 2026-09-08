<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Exceptions\GreplioDemoWriteBlockedException;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Filament\Dashboard\Pages\SalesDemo;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessIssue;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Activation\GreplioActivationJourneyService;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\Demo\GreplioDemoBusinessService;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class GreplioSalesDemoDepthStep21A1Test extends FeatureTest
{
    public function test_demo_provisioning_persists_local_visibility_sample_state(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);

        $this->assertSame(8, LocationVisibilityTerm::query()->where('tenant_id', $demo->id)->count());
        $this->assertSame(19, LocationVisibilitySnapshot::query()->where('tenant_id', $demo->id)->count());
        $this->assertGreaterThan(100, LocationVisibilityResult::query()
            ->join('location_visibility_snapshots', 'location_visibility_snapshots.id', '=', 'location_visibility_results.snapshot_id')
            ->where('location_visibility_snapshots.tenant_id', $demo->id)
            ->count());

        $summary = app(LocalVisibilitySummaryService::class)->summary($demo, $user);

        $this->assertTrue($summary['measured']);
        $this->assertSame(8, count($summary['rows']));
        $this->assertNotEmpty($summary['competitors']);

        $states = collect($summary['manager']['decisions'] ?? [])->pluck('state')->all();
        $this->assertContains('needs_attention', $states);
        $this->assertContains('opportunity', $states);
        $this->assertContains('healthy', $states);

        $recommendations = collect($summary['manager']['decisions'] ?? [])->pluck('recommendation_type')->all();
        $this->assertContains('content_relevance_opportunity', $recommendations);
        $this->assertContains('profile_completeness_opportunity', $recommendations);
    }

    public function test_demo_local_visibility_route_is_not_empty(): void
    {
        $user = User::factory()->create();
        $demo = $this->provisionDemoFor($user);

        $this->setDashboardTenant($demo);

        $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $demo))
            ->assertOk()
            ->assertSee('Local Visibility');
    }

    public function test_demo_outcome_state_links_action_to_resolved_issue(): void
    {
        $user = User::factory()->create();
        $demo = $this->provisionDemoFor($user);

        $this->assertSame(2, BusinessIssue::query()->where('tenant_id', $demo->id)->count());
        $this->assertSame(2, ReputationTask::query()->where('tenant_id', $demo->id)->count());
        $this->assertSame(1, ReputationTask::query()
            ->where('tenant_id', $demo->id)
            ->whereNotNull('completed_at')
            ->count());

        $locationIds = Location::query()->where('tenant_id', $demo->id)->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        $outcomes = app(GreplioOutcomeIntelligenceService::class);
        $issues = $outcomes->issueStability($demo, $locationIds, '90d')['issues'];
        $actions = $outcomes->actionOutcomes($demo, $locationIds, '90d')['associations'];

        $this->assertNotEmpty($issues);
        $this->assertNotEmpty($actions);

        $resolved = collect($issues)->firstWhere('status', 'resolved');
        $this->assertNotNull($resolved);
        $this->assertSame('resolved_and_stable', $resolved['stability_class']);
        $this->assertGreaterThanOrEqual(30, $resolved['days_without_recurrence']);

        $chain = collect($actions)->firstWhere('location_id', $resolved['location_id']);
        $this->assertNotNull($chain);
        $this->assertSame('improving', $chain['outcome_state']);
        $this->assertSame('not_claimed', $chain['causality']);
        $this->assertSame(2, $chain['baseline_signal']);
        $this->assertSame(0, $chain['post_signal']);
    }

    public function test_demo_outcome_route_is_not_empty(): void
    {
        $user = User::factory()->create();
        $demo = $this->provisionDemoFor($user);

        $this->setDashboardTenant($demo);

        $this->get(GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $demo))
            ->assertOk()
            ->assertSee('Outcome history');

        $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $demo))
            ->assertOk()
            ->assertSee('Outcomes & learning');
    }

    public function test_demo_notification_history_is_in_app_only(): void
    {
        $user = User::factory()->create();
        $demo = $this->provisionDemoFor($user);

        $this->assertSame(3, GreplioAlert::query()->where('tenant_id', $demo->id)->count());
        $deliveries = AlertNotificationDelivery::query()->where('tenant_id', $demo->id)->get();
        $this->assertSame(3, $deliveries->count());
        $this->assertTrue($deliveries->every(fn (AlertNotificationDelivery $row): bool => $row->channel === AlertNotificationChannel::IN_APP));
        $this->assertTrue($deliveries->every(fn (AlertNotificationDelivery $row): bool => $row->status === 'sent'));

        $external = collect(AlertNotificationChannel::EXTERNAL_CHANNELS);
        $this->assertTrue($deliveries->every(fn (AlertNotificationDelivery $row): bool => ! $external->contains($row->channel)));

        $this->setDashboardTenant($demo);
        $this->get('/dashboard/'.$demo->uuid.'/alert-notification-deliveries')->assertOk();
        $this->get('/dashboard/'.$demo->uuid.'/greplio-alerts')->assertOk();
    }

    public function test_demo_reseed_is_idempotent_without_duplicates(): void
    {
        $user = User::factory()->create();
        $service = app(GreplioDemoBusinessService::class);
        $first = $service->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $first['tenant_id']);

        $tenantCount = Tenant::query()->count();
        $before = $this->demoCounts($demo);

        $second = $service->provisionForUser($user);

        $this->assertSame((int) $first['tenant_id'], (int) $second['tenant_id']);
        $this->assertSame($tenantCount, Tenant::query()->count());
        $this->assertSame($before, $this->demoCounts($demo));
        $this->assertSame(4, Location::query()->where('tenant_id', $demo->id)->count());
        $this->assertSame(1, LocationSeoSuggestion::query()->where('tenant_id', $demo->id)->count());
    }

    public function test_demo_depth_provisioning_leaves_real_tenant_unchanged(): void
    {
        $realTenant = $this->createTenant();
        $realLocation = Location::factory()->create(['tenant_id' => $realTenant->id]);
        Review::factory()->create(['tenant_id' => $realTenant->id, 'location_id' => $realLocation->id]);

        $realCounts = [
            'locations' => Location::query()->where('tenant_id', $realTenant->id)->count(),
            'reviews' => Review::query()->where('tenant_id', $realTenant->id)->count(),
            'terms' => LocationVisibilityTerm::query()->where('tenant_id', $realTenant->id)->count(),
            'issues' => BusinessIssue::query()->where('tenant_id', $realTenant->id)->count(),
            'tasks' => ReputationTask::query()->where('tenant_id', $realTenant->id)->count(),
        ];

        $user = User::factory()->create();
        app(GreplioDemoBusinessService::class)->provisionForUser($user);

        $this->assertSame($realCounts, [
            'locations' => Location::query()->where('tenant_id', $realTenant->id)->count(),
            'reviews' => Review::query()->where('tenant_id', $realTenant->id)->count(),
            'terms' => LocationVisibilityTerm::query()->where('tenant_id', $realTenant->id)->count(),
            'issues' => BusinessIssue::query()->where('tenant_id', $realTenant->id)->count(),
            'tasks' => ReputationTask::query()->where('tenant_id', $realTenant->id)->count(),
        ]);
        $this->assertFalse((bool) $realTenant->refresh()->is_demo);
    }

    public function test_demo_pages_and_reseed_make_zero_provider_or_ai_calls(): void
    {
        Http::fake();
        Bus::fake();
        Mail::fake();
        Notification::fake();

        $user = User::factory()->create();
        $demo = $this->provisionDemoFor($user);
        $this->setDashboardTenant($demo);

        $this->get(LocalVisibility::getUrl([], true, 'dashboard', tenant: $demo))->assertOk();
        $this->get(GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $demo))->assertOk();
        $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $demo))->assertOk();

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    public function test_demo_external_write_guards_still_block_publication(): void
    {
        $user = User::factory()->create();
        $demo = $this->provisionDemoFor($user);
        $post = LocationSeoSuggestion::query()->where('tenant_id', $demo->id)->firstOrFail();

        $this->expectException(GreplioDemoWriteBlockedException::class);
        app(BundleGooglePostPublisher::class)->publish($post);
    }

    public function test_demo_manager_brief_and_sales_cta_surface_real_activation_path(): void
    {
        $realTenant = $this->createTenant();
        $user = $this->createUser($realTenant);
        Location::factory()->create(['tenant_id' => $realTenant->id]);
        $demo = $this->provisionDemoFor($user);

        $brief = app(GreplioManagerBriefService::class)->briefFor($demo, $user);
        $this->assertSame('needs_attention', $brief['status']);
        $this->assertNotEmpty($brief['found']);
        $this->assertNotEmpty($brief['next_opportunity']);

        $journey = app(GreplioActivationJourneyService::class)->journeyFor($demo, $user);
        $this->assertSame('set_up_real_business', $journey['primary_cta']['key']);
        $this->assertSame(Dashboard::getUrl([], true, 'dashboard', tenant: $realTenant), $journey['primary_cta']['url']);

        $this->setDashboardTenant($realTenant);
        $page = new SalesDemo;
        $state = $page->demoState();
        $this->assertTrue($state['provisioned']);
        $this->assertCount(8, $state['path']);
    }

    private function provisionDemoFor(User $user): Tenant
    {
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);

        return Tenant::query()->findOrFail((int) $result['tenant_id']);
    }

    /**
     * @return array<string, int>
     */
    private function demoCounts(Tenant $demo): array
    {
        return [
            'locations' => Location::query()->where('tenant_id', $demo->id)->count(),
            'reviews' => Review::query()->where('tenant_id', $demo->id)->count(),
            'terms' => LocationVisibilityTerm::query()->where('tenant_id', $demo->id)->count(),
            'snapshots' => LocationVisibilitySnapshot::query()->where('tenant_id', $demo->id)->count(),
            'results' => LocationVisibilityResult::query()
                ->join('location_visibility_snapshots', 'location_visibility_snapshots.id', '=', 'location_visibility_results.snapshot_id')
                ->where('location_visibility_snapshots.tenant_id', $demo->id)
                ->count(),
            'issues' => BusinessIssue::query()->where('tenant_id', $demo->id)->count(),
            'tasks' => ReputationTask::query()->where('tenant_id', $demo->id)->count(),
            'alerts' => GreplioAlert::query()->where('tenant_id', $demo->id)->count(),
            'deliveries' => AlertNotificationDelivery::query()->where('tenant_id', $demo->id)->count(),
            'posts' => LocationSeoSuggestion::query()->where('tenant_id', $demo->id)->count(),
        ];
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        $user = auth()->user();
        if ($user === null) {
            $user = $tenant->users()->firstOrFail();
            $this->actingAs($user);
        }
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
