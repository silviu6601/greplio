<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Widgets\ReviewManagerWidget;
use App\Models\BrandVoiceSetting;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewManagerBriefService;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class ReviewManagerStep2Test extends FeatureTest
{
    /**
     * Step 25C.1 — the Reviews page opens on the work queue instead of a
     * portfolio summary. The manager brief is still produced for the
     * Dashboard/risk surfaces; it is no longer rendered above this table.
     */
    public function test_review_manager_block_is_not_rendered_above_reviews_table(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => 'critical',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertSee('Needs attention')
            ->assertSee('Reply ready')
            ->assertDontSee('Greplio Review Manager')
            ->assertDontSee('AI Google Reputation & Growth Manager')
            ->assertDontSee('What I found')
            ->assertDontSee('What Greplio prepared')
            ->assertDontSee('What happens next');

        $this->assertNotSame([], $this->briefingFor($tenant, $user)['needs_you']);

        Http::assertNothingSent();
    }

    public function test_existing_review_table_remains_intact(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Downtown Office']);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewer_name' => 'Visible Customer',
            'review_text' => 'Great experience overall.',
            'rating' => 5,
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        Livewire::test(ListReviews::class)
            ->assertTableColumnVisible('location.name')
            ->assertTableColumnVisible('rating')
            ->assertTableColumnVisible('review_text')
            ->assertTableColumnVisible('suggested_reply')
            ->assertTableColumnVisible('reviewed_at')
            ->assertSee('Needs attention')
            ->assertSee('Reply ready')
            ->assertSee('Published')
            ->assertSee('All')
            ->assertSee('Great experience overall.')
            ->assertSee('More actions');
    }

    public function test_reply_status_remains_hidden_by_default(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        Livewire::test(ListReviews::class)
            ->assertDontSee('>Reply Status<');

        $this->assertStringContainsString(
            '->toggleable(isToggledHiddenByDefault: true)',
            file_get_contents(app_path('Filament/Dashboard/Resources/Reviews/ReviewResource.php')),
        );
    }

    public function test_slide_over_detail_workflow_remains_available(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('readAndReply', $review);
    }

    public function test_briefing_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $this->riskyReviewAt($tenantA);
        $this->riskyReviewAt($tenantB, 'Foreign Warehouse');
        $userA = $this->adminFor($tenantA);

        $brief = $this->briefingFor($tenantA, $userA);

        $this->assertSame(1, $brief['metrics']['open_risk_high_critical']);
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
        $this->assertSame(1, $brief['metrics']['open_risk_high_critical']);
        $text = $this->plainText($brief);
        $this->assertStringContainsString('Alpha Cafe', $text);
        $this->assertStringNotContainsString('Secret Warehouse', $text);
    }

    public function test_highest_priority_risk_is_surfaced_first(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => ReviewRiskSeverity::CRITICAL,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame('risky_reviews', $brief['needs_you'][0]['key']);
        $this->assertSame('danger', $brief['needs_you'][0]['tone']);
        $this->assertSame('action_required', $brief['status']);
    }

    public function test_needs_you_is_capped_at_five_items(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 2; $i++) {
            $review = Review::factory()->create([
                'location_id' => $location->id,
                'reviewed_at' => now()->subDays($i + 1),
            ]);
            ReviewRiskAlert::factory()->create([
                'review_id' => $review->id,
                'severity' => ReviewRiskSeverity::HIGH,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]);
            ReviewReportabilityAnalysis::factory()->create([
                'review_id' => $review->id,
                'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ]);
            ReviewReplyDraft::factory()->create(['review_id' => $review->id]);
        }

        Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subDays(60),
        ]);

        $needsYou = $this->briefingFor($tenant, $user)['needs_you'];

        $this->assertLessThanOrEqual(ReviewManagerBriefService::MAX_NEEDS_YOU_ITEMS, count($needsYou));
    }

    public function test_links_point_to_existing_review_workflows(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $widget = new ReviewManagerWidget;

        $expected = [
            'reviews' => '/reviews',
            'risk_alerts' => '/review-risk-alerts',
            'reportable' => '/review-reportability-analyses',
        ];

        foreach ($expected as $key => $segment) {
            $this->assertNotNull($widget->linkUrl($key, $tenant));
            $this->assertStringContainsString($segment, $widget->linkUrl($key, $tenant));
        }

        $this->assertNull($widget->linkUrl('unknown_key', $tenant));
    }

    public function test_manager_uses_stored_data(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewed_at' => now()->subDay(),
        ]);
        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => ReviewRiskSeverity::CRITICAL,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $metrics = $this->briefingFor($tenant, $user)['metrics'];

        $this->assertSame(1, $metrics['reviews_total']);
        $this->assertSame(1, $metrics['reviews_last_7d']);
        $this->assertSame(1, $metrics['unanswered_total']);
        $this->assertSame(1, $metrics['open_risk_high_critical']);
        $this->assertSame(1, $metrics['replies_ready_for_review']);
    }

    public function test_no_openai_or_provider_calls_during_reviews_page_render(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->riskyReviewAt($tenant, 'Downtown', $location);

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant));

        Http::assertNothingSent();
    }

    public function test_prepared_count_reflects_actual_drafts(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $reviewA = Review::factory()->create(['location_id' => $location->id]);
        $reviewB = Review::factory()->create(['location_id' => $location->id]);
        ReviewReplyDraft::factory()->create(['review_id' => $reviewA->id, 'created_at' => now()->subDay()]);
        ReviewReplyDraft::factory()->create(['review_id' => $reviewB->id, 'created_at' => now()->subDay()]);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame(2, $brief['metrics']['replies_prepared_30d']);
        $preparedLabels = array_column($brief['prepared'], 'label');
        $this->assertContains('suggested replies prepared', $preparedLabels);
        $prepared = collect($brief['prepared'])->firstWhere('label', 'suggested replies prepared');
        $this->assertSame(2, $prepared['value']);
    }

    public function test_answered_reviews_are_excluded_from_unanswered(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        Review::factory()->create([
            'location_id' => $location->id,
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thank you!',
        ]);
        Review::factory()->create([
            'location_id' => $location->id,
            'is_answered' => true,
        ]);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame(0, $brief['metrics']['unanswered_total']);
        $this->assertSame(2, $brief['metrics']['published_owner_replies']);
    }

    public function test_owner_replied_review_is_not_drafted_again(): void
    {
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'has_owner_answer' => true,
            'owner_answer' => 'Already replied.',
        ]);

        $draft = app(ReviewReplyDraftService::class)->createDraftForImportedReview($review, 'dataforseo');

        $this->assertNull($draft);
        $this->assertSame(0, ReviewReplyDraft::query()->where('review_id', $review->id)->count());
        Http::assertNothingSent();
    }

    public function test_automatic_draft_preparation_is_idempotent_and_never_duplicates(): void
    {
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id]);
        $service = app(ReviewReplyDraftService::class);

        $first = $service->createDraftForImportedReview($review, 'dataforseo');
        $second = $service->createDraftForImportedReview($review->refresh(), 'dataforseo');

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ReviewReplyDraft::query()->where('review_id', $review->id)->count());
        Http::assertNothingSent();
    }

    public function test_risk_gates_are_preserved_during_automatic_preparation(): void
    {
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id, 'rating' => 1]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'risk_level' => 'critical',
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => ReviewRiskSeverity::CRITICAL,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createDraftForImportedReview($review->refresh(), 'dataforseo');

        $this->assertNotNull($draft);
        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->status);
        $this->assertTrue($draft->requires_approval);
        $this->assertNotSame(ReviewReplyPublishStatus::PUBLISHED, $draft->publish_status);
    }

    public function test_reportability_gates_are_preserved(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create(['location_id' => $location->id, 'rating' => 1]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
        ]);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame(1, $brief['metrics']['reportability_needs_human']);
        $this->assertContains('reportability', array_column($brief['needs_you'], 'key'));
        $this->assertSame('Review issue', ReviewResource::primaryActionLabel($review));
    }

    public function test_brand_voice_is_reused_by_automatic_preparation(): void
    {
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'tone' => 'friendly',
        ]);
        $review = Review::factory()->create(['location_id' => $location->id]);

        $draft = app(ReviewReplyDraftService::class)->createDraftForImportedReview($review, 'dataforseo');

        $this->assertNotNull($draft);
        $this->assertSame('friendly', $draft->tone);
        Http::assertNothingSent();
    }

    public function test_failed_ai_generation_does_not_corrupt_review_state(): void
    {
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        Http::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'is_answered' => false,
        ]);

        $draft = app(ReviewReplyDraftService::class)->createDraftForImportedReview($review, 'dataforseo');

        $this->assertNotNull($draft);
        $this->assertSame('rule_based_v1', $draft->generator_slug);
        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $draft->publish_status);

        $review->refresh();
        $this->assertFalse($review->is_answered);
        $this->assertFalse($review->has_owner_answer);
        $this->assertNull($review->owner_answer);
        $this->assertNull($review->owner_reply_text);
        Http::assertNothingSent();
    }

    public function test_recurring_theme_requires_real_evidence(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $this->analysisWithComplaint($location, 'wait_time', now()->subDays(2));
        $this->analysisWithComplaint($location, 'wait_time', now()->subDays(3));

        $this->assertNull($this->briefingFor($tenant, $user)['theme']);

        $this->analysisWithComplaint($location, 'wait_time', now()->subDays(4));

        $theme = $this->briefingFor($tenant, $user)['theme'];

        $this->assertNotNull($theme);
        $this->assertSame('wait_time', $theme['key']);
        $this->assertSame(3, $theme['count']);
    }

    public function test_location_identity_is_shown_for_multi_location_findings(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $locationA = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'North Side Cafe']);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'South Side Grill']);

        for ($i = 0; $i < 2; $i++) {
            $review = Review::factory()->create(['location_id' => $locationA->id]);
            ReviewRiskAlert::factory()->create([
                'review_id' => $review->id,
                'severity' => ReviewRiskSeverity::CRITICAL,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]);
        }

        for ($i = 0; $i < 3; $i++) {
            Review::factory()->create([
                'location_id' => $locationB->id,
                'reviewed_at' => now()->subDays($i + 1),
            ]);
        }

        $text = $this->plainText($this->briefingFor($tenant, $user));

        $this->assertStringContainsString('North Side Cafe', $text);
        $this->assertStringContainsString('South Side Grill', $text);
    }

    public function test_empty_tenant_receives_safe_useful_message(): void
    {
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame(ReviewManagerBriefService::STATUS_ONBOARDING, $brief['status']);
        $this->assertTrue($brief['empty']);
        $this->assertStringContainsString('ready', strtolower($brief['summary_line']));
        $this->assertSame([], $brief['needs_you']);
        $this->assertSame([], $brief['prepared']);
        $this->assertSame(0, $brief['metrics']['locations_total']);
    }

    /**
     * Step 25C.1 — the Greplio Review Manager block no longer occupies the
     * Reviews page: the same facts live on the Dashboard/risk surfaces, and
     * the reviews page opens straight into the reply queue. The brief itself
     * is unchanged and still reports the risk.
     */
    public function test_reviews_page_no_longer_renders_the_manager_status_block(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $this->actingAsDashboardUser($user, $tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Downtown']);
        $this->riskyReviewAt($tenant, 'Downtown', $location);

        $brief = $this->briefingFor($tenant, $user);

        $this->assertSame(ReviewManagerBriefService::STATUS_ACTION_REQUIRED, $brief['status']);
        $this->assertStringContainsString('Downtown has risky reviews that need your decision', $this->plainText($brief));

        $this->get(ReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertDontSee('Greplio Review Manager')
            ->assertDontSee('Downtown has risky reviews that need your decision');
    }

    private function analysisWithComplaint(Location $location, string $category, \DateTimeInterface $analyzedAt): void
    {
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'complaint_categories' => [$category],
            'analyzed_at' => $analyzedAt,
        ]);
    }

    private function riskyReviewAt(Tenant $tenant, ?string $name = null, ?Location $location = null): void
    {
        $location ??= Location::factory()->create(['tenant_id' => $tenant->id, 'name' => $name ?? 'Downtown']);
        $review = Review::factory()->create(['location_id' => $location->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'severity' => ReviewRiskSeverity::CRITICAL,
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
        return app(ReviewManagerBriefService::class)->briefFor($tenant, $user);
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

        foreach (($brief['prepared'] ?? []) as $item) {
            $parts[] = implode(' ', $item);
        }

        foreach (($brief['needs_you'] ?? []) as $item) {
            $parts[] = implode(' ', $item);
        }

        foreach (($brief['next'] ?? []) as $sentence) {
            $parts[] = $sentence;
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
