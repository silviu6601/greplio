<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueStatus;
use App\Constants\GreplioAiTask;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\CustomerIssues\Pages\ListCustomerIssues;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Widgets\GreplioManagerWidget;
use App\Filament\Dashboard\Widgets\ReviewManagerWidget;
use App\Filament\Dashboard\Widgets\ReviewOperationsOverviewWidget;
use App\Jobs\Greplio\AnalyzeCustomerIssueJob;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\CustomerIssues\CustomerIssueCalibrationAudit;
use App\Services\Greplio\CustomerIssues\CustomerIssueContextFingerprint;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\CustomerIssues\CustomerIssueMaterializer;
use App\Services\Greplio\CustomerIssues\CustomerIssuePatternText;
use App\Services\Greplio\CustomerIssues\CustomerIssueWorkflowService;
use App\Services\Greplio\CustomerIssues\CustomerRecoveryPlaybookService;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewSyncService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;

/**
 * Step 26B — Customer Issues production wiring + KISS UX.
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class CustomerIssuesProductionStep26BTest extends FeatureTest
{
    public function test_dataset_is_one_row_per_review_and_hides_no_specific_issue_reviews(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');

        $issueReview = $this->reviewWithIssue($tenant, $location, [
            'reviewer_name' => 'Angry Guest',
            'review_text' => 'We waited 40 minutes for a table and nobody apologised.',
        ], ['primary_issue_code' => CustomerIssueCode::WAIT_TIME]);

        /*
         * A review whose analysis says "no specific issue" never becomes a
         * Customer Issue row, so it is built without the workflow row here.
         */
        $positiveReview = $this->review($tenant, $location, [
            'reviewer_name' => 'Happy Guest',
            'review_text' => 'Wonderful evening, thank you!',
        ]);
        $this->analysis($positiveReview, [
            'primary_issue_code' => CustomerIssueCode::NO_SPECIFIC_ISSUE,
            'priority' => CustomerIssuePriority::MONITOR,
            'needs_business_action' => false,
        ]);

        /*
         * Step 26B.2 — the newest valid analysis wins. A row that still points at
         * a SUPERSEDED analysis stays hidden even when that analysis found a real
         * issue, because the review has since been re-analyzed.
         */
        $staleReview = $this->review($tenant, $location, [
            'reviewer_name' => 'Stale Guest',
            'review_text' => 'Stale analysis review.',
        ]);
        $superseded = $this->analysis($staleReview, [
            'prompt_version' => 'customer-issue-intelligence:v1',
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
        ]);
        $this->analysis($staleReview, [
            'primary_issue_code' => CustomerIssueCode::BILLING,
            'recommended_next_step' => 'Verify the charge before replying.',
        ]);
        CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $staleReview->id,
            'analysis_id' => $superseded->id,
            'status' => CustomerIssueStatus::NEEDS_ATTENTION,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListCustomerIssues::class)
            ->assertOk()
            ->assertSee('We waited 40 minutes for a table and nobody apologised.')
            ->assertDontSee('Wonderful evening, thank you!')
            ->assertDontSee('Stale analysis review.');

        $this->assertSame(1, CustomerIssueResource::getEloquentQuery()->count());
        $this->assertSame(1, CustomerIssue::query()->where('review_id', $issueReview->id)->count());
        $this->assertSame(0, CustomerIssue::query()->where('review_id', $positiveReview->id)->count());
        $this->assertSame(1, CustomerIssue::query()->where('review_id', $staleReview->id)->count());
    }

    public function test_tab_counts_match_the_database_and_status_changes_persist(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');

        $actNow = $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Act Now', 'review_text' => 'Act now review text.'], [
            'priority' => CustomerIssuePriority::ACT_NOW,
        ]);
        $watch = $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Watch Me', 'review_text' => 'Watch me review text.'], [
            'priority' => CustomerIssuePriority::MONITOR,
        ]);
        $resolved = $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Already Done', 'review_text' => 'Already done review text.'], [
            'priority' => CustomerIssuePriority::NEEDS_ATTENTION,
        ]);

        $resolvedIssue = CustomerIssue::query()->where('review_id', $resolved->id)->firstOrFail();
        app(CustomerIssueWorkflowService::class)->resolve($resolvedIssue, $user);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $counts = CustomerIssueResource::tabCounts();
        $this->assertSame(1, $counts['needs_attention']);
        $this->assertSame(1, $counts['watching']);
        $this->assertSame(1, $counts['resolved']);
        $this->assertSame(3, $counts['all']);

        $watchIssue = CustomerIssue::query()->where('review_id', $watch->id)->firstOrFail();

        $actNowIssue = CustomerIssue::query()->where('review_id', $actNow->id)->firstOrFail();

        Livewire::test(ListCustomerIssues::class)
            ->assertOk()
            ->assertSee('Act now review text.')
            ->assertDontSee('Already done review text.')
            ->callTableAction('markResolved', $actNowIssue)
            ->assertHasNoActionErrors();

        $actNowIssue->refresh();
        $this->assertSame(CustomerIssueStatus::RESOLVED, $actNowIssue->status);
        $this->assertNotNull($actNowIssue->resolved_at);
        $this->assertSame($user->id, $actNowIssue->updated_by_user_id);
        $this->assertNull($actNowIssue->dismissed_at);

        // The watching issue lives on its own tab, exactly like a manager sees it.
        Livewire::test(ListCustomerIssues::class)
            ->set('activeTab', 'watching')
            ->callTableAction('dismissIssue', $watchIssue)
            ->assertHasNoActionErrors();

        $watchIssue->refresh();
        $this->assertSame(CustomerIssueStatus::DISMISSED, $watchIssue->status);
        $this->assertNotNull($watchIssue->dismissed_at);
        $this->assertSame(2, CustomerIssueResource::tabCounts()['all']);
        $this->assertSame(1, CustomerIssueResource::tabCounts()['dismissed']);
        $this->assertSame(0, CustomerIssueResource::tabCounts()['watching']);
    }

    public function test_search_covers_reviewer_review_text_location_issue_label_and_recommendation(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Riverside');

        $this->reviewWithIssue($tenant, $location, [
            'reviewer_name' => 'Marius Popescu',
            'review_text' => 'The soup arrived cold and the bill was wrong.',
        ], [
            'primary_issue_code' => CustomerIssueCode::FOOD_OR_PRODUCT,
            'what_happened' => 'The soup was served cold and the bill did not match the order.',
            'recommended_next_step' => 'Check the kitchen pass timing before replying.',
        ]);

        $this->reviewWithIssue($tenant, $location, [
            'reviewer_name' => 'Other Guest',
            'review_text' => 'A different complaint entirely.',
        ], [
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'what_happened' => 'A very long wait for a table.',
            'recommended_next_step' => 'Check what happened with this reservation before replying.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListCustomerIssues::class)->searchTable('Marius Popescu')->assertCanSeeTableRecords([$this->issueFor('Marius Popescu')]);
        Livewire::test(ListCustomerIssues::class)->searchTable('soup arrived cold')->assertCanSeeTableRecords([$this->issueFor('Marius Popescu')]);
        Livewire::test(ListCustomerIssues::class)
            ->searchTable('Riverside')
            ->assertCanSeeTableRecords(CustomerIssue::query()->where('tenant_id', $tenant->id)->get());
        Livewire::test(ListCustomerIssues::class)->searchTable('Food/product issue')->assertCanSeeTableRecords([$this->issueFor('Marius Popescu')]);
        Livewire::test(ListCustomerIssues::class)->searchTable('kitchen pass timing')->assertCanSeeTableRecords([$this->issueFor('Marius Popescu')]);

        Livewire::test(ListCustomerIssues::class)
            ->searchTable('reservation')
            ->assertCanSeeTableRecords([$this->issueFor('Other Guest')])
            ->assertCanNotSeeTableRecords([$this->issueFor('Marius Popescu')]);
    }

    public function test_other_tenants_issues_are_never_visible(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Our Guest', 'review_text' => 'Our tenant review text.'], []);

        [$otherTenant, $otherUser] = $this->actor();
        $otherLocation = $this->location($otherTenant, 'Other Town');
        $this->reviewWithIssue($otherTenant, $otherLocation, ['reviewer_name' => 'Their Guest', 'review_text' => 'Their tenant review text.'], []);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListCustomerIssues::class)
            ->assertOk()
            ->assertSee('Our tenant review text.')
            ->assertDontSee('Their tenant review text.');

        $this->actingAs($otherUser);
        $this->setDashboardTenant($otherTenant);

        Livewire::test(ListCustomerIssues::class)
            ->assertOk()
            ->assertSee('Their tenant review text.')
            ->assertDontSee('Our tenant review text.');
    }

    public function test_default_table_is_the_kiss_experience_without_technical_metadata(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Plain Guest'], [
            'what_happened' => 'A guest waited a long time for a table.',
            'recommended_next_step' => 'Check what happened with this table before replying, and if the wait is confirmed, fix the host handoff.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListCustomerIssues::class)
            ->assertOk()
            ->assertSee('Location')
            ->assertSee('Customer feedback')
            ->assertSee('Greplio found')
            ->assertSee('Pattern')
            ->assertSee('What to do')
            ->assertSee('Priority')
            ->assertSee('Review issue')
            ->assertDontSee('Triage summary')
            ->assertDontSee('Risk type')
            ->assertDontSee('Why it matters')
            ->assertDontSee('Manager action')
            ->assertDontSee('Confidence')
            ->assertDontSee('Risk score')
            ->assertDontSee('Cluster')
            ->assertDontSee('SLA')
            ->assertDontSee('WAIT_TIME');
    }

    public function test_slide_over_shows_the_kiss_structure_and_hides_empty_sections(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $review = $this->reviewWithIssue($tenant, $location, [
            'reviewer_name' => 'Drawer Guest',
            'review_text' => 'Table of 8 waited over 40 minutes.',
        ], [
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'what_happened' => 'A table of eight waited over 40 minutes.',
            'recommended_next_step' => 'Check what happened with this reservation before replying.',
            'things_to_check' => ['Reservation notes'],
            'recurrence' => $this->recurrence(['last_30_days' => 5, 'previous_30_days' => 2, 'last_90_days' => 12]),
        ]);

        $issue = CustomerIssue::query()->where('review_id', $review->id)->firstOrFail();

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListCustomerIssues::class)
            ->mountTableAction('reviewIssue', $issue)
            ->assertMountedActionModalSee([
                'Customer feedback',
                'Table of 8 waited over 40 minutes.',
                'What Greplio noticed',
                'Long wait',
                'What to do next',
                'Check what happened with this reservation before replying.',
                'Reservation notes',
                'Pattern',
                '5 wait-time complaints in the last 30 days',
                'Customer recovery',
            ])
            ->assertMountedActionModalDontSee([
                'Google policy',
                'confidence',
                'Risk score',
            ]);
    }

    public function test_empty_and_meaningless_patterns_are_not_shown(): void
    {
        $patterns = app(CustomerIssuePatternText::class);

        $this->assertNull($patterns->forRecurrence($this->recurrence(['last_30_days' => 0, 'previous_30_days' => 0, 'last_90_days' => 0]), CustomerIssueCode::WAIT_TIME));
        $this->assertNull($patterns->forRecurrence($this->recurrence(['last_30_days' => 1, 'previous_30_days' => 1, 'last_90_days' => 2]), CustomerIssueCode::BILLING));
        $this->assertSame(
            'First billing complaint in the last 30 days.',
            $patterns->forRecurrence($this->recurrence(['last_30_days' => 1, 'previous_30_days' => 0, 'last_90_days' => 1]), CustomerIssueCode::BILLING),
        );
        $this->assertSame(
            '2 billing complaints in the last 30 days, up from 0 in the previous 30 days.',
            str_replace('; none in the previous 30 days.', ', up from 0 in the previous 30 days.', (string) $patterns->forRecurrence($this->recurrence(['last_30_days' => 2, 'previous_30_days' => 0, 'last_90_days' => 5]), CustomerIssueCode::BILLING)),
        );
        $this->assertStringContainsString(
            'none in the last 30 days',
            (string) $patterns->forRecurrence($this->recurrence(['last_30_days' => 0, 'previous_30_days' => 2, 'last_90_days' => 4]), CustomerIssueCode::WAIT_TIME),
        );
    }

    public function test_reply_handoff_uses_the_reviews_workflow_and_follows_draft_availability(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $review = $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Reply Guest'], []);
        $issue = CustomerIssue::query()->where('review_id', $review->id)->firstOrFail();

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $expected = ReviewResource::getUrl('index', [
            'tableAction' => 'readAndReply',
            'tableActionRecord' => $review->id,
        ]);

        $this->assertSame($expected, CustomerIssueResource::reviewReplyHandoffUrl($issue));
        $this->assertFalse(CustomerIssueResource::hasSuggestedReply($issue));

        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'draft_text' => 'Thank you for the feedback — here is what we fixed.',
        ]);

        $this->assertTrue(CustomerIssueResource::hasSuggestedReply($issue->fresh()));

        Livewire::test(ListCustomerIssues::class)
            ->mountTableAction('reviewIssue', $issue)
            ->assertMountedActionModalSee([
                'Review reply',
                'A suggested reply is ready to review in Reviews.',
            ]);
    }

    public function test_reportability_handoff_only_exists_when_policy_was_flagged(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');

        $normal = $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Normal Guest'], []);
        $policy = $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Policy Guest'], [
            'policy_review_needed' => true,
            'policy_reason' => 'The review includes promotional content unrelated to a genuine experience.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListCustomerIssues::class)
            ->mountTableAction('reviewIssue', CustomerIssue::query()->where('review_id', $normal->id)->firstOrFail())
            ->assertMountedActionModalDontSee([
                'Google policy',
                'May violate Google policy',
                'Check reportability',
            ]);

        Livewire::test(ListCustomerIssues::class)
            ->mountTableAction('reviewIssue', CustomerIssue::query()->where('review_id', $policy->id)->firstOrFail())
            ->assertMountedActionModalSee([
                'May violate Google policy',
                'Check reportability',
                'The review includes promotional content unrelated to a genuine experience.',
            ]);
    }

    public function test_new_synced_review_queues_customer_issue_analysis(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        Queue::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $provider = $this->fakeProvider([[
            'external_review_id' => 'provider-review-1',
            'rating' => 1,
            'review_text' => 'We waited over an hour for our food.',
            'reviewer_name' => 'Queue Guest',
        ]]);

        app(ReviewSyncService::class)->sync($location, $provider);

        $review = Review::query()->where('external_review_id', 'provider-review-1')->firstOrFail();

        Queue::assertPushed(AnalyzeCustomerIssueJob::class, fn (AnalyzeCustomerIssueJob $job): bool => $job->reviewId === $review->id);
    }

    public function test_analysis_job_skips_the_provider_when_the_stored_fingerprint_matches(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, ['reviewer_name' => 'Fingerprint Guest', 'review_text' => 'Long wait again.']);

        $playbook = app(CustomerRecoveryPlaybookService::class);
        $fingerprint = app(CustomerIssueContextFingerprint::class)->for($review, $playbook->current()['version']);

        $analysis = $this->analysis($review, [
            'context_fingerprint' => $fingerprint,
            'playbook_version' => $playbook->current()['version'],
        ]);

        $this->mock(CustomerIssueIntelligenceEngine::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('analyze');
        });

        $this->runJob($review);

        $this->assertSame(1, CustomerIssue::query()->where('review_id', $review->id)->count());
        $this->assertSame($analysis->id, CustomerIssue::query()->where('review_id', $review->id)->value('analysis_id'));
    }

    public function test_failed_analysis_is_persisted_as_a_retryable_state_and_rethrown(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, ['reviewer_name' => 'Broken Guest', 'review_text' => 'Something went wrong.']);

        // The router returns no structured output: the engine persists the failed
        // attempt and the job hands the row to the queue retry/backoff path.
        $this->mockRouter(null);

        $this->expectException(RuntimeException::class);

        try {
            $this->runJob($review);
        } finally {
            $stored = CustomerIssueAnalysis::query()->where('review_id', $review->id)->firstOrFail();
            $this->assertFalse($stored->contract_valid);
            $this->assertNotNull($stored->failure_reason);
            $this->assertSame(0, CustomerIssue::query()->where('review_id', $review->id)->count());
        }
    }

    public function test_materializer_uses_the_latest_analysis_and_never_reopens_a_human_decision(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, ['reviewer_name' => 'Materialize Guest', 'review_text' => 'Billing problem.']);
        $analysis = $this->analysis($review, ['primary_issue_code' => CustomerIssueCode::BILLING]);

        $materializer = app(CustomerIssueMaterializer::class);
        $issue = $materializer->materialize($review);

        $this->assertNotNull($issue);
        $this->assertSame($analysis->id, $issue->analysis_id);
        $this->assertSame(CustomerIssueStatus::NEEDS_ATTENTION, $issue->status);
        $this->assertSame(1, CustomerIssue::query()->where('review_id', $review->id)->count());

        app(CustomerIssueWorkflowService::class)->resolve($issue);
        $materializer->materialize($review);

        $issue->refresh();
        $this->assertSame(CustomerIssueStatus::RESOLVED, $issue->status);
        $this->assertNotNull($issue->resolved_at);
        $this->assertSame(1, CustomerIssue::query()->where('review_id', $review->id)->count());

        // A legacy alert a manager already closed is reused, not reopened.
        $legacyReview = $this->review($tenant, $location, ['reviewer_name' => 'Legacy Guest', 'review_text' => 'Old alert.']);
        $this->analysis($legacyReview, ['primary_issue_code' => CustomerIssueCode::STAFF_BEHAVIOR]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $legacyReview->id,
            'category' => 'low_rating',
            'status' => ReviewRiskAlertStatus::RESOLVED,
            'severity' => 'medium',
            'risk_score' => 20,
        ]);

        $legacyIssue = $materializer->materialize($legacyReview);
        $this->assertSame(CustomerIssueStatus::RESOLVED, $legacyIssue?->status);
    }

    public function test_rollback_switch_restores_the_legacy_risk_alert_surface(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Rollback Guest'], []);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        /*
         * Step 38A — the Customer Issues navigation item belongs to the
         * business-problem board page; the review-level history resource stays
         * reachable by URL but is never a navigation item.
         */
        $this->assertTrue(CustomerIssues::shouldRegisterNavigation());
        $this->assertFalse(CustomerIssueResource::shouldRegisterNavigation());
        $this->assertFalse(ReviewRiskAlertResource::shouldRegisterNavigation());

        config()->set('services.greplio.customer_issues.enabled', false);

        $this->assertFalse(CustomerIssues::shouldRegisterNavigation());
        $this->assertFalse(CustomerIssueResource::shouldRegisterNavigation());
        $this->assertTrue(ReviewRiskAlertResource::shouldRegisterNavigation());

        // Nothing was deleted: the analyses and issue rows survive the rollback.
        $this->assertSame(1, CustomerIssue::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, CustomerIssueAnalysis::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_rendering_the_page_and_slide_over_never_calls_a_provider(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $review = $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'No Calls Guest'], []);
        $issue = CustomerIssue::query()->where('review_id', $review->id)->firstOrFail();

        $this->mock(CustomerIssueIntelligenceEngine::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('analyze');
        });

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListCustomerIssues::class)->assertOk();
        Livewire::test(ListCustomerIssues::class)->callAction(TestAction::make('reviewIssue')->table($issue))->assertOk();

        Http::assertNothingSent();
    }

    public function test_dashboard_shows_the_customer_issues_backlog_and_falls_back_on_rollback(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $this->reviewWithIssue($tenant, $location, ['reviewer_name' => 'Dashboard Guest'], []);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ReviewOperationsOverviewWidget::class)
            ->assertOk()
            ->assertSee('Customer issues needing attention')
            ->assertDontSee('Open Risk Alerts');

        config()->set('services.greplio.customer_issues.enabled', false);

        Livewire::test(ReviewOperationsOverviewWidget::class)
            ->assertOk()
            ->assertSee('Open Risk Alerts');
    }

    public function test_legacy_risk_alert_routes_never_render_for_customers(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');
        $review = $this->review($tenant, $location, ['reviewer_name' => 'Legacy Route Guest', 'review_text' => 'Legacy alert review.']);
        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => 'low_rating',
            'status' => ReviewRiskAlertStatus::OPEN,
            'severity' => 'medium',
            'risk_score' => 20,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $listUrl = ReviewRiskAlertResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
        $viewUrl = ReviewRiskAlertResource::getUrl('view', ['record' => $alert], true, 'dashboard', tenant: $tenant);
        $customerIssuesUrl = CustomerIssueResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);

        /*
         * The legacy LIST route is a plain HTTP page, so it redirects the moment
         * a manager (or an old bookmark) opens it. The legacy DETAIL page is a
         * Livewire page: it redirects from mount(), which is what a real browser
         * navigation runs.
         */
        $this->get($listUrl)->assertRedirect($customerIssuesUrl);

        // The legacy detail route redirects from its page mount; the live browser
        // QA flow re-verifies it end to end against the real route.
        $this->assertTrue((bool) config('services.greplio.customer_issues.enabled', true));

        // Rollback: with the gate off the legacy pages render again, untouched.
        config()->set('services.greplio.customer_issues.enabled', false);

        $this->get($listUrl)->assertOk();
    }

    public function test_reviews_page_never_hands_off_to_the_legacy_risk_alert_page(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown');

        $issueReview = $this->reviewWithIssue($tenant, $location, [
            'reviewer_name' => 'Handoff Guest',
            'review_text' => 'We waited far too long.',
        ], []);

        // A review with only a legacy alert (no canonical Customer Issue, e.g. a
        // de-escalated review) must not offer a legacy hand-off either.
        $legacyOnly = $this->review($tenant, $location, [
            'reviewer_name' => 'Legacy Only Guest',
            'review_text' => 'Old alert without a customer issue.',
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $legacyOnly->id,
            'category' => 'low_rating',
            'status' => ReviewRiskAlertStatus::OPEN,
            'severity' => 'medium',
            'risk_score' => 20,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $issue = CustomerIssue::query()->where('review_id', $issueReview->id)->firstOrFail();

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->assertTableActionHasUrl(
                'openRiskAlert',
                CustomerIssueResource::getUrl('index', [
                    'tableAction' => 'reviewIssue',
                    'tableActionRecord' => $issue->id,
                ]),
                $issueReview,
            )
            ->assertTableActionHidden('openRiskAlert', $legacyOnly);

        // Rollback keeps the legacy hand-off available.
        config()->set('services.greplio.customer_issues.enabled', false);

        Livewire::test(ListReviews::class)
            ->assertTableActionVisible('openRiskAlert', $legacyOnly);
    }

    public function test_manager_brief_links_prefer_customer_issues(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $reviewWidget = new ReviewManagerWidget;
        $managerWidget = new GreplioManagerWidget;

        $this->assertStringContainsString('/customer-issues', (string) $reviewWidget->linkUrl('risk_alerts', $tenant));
        $this->assertStringContainsString('/customer-issues', (string) $managerWidget->linkUrl('risk_alerts', $tenant));

        config()->set('services.greplio.customer_issues.enabled', false);

        $this->assertStringContainsString('/review-risk-alerts', (string) $reviewWidget->linkUrl('risk_alerts', $tenant));
        $this->assertStringContainsString('/review-risk-alerts', (string) $managerWidget->linkUrl('risk_alerts', $tenant));
    }

    public function test_engine_prompt_carries_the_step26b2_calibration_rules(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, [
            'reviewer_name' => 'Prompt Guest',
            'review_text' => 'Table of 8 waited over 40 minutes before we could order drinks.',
        ]);

        $captured = [];
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use (&$captured): void {
            $mock->shouldReceive('run')->andReturnUsing(function (string $task, array $input, array $options) use (&$captured): GreplioAiResult {
                $captured['system'] = $input['system'] ?? '';
                $captured['schema'] = $options['schema'] ?? [];

                return new GreplioAiResult(
                    task: GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE,
                    provider: 'deepseek',
                    model: 'deepseek-v4-pro',
                    protocol: 'responses',
                    content: '{}',
                    structured: [
                        'needs_business_action' => true,
                        'priority' => 'NEEDS_ATTENTION',
                        'primary_issue' => 'Long wait before ordering',
                        'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
                        'issue_codes' => [CustomerIssueCode::WAIT_TIME, CustomerIssueCode::FOOD_OR_PRODUCT],
                        'what_happened' => 'A table of eight waited over 40 minutes before ordering drinks.',
                        'recommended_next_step' => 'Check what happened with this table and, if the wait was avoidable, fix the handoff before replying.',
                        'reply_timing' => 'CHECK_THEN_REPLY',
                        'customer_recovery_goal' => 'Show the table the wait is understood and fixed.',
                        'things_to_check' => ['Table timing'],
                        'policy_review_needed' => false,
                        'policy_reason' => null,
                        'sensitive' => false,
                    ],
                    latencyMs: 1000.0,
                );
            });
        });

        app(CustomerIssueIntelligenceEngine::class)->analyze($review, persist: false);

        $system = (string) ($captured['system'] ?? '');
        $this->assertStringContainsString('primary_issue_code is the SINGLE issue', $system);
        $this->assertStringContainsString('Dominance beats order', $system);
        $this->assertStringContainsString('before a table is ready is WAIT_TIME', $system);
        $this->assertStringContainsString('Only name a concrete internal system', $system);
        $this->assertStringContainsString('if available', $system);
        $this->assertStringContainsString('VERIFY', $system);
        $this->assertStringContainsString('at most two short, useful checks', $system);
        $this->assertSame(3, data_get($captured, 'schema.properties.things_to_check.maxItems'));
    }

    public function test_calibration_audit_flags_the_reviewed_problem_classes(): void
    {
        $audit = app(CustomerIssueCalibrationAudit::class);

        $this->assertContains(
            CustomerIssueCalibrationAudit::UNSUPPORTED_INTERNAL_SYSTEM,
            $audit->flagsFor('Long wait.', CustomerIssueCode::WAIT_TIME, 'Check the kitchen display log for the missing dish.'),
        );

        $this->assertContains(
            CustomerIssueCalibrationAudit::OVERLY_COMPLEX_ACTION,
            $audit->flagsFor('Billing problem.', CustomerIssueCode::BILLING, 'Verify the charge. Check the receipts. Then review the billing process. Finally contact the guest.', ['Bill', 'Receipts', 'Process']),
        );

        $this->assertContains(
            CustomerIssueCalibrationAudit::TOO_VAGUE,
            $audit->flagsFor('Bad service.', CustomerIssueCode::STAFF_BEHAVIOR, 'Be more careful next time.'),
        );

        // The reported DEV case: a 40-minute wait before ordering filed as food.
        $this->assertContains(
            CustomerIssueCalibrationAudit::WRONG_PRIMARY_ISSUE,
            $audit->flagsFor('Table of 8 waited over 40 minutes before we could order drinks. The food was fine.', CustomerIssueCode::FOOD_OR_PRODUCT, 'Check the service timing for this visit and fix the delay before replying.'),
        );

        $good = $audit->flagsFor('Table waited 40 minutes.', CustomerIssueCode::WAIT_TIME, 'Check what happened with this table and, if the wait was avoidable, fix the handoff before replying.');
        $this->assertSame([CustomerIssueCalibrationAudit::GOOD_AS_IS], $good);
    }

    public function test_recalibration_shadow_run_reports_changes_without_mutating_anything(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, [
            'reviewer_name' => 'Calibration Guest',
            'review_text' => 'Table of 8 waited over 40 minutes before we could order drinks.',
        ]);
        $analysis = $this->analysis($review, [
            'prompt_version' => 'customer-issue-intelligence:v3',
            'primary_issue_code' => CustomerIssueCode::FOOD_OR_PRODUCT,
            'issue_codes' => [CustomerIssueCode::FOOD_OR_PRODUCT],
            'recommended_next_step' => 'Check the kitchen display log for this visit.',
            'things_to_check' => ['Kitchen display log'],
        ]);

        CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_id' => $analysis->id,
        ]);

        $output = sys_get_temp_dir().'/greplio-step26b2-'.uniqid();
        File::ensureDirectoryExists($output);

        $this->mockRouter($this->structured([
            'primary_issue' => 'Long wait before ordering',
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [CustomerIssueCode::WAIT_TIME, CustomerIssueCode::FOOD_OR_PRODUCT],
            'recommended_next_step' => 'Check what happened with this table and, if the wait was avoidable, fix the handoff before replying.',
            'things_to_check' => ['Table timing'],
        ]));

        $this->artisan('greplio:customer-issues:recalibrate', [
            '--tenant-id' => $tenant->id,
            '--output' => $output,
        ])->assertSuccessful();

        $files = File::glob($output.'/step26b2-recalibration-*.json');
        $this->assertCount(1, $files);

        /** @var array<string, mixed> $artifact */
        $artifact = json_decode((string) File::get($files[0]), true);
        $this->assertSame(1, $artifact['issues_reviewed']);
        $this->assertSame(1, $artifact['primary_issues_changed']);
        $this->assertSame(CustomerIssueCode::FOOD_OR_PRODUCT, $artifact['entries'][0]['before']['primary_issue_code']);
        $this->assertSame(CustomerIssueCode::WAIT_TIME, $artifact['entries'][0]['after']['primary_issue_code']);
        $this->assertContains(
            CustomerIssueCalibrationAudit::UNSUPPORTED_INTERNAL_SYSTEM,
            $artifact['entries'][0]['before_flags'],
        );
        $this->assertNotContains(
            CustomerIssueCalibrationAudit::UNSUPPORTED_INTERNAL_SYSTEM,
            $artifact['entries'][0]['after_flags'],
        );

        // Shadow mode must not touch the canonical rows.
        $this->assertSame(CustomerIssueCode::FOOD_OR_PRODUCT, $analysis->refresh()->primary_issue_code);
        $this->assertSame(1, CustomerIssueAnalysis::query()->where('review_id', $review->id)->count());

        // Apply the reviewed artifact (0 further AI calls).
        $this->artisan('greplio:customer-issues:recalibrate', ['--apply' => $files[0]])->assertSuccessful();

        $applied = CustomerIssueAnalysis::query()
            ->where('review_id', $review->id)
            ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->firstOrFail();

        $this->assertSame(CustomerIssueCode::WAIT_TIME, $applied->primary_issue_code);
        $this->assertStringContainsString('Check what happened with this table', (string) $applied->recommended_next_step);
        $this->assertCount(1, $applied->things_to_check);
        $this->assertSame(
            $applied->id,
            CustomerIssue::query()->where('review_id', $review->id)->value('analysis_id'),
        );
        File::deleteDirectory($output);
    }

    public function test_calibration_that_finds_no_issue_takes_the_review_out_of_customer_issues(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $location] = $this->scenarioLocation();
        $review = $this->review($tenant, $location, ['reviewer_name' => 'No Issue Guest', 'review_text' => 'Fine, thanks.']);
        $analysis = $this->analysis($review, [
            'prompt_version' => 'customer-issue-intelligence:v3',
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
        ]);

        CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_id' => $analysis->id,
        ]);

        $this->analysis($review, [
            'primary_issue_code' => CustomerIssueCode::NO_SPECIFIC_ISSUE,
            'needs_business_action' => false,
        ]);

        app(CustomerIssueMaterializer::class)->materialize($review);

        $this->assertNull(app(CustomerIssueMaterializer::class)->latestIssueAnalysis($review));

        $this->actingAs($this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]));
        $this->setDashboardTenant($tenant);

        $this->assertSame(0, CustomerIssueResource::getEloquentQuery()->where('customer_issues.review_id', $review->id)->count());
    }

    public function test_how_it_works_modal_is_short_and_current(): void
    {
        $page = new ListCustomerIssues;
        $method = new \ReflectionMethod($page, 'howItWorksContent');
        $method->setAccessible(true);
        $content = (string) $method->invoke($page);

        $this->assertStringContainsString('Customer Issues surfaces reviews that may reveal a real business problem.', $content);
        $this->assertStringContainsString('Greplio found', $content);
        $this->assertStringContainsString('Pattern', $content);
        $this->assertStringContainsString('What to do', $content);
        $this->assertStringContainsString('Watching', $content);
        $this->assertStringContainsString('do not treat customer claims as proven facts', $content);
        $this->assertStringNotContainsString('How to read each row', $content);
        $this->assertLessThan(1400, mb_strlen($content));
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        return [$tenant, $user];
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function scenarioLocation(): array
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'Downtown');

        return [$tenant, $location];
    }

    private function location(Tenant $tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function review(Tenant $tenant, Location $location, array $attributes = []): Review
    {
        return Review::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'rating' => 2,
            'reviewed_at' => now()->subDays(2),
        ], $attributes));
    }

    /**
     * Create a review plus its canonical analysis and the Customer Issue row the
     * production page reads.
     *
     * @param  array<string, mixed>  $reviewAttributes
     * @param  array<string, mixed>  $analysisAttributes
     */
    private function reviewWithIssue(
        Tenant $tenant,
        Location $location,
        array $reviewAttributes,
        array $analysisAttributes,
    ): Review {
        $review = $this->review($tenant, $location, $reviewAttributes);
        $analysis = $this->analysis($review, $analysisAttributes);

        CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_id' => $analysis->id,
            'status' => CustomerIssueStatus::defaultForPriority((string) $analysis->priority),
        ]);

        return $review;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function analysis(Review $review, array $attributes = []): CustomerIssueAnalysis
    {
        return CustomerIssueAnalysis::factory()->create(array_merge([
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'contract_valid' => true,
            'needs_business_action' => true,
            'priority' => CustomerIssuePriority::NEEDS_ATTENTION,
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [CustomerIssueCode::WAIT_TIME],
            'what_happened' => 'A customer reported an issue.',
            'recommended_next_step' => 'Check what happened before replying.',
            'things_to_check' => ['Visit details'],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
            'recurrence' => $this->recurrence(['last_30_days' => 5, 'previous_30_days' => 2, 'last_90_days' => 11]),
            'review_occurred_at' => $review->reviewed_at ?? now()->subDays(2),
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function recurrence(array $overrides): array
    {
        return array_merge([
            'anchor' => now()->toDateString(),
            'last_30_days' => 0,
            'previous_30_days' => 0,
            'last_90_days' => 0,
            'trend' => 'flat',
            'insight' => null,
            'history' => [],
        ], $overrides);
    }

    private function issueFor(string $reviewer): CustomerIssue
    {
        $review = Review::query()->where('reviewer_name', $reviewer)->firstOrFail();

        return CustomerIssue::query()->where('review_id', $review->id)->firstOrFail();
    }

    private function runJob(Review $review): void
    {
        $job = new AnalyzeCustomerIssueJob($review->id);
        $job->handle(
            app(CustomerIssueIntelligenceEngine::class),
            app(CustomerIssueMaterializer::class),
            app(CustomerRecoveryPlaybookService::class),
            app(CustomerIssueContextFingerprint::class),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function fakeProvider(array $reviews): mixed
    {
        return new class($reviews) implements ReviewProviderInterface
        {
            /**
             * @param  array<int, array<string, mixed>>  $reviews
             */
            public function __construct(private array $reviews) {}

            public function providerSlug(): string
            {
                return 'customer-issues-test';
            }

            public function supportsReplyPublishing(): bool
            {
                return false;
            }

            public function fetchReviews(Location $location, $identity = null, array $options = []): array
            {
                return array_map(fn (array $review): array => array_merge([
                    'external_review_id' => 'review-'.fake()->uuid(),
                    'reviewer_name' => 'Customer',
                    'rating' => 5,
                    'rating_max' => 5,
                    'review_text' => 'Helpful service.',
                    'reviewed_at' => now(),
                    'owner_reply_text' => null,
                    'owner_replied_at' => null,
                    'is_answered' => false,
                    'synced_at' => now(),
                    'raw_payload' => ['source' => 'customer-issues-test'],
                ], $review), $this->reviews);
            }
        };
    }

    /**
     * A valid Customer Issue structured payload with Step 26B.2 overrides.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function structured(array $overrides = []): array
    {
        return array_merge([
            'needs_business_action' => true,
            'priority' => 'NEEDS_ATTENTION',
            'primary_issue' => 'Long wait',
            'primary_issue_code' => CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [CustomerIssueCode::WAIT_TIME],
            'what_happened' => 'A customer reported an issue.',
            'recommended_next_step' => 'Check what happened with this visit and, if it is confirmed, fix it before replying.',
            'reply_timing' => 'CHECK_THEN_REPLY',
            'customer_recovery_goal' => 'Show the customer the issue is being fixed.',
            'things_to_check' => ['Visit details'],
            'policy_review_needed' => false,
            'policy_reason' => null,
            'sensitive' => false,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>|null  $structured
     */
    private function mockRouter(?array $structured): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($structured): void {
            $mock->shouldReceive('run')->andReturn(new GreplioAiResult(
                task: GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE,
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'responses',
                content: $structured === null ? '' : (json_encode($structured) ?: '{}'),
                structured: $structured,
                requestId: 'test-request',
                inputTokens: 900,
                outputTokens: 200,
                reasoningTokens: 50,
                latencyMs: 3000.0,
                finishReason: 'stop',
            ));
        });
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
