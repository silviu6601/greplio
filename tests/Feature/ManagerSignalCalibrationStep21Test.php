<?php

namespace Tests\Feature;

use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\ReviewManagerBriefService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

class ManagerSignalCalibrationStep21Test extends FeatureTest
{
    public function test_alert_rows_are_never_called_reviews(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);

        // Same underlying review, three separate internal alert rows.
        foreach (['high', 'high', 'critical'] as $severity) {
            ReviewRiskAlert::factory()->create([
                'review_id' => $review->id,
                'severity' => $severity,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]);
        }

        $metrics = $this->dashboardBriefing($tenant, $user)['metrics'];

        $this->assertSame(3, $metrics['risky_alert_rows_open']);
        $this->assertSame(1, $metrics['risky_reviews_open']);
        $this->assertSame(1, $metrics['risky_reviews_open_high_critical']);
        $this->assertSame(1, $metrics['reviews_needing_human_decision']);
    }

    public function test_duplicate_alert_rows_do_not_multiply_needs_you_count(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);

        foreach (['critical', 'high', 'medium'] as $severity) {
            ReviewRiskAlert::factory()->create([
                'review_id' => $review->id,
                'severity' => $severity,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]);
        }

        $needsYou = $this->dashboardBriefing($tenant, $user)['needs_you'];
        $reviewItem = collect($needsYou)->firstWhere('key', 'reviews_decision');

        $this->assertNotNull($reviewItem);
        $this->assertSame(1, $reviewItem['count']);
        $this->assertSame(1, collect($needsYou)->where('link', 'reviews')->count());
    }

    public function test_routine_prepared_replies_do_not_appear_in_dashboard_needs_you(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subDays(2),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        $brief = $this->dashboardBriefing($tenant, $user);

        $this->assertNotContains('replies_ready', array_column($brief['needs_you'], 'key'));
        $this->assertNotContains('reviews_decision', array_column($brief['needs_you'], 'key'));
        $this->assertNotSame(GreplioManagerBriefService::STATUS_ACTION_REQUIRED, $brief['status']);
    }

    public function test_sensitive_unanswered_review_appears_in_needs_you(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $dashboard = $this->dashboardBriefing($tenant, $user);
        $reviewManager = $this->reviewManagerBriefing($tenant, $user);

        $this->assertContains('reviews_decision', array_column($dashboard['needs_you'], 'key'));
        $this->assertContains('risky_reviews', array_column($reviewManager['needs_you'], 'key'));
        $this->assertSame(GreplioManagerBriefService::STATUS_ACTION_REQUIRED, $dashboard['status']);
        $this->assertSame(ReviewManagerBriefService::STATUS_ACTION_REQUIRED, $reviewManager['status']);
    }

    public function test_reportability_human_decision_appears(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
        ]);

        $reviewManager = $this->reviewManagerBriefing($tenant, $user);

        $this->assertSame(1, $reviewManager['metrics']['reportability_needs_human']);
        $this->assertContains('reportability', array_column($reviewManager['needs_you'], 'key'));
        $this->assertSame(1, $this->dashboardBriefing($tenant, $user)['metrics']['reviews_needing_human_decision']);
    }

    public function test_historical_unanswered_review_does_not_outrank_current_critical_review(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        // Ancient unanswered review with no risk signal (pure historical backlog).
        Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subDays(1600),
        ]);

        // Current critical unanswered review.
        $current = Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subDays(1),
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $current->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $found = $this->reviewManagerBriefing($tenant, $user)['found'];

        $this->assertSame('risky_reviews', $found[0]['key']);
        $this->assertNotContains('old_unanswered', array_column($this->reviewManagerBriefing($tenant, $user)['needs_you'], 'key'));
        $this->assertSame(1, $this->reviewManagerBriefing($tenant, $user)['metrics']['risky_reviews_needing_decision']);
    }

    public function test_old_critical_unresolved_review_can_still_surface(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $old = Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subDays(400),
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $old->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $metrics = $this->reviewManagerBriefing($tenant, $user)['metrics'];

        $this->assertSame(1, $metrics['risky_reviews_needing_decision']);
        $this->assertSame(1, $metrics['reviews_needing_human_decision']);
    }

    public function test_user_location_scoping_limits_decisions(): void
    {
        $tenant = $this->createTenant();
        $manager = $this->managerFor($tenant, Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Visible']));
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hidden']);
        $hiddenReview = Review::factory()->create(['location_id' => $hidden->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $hiddenReview->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $brief = $this->dashboardBriefing($tenant, $manager);

        $this->assertSame(0, $brief['metrics']['reviews_needing_human_decision']);
        $this->assertStringNotContainsString('Hidden', json_encode($brief['locations'], JSON_UNESCAPED_UNICODE));
    }

    public function test_tenant_scoping_limits_decisions(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->adminFor($tenantA);

        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);
        $reviewB = Review::factory()->create(['location_id' => $locationB->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $reviewB->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $brief = $this->dashboardBriefing($tenantA, $user);

        $this->assertSame(0, $brief['metrics']['reviews_needing_human_decision']);
        $this->assertSame(0, $brief['metrics']['risky_alert_rows_open']);
    }

    public function test_no_duplicate_underlying_issue_across_manager_sections(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        $dashboard = $this->dashboardBriefing($tenant, $user);
        $reviewManager = $this->reviewManagerBriefing($tenant, $user);

        // Dashboard: one review-level decision item only (no risk + policy +
        // replies items for the same review).
        $this->assertSame(1, collect($dashboard['needs_you'])->whereIn('key', ['reviews_decision', 'risky_reviews', 'reportability', 'replies_ready'])->count());
        $this->assertSame(1, $dashboard['needs_you'][0]['count']);

        // Review manager: the same review may carry two genuinely different
        // decisions (reply vs policy), but never a routine-replies item.
        $keys = array_column($reviewManager['needs_you'], 'key');
        $this->assertContains('risky_reviews', $keys);
        $this->assertContains('reportability', $keys);
        $this->assertNotContains('replies_ready', $keys);
        $this->assertNotContains('unanswered', $keys);
    }

    public function test_answered_review_with_critical_alert_is_not_action_required(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $answered = Review::factory()->create([
            'location_id' => $location->id,
            'is_answered' => true,
            'has_owner_answer' => true,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $answered->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $dashboard = $this->dashboardBriefing($tenant, $user);
        $reviewManager = $this->reviewManagerBriefing($tenant, $user);

        $this->assertNotSame(GreplioManagerBriefService::STATUS_ACTION_REQUIRED, $dashboard['status']);
        $this->assertNotSame(ReviewManagerBriefService::STATUS_ACTION_REQUIRED, $reviewManager['status']);
        $this->assertNotContains('reviews_decision', array_column($dashboard['needs_you'], 'key'));
        $this->assertNotContains('risky_reviews', array_column($reviewManager['needs_you'], 'key'));
    }

    public function test_dashboard_and_reviews_render_without_openai_or_provider_calls(): void
    {
        Http::fake();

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
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->get(Dashboard::getUrl(tenant: $tenant))
            ->assertOk()
            ->assertSee('data-greplio-status-hero', false)
            ->assertSee('data-greplio-work', false);

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Needs attention')
            ->assertSee('AI Suggested Reply')
            ->assertDontSee('Greplio Review Manager');

        Http::assertNothingSent();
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
    private function dashboardBriefing(Tenant $tenant, User $user): array
    {
        return app(GreplioManagerBriefService::class)->briefFor($tenant, $user);
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewManagerBriefing(Tenant $tenant, User $user): array
    {
        return app(ReviewManagerBriefService::class)->briefFor($tenant, $user);
    }

    private function actingAsDashboardUser(User $user, Tenant $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
