<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertSeverity;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Widgets\GreplioManagerWidget;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class GreplioManagerStep1Test extends FeatureTest
{
    public function test_manager_outcomes_render_on_the_executive_dashboard(): void
    {
        $tenant = $this->markTenantLive($this->createTenant());
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->connectVerifiedGoogleDestination($location);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'created_at' => now()->subDay(),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        $this->get(Dashboard::getUrl(tenant: $tenant))
            ->assertOk()
            ->assertSee('data-greplio-status-hero', false)
            ->assertSee('data-greplio-work', false);

        // Step 24A: the manager briefing remains a real surface, but the home
        // dashboard composes its outcomes into one hierarchy instead of
        // rendering a second parallel summary.
        Livewire::test(GreplioManagerWidget::class)
            ->assertSee('What I found')
            ->assertSee('What Greplio handled');
    }

    public function test_briefing_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $this->riskyReviewAt($tenantA);
        $this->riskyReviewAt($tenantB, 'Foreign Warehouse');
        $userA = $this->adminFor($tenantA);

        $brief = $this->briefingFor($tenantA, $userA);

        $this->assertSame(1, $brief['metrics']['risky_reviews_open_high_critical']);
        $this->assertSame(1, $brief['metrics']['locations_total']);
        $this->assertStringNotContainsString('Foreign Warehouse', $this->plainText($brief));
    }

    public function test_briefing_respects_user_location_scoping_and_never_leaks(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Alpha Cafe']);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Secret Warehouse']);
        $this->riskyReviewAt($tenant, 'Alpha Cafe', $locationA);
        $this->riskyReviewAt($tenant, 'Secret Warehouse', $locationB);
        $manager = $this->managerFor($tenant, $locationA);

        $brief = $this->briefingFor($tenant, $manager);

        $this->assertSame([$locationA->id], collect($brief['locations'])->pluck('id')->all());
        $this->assertSame(1, $brief['metrics']['locations_total']);
        $this->assertSame(1, $brief['metrics']['risky_reviews_open_high_critical']);
        $text = $this->plainText($brief);
        $this->assertStringContainsString('Alpha Cafe', $text);
        $this->assertStringNotContainsString('Secret Warehouse', $text);
    }

    public function test_real_metric_aggregation(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->adminFor($tenant);

        $review = Review::factory()->create([
            'location_id' => $location->id,
            'created_at' => now()->subDay(),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        LocationSeoSuggestion::factory()->create([
            'location_id' => $location->id,
            'publish_status' => 'ready',
        ]);

        $metrics = $this->briefingFor($tenant, $user)['metrics'];

        $this->assertSame(1, $metrics['reviews_monitored_7d']);
        $this->assertSame(1, $metrics['reviews_need_action']);
        $this->assertSame(1, $metrics['risky_reviews_open_high_critical']);
        $this->assertSame(1, $metrics['replies_prepared_30d']);
        $this->assertSame(1, $metrics['replies_ready_for_review']);
        $this->assertSame(1, $metrics['google_posts_draft_ready']);
        $this->assertSame(0, $metrics['google_posts_published_30d']);
    }

    public function test_no_fake_competitor_or_ranking_data(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->riskyReviewAt($tenant, 'Downtown', $location);

        $text = strtolower($this->plainText($this->briefingFor($tenant, $user)));

        foreach (['competitor', 'ranking', 'rank #', 'share of voice', 'visibility history'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text);
        }
    }

    public function test_highest_priority_issue_is_selected_first(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->adminFor($tenant);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);
        LocationSeoSuggestion::factory()->create([
            'location_id' => $location->id,
            'publish_status' => 'ready',
        ]);

        $needsYou = $this->briefingFor($tenant, $user)['needs_you'];

        $this->assertSame('reviews_decision', $needsYou[0]['key']);
        $this->assertSame('danger', $needsYou[0]['tone']);
    }

    public function test_needs_you_is_capped_at_five_items(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->adminFor($tenant);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);
        LocationSeoSuggestion::factory()->create([
            'location_id' => $location->id,
            'publish_status' => 'ready',
        ]);
        LocationSeoSnapshot::factory()->create([
            'location_id' => $location->id,
            'posts_count' => 3,
            'latest_post_at' => now()->subDays(2),
            'missing_profile_fields' => ['website'],
            'profile_completeness_score' => 60,
            'synced_at' => now(),
        ]);
        ReputationTask::factory()->create([
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN,
            'metadata' => ['priority' => 'critical'],
        ]);
        GreplioAlert::factory()->forLocation($location)->create([
            'severity' => GreplioAlertSeverity::CRITICAL,
            'status' => 'pending',
        ]);

        $needsYou = $this->briefingFor($tenant, $user)['needs_you'];

        $this->assertLessThanOrEqual(GreplioManagerBriefService::MAX_NEEDS_YOU_ITEMS, count($needsYou));
        $this->assertNotContains('staff_tasks', array_column($needsYou, 'key'));
    }

    public function test_links_point_to_existing_greplio_workflows(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $widget = new GreplioManagerWidget;

        $expected = [
            'reviews' => '/reviews',
            'risk_alerts' => '/review-risk-alerts',
            'reportable' => '/review-reportability-analyses',
            'google_posts' => '/google-posts',
            'suggestions' => '/location-seo-suggestions',
            'profile_health' => '/google-profile-health',
            'staff_tasks' => '/reputation-tasks',
            'add_location' => '/locations/add-from-google',
        ];

        foreach ($expected as $key => $segment) {
            $this->assertNotNull($widget->linkUrl($key, $tenant));
            $this->assertStringContainsString($segment, $widget->linkUrl($key, $tenant));
        }

        $this->assertNull($widget->linkUrl('unknown_key', $tenant));
    }

    public function test_no_provider_or_openai_calls_during_dashboard_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->riskyReviewAt($tenant, 'Downtown', $location);

        $this->get(Dashboard::getUrl(tenant: $tenant));

        Http::assertNothingSent();
    }

    public function test_healthy_state_when_no_meaningful_issue_exists(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->adminFor($tenant);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'synced_at' => now(),
        ]);
        LocationSeoSnapshot::factory()->create([
            'location_id' => $location->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(2),
            'total_photos' => 10,
            'missing_profile_fields' => [],
            'profile_completeness_score' => 90,
            'synced_at' => now(),
        ]);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame(GreplioManagerBriefService::STATUS_HEALTHY, $brief['status']);
        $this->assertSame('All 1 locations are healthy', $brief['summary_line']);
        $this->assertSame([], $brief['needs_you']);
        $this->assertSame(1, $brief['metrics']['locations_healthy']);
    }

    public function test_routine_prepared_replies_do_not_flood_dashboard_needs_you(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->adminFor($tenant);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subDays(2),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertNotSame(GreplioManagerBriefService::STATUS_ACTION_REQUIRED, $brief['status']);
        $this->assertNotContains('replies_ready', array_column($brief['needs_you'], 'key'));
        $this->assertNotContains('reviews_decision', array_column($brief['needs_you'], 'key'));
    }

    public function test_handled_terminology_reflects_actual_state(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->adminFor($tenant);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'created_at' => now()->subDay(),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        $brief = $this->briefingFor($tenant, $user);
        $labels = array_column($brief['handled'], 'label');

        $this->assertContains('replies prepared', $labels);
        $this->assertNotContains('Google posts published', $labels);
        $this->assertSame(0, $brief['metrics']['google_posts_published_30d']);
    }

    public function test_empty_data_tenant_gets_safe_onboarding_message(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame(GreplioManagerBriefService::STATUS_ONBOARDING, $brief['status']);
        $this->assertTrue($brief['empty']);
        $this->assertStringContainsString('ready', strtolower($brief['summary_line']));
        $this->assertSame('add_location', $brief['needs_you'][0]['link']);
        $this->assertSame([], $brief['handled']);
        $this->assertSame(0, $brief['metrics']['locations_total']);
    }

    public function test_dashboard_render_shows_the_calm_healthy_state(): void
    {
        $tenant = $this->markTenantLive($this->createTenant());
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->connectVerifiedGoogleDestination($location);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'synced_at' => now(),
        ]);
        LocationSeoSnapshot::factory()->create([
            'location_id' => $location->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(2),
            'total_photos' => 10,
            'missing_profile_fields' => [],
            'profile_completeness_score' => 90,
            'synced_at' => now(),
        ]);

        $this->get(Dashboard::getUrl(tenant: $tenant))
            ->assertOk()
            ->assertSee('data-status="monitoring_normally"', false)
            ->assertSee('Everything important is under control');
    }

    private function riskyReviewAt(Tenant $tenant, ?string $name = null, ?Location $location = null): void
    {
        $location ??= Location::factory()->create(['tenant_id' => $tenant->id, 'name' => $name ?? 'Downtown']);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function managerFor(Tenant $tenant, Location $location): User
    {
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_tasks' => true,
        ]);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function briefingFor(Tenant $tenant, User $user): array
    {
        return app(GreplioManagerBriefService::class)->briefFor($tenant, $user);
    }

    /**
     * @param  array<string, mixed>  $brief
     */
    private function plainText(array $brief): string
    {
        $parts = [$brief['summary_line'] ?? ''];

        foreach (($brief['found'] ?? []) as $item) {
            $parts[] = $item['text'] ?? '';
        }

        foreach (($brief['handled'] ?? []) as $item) {
            $parts[] = implode(' ', $item);
        }

        foreach (($brief['needs_you'] ?? []) as $item) {
            $parts[] = implode(' ', $item);
        }

        $opportunity = $brief['next_opportunity'] ?? null;
        if ($opportunity !== null) {
            $parts[] = implode(' ', $opportunity);
        }

        return implode(' ', $parts);
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
