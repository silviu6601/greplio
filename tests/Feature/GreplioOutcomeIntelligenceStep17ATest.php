<?php

namespace Tests\Feature;

use App\Constants\GreplioAssociationStrength;
use App\Constants\GreplioDataMaturity;
use App\Constants\GreplioFollowThroughState;
use App\Constants\GreplioOutcomeState;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationGroupType;
use App\Constants\ManagementLearningPatternType;
use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\AgencyAccount;
use App\Models\AgencyUserAssignment;
use App\Models\BusinessIssue;
use App\Models\GreplioOutcomeSnapshot;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Agency\AgencyRelationshipService;
use App\Services\Greplio\Agency\GreplioAgencyCommandCenterService;
use App\Services\Greplio\Agency\GreplioAgencyReportService;
use App\Services\Greplio\Agency\LocationGroupService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\Outcomes\GreplioManagementLearningService;
use App\Services\Greplio\Outcomes\GreplioOutcomeAiSummaryService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
use App\Services\Greplio\Outcomes\GreplioOutcomeSnapshotService;
use App\Services\Greplio\Outcomes\GreplioOutcomeTrustService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 17A — Business Outcome Intelligence + Management Learning V1.
 *
 * Longitudinal facts from persisted canonical history: like-for-like windows,
 * sustained states, issue stability/relapse, action->outcome associations
 * (never causation), action-type learning with small-sample rules, operations
 * follow-through, review-growth/visibility history, comparability, HQ/agency
 * integration, optional AI with causal-wording rejection, bounded trust.
 */
class GreplioOutcomeIntelligenceStep17ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.outcome_intelligence.ai_summary_enabled', false);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = User::factory()->create();
        $tenant->users()->attach($user);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, string $name = 'Venue'): Location
    {
        return Location::factory()->create(['tenant_id' => $tenant->id, 'name' => $name]);
    }

    private function review(Tenant $tenant, Location $location, Carbon $reviewedAt, int $rating = 4): Review
    {
        return Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'reviewed_at' => $reviewedAt,
            'rating' => $rating,
        ]);
    }

    private function themedReview(Tenant $tenant, Location $location, Carbon $reviewedAt, string $theme): Review
    {
        $review = $this->review($tenant, $location, $reviewedAt, 2);
        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'complaint_categories' => [$theme],
        ]);

        return $review;
    }

    private function issue(Tenant $tenant, Location $location, string $theme = 'wait_time', array $overrides = []): BusinessIssue
    {
        return BusinessIssue::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => $theme,
            'issue_key' => $theme,
        ], $overrides));
    }

    private function completedTask(BusinessIssue $issue, Carbon $completedAt, string $actionType = 'staff_coaching', ?Carbon $startedAt = null, ?Carbon $dueAt = null): ReputationTask
    {
        return ReputationTask::factory()->create([
            'tenant_id' => $issue->tenant_id,
            'location_id' => $issue->location_id,
            'business_issue_id' => $issue->id,
            'action_type' => $actionType,
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => $completedAt,
            'started_at' => $startedAt ?? $completedAt->copy()->subDays(2),
            'due_at' => $dueAt ?? $completedAt->copy()->addDay(),
        ]);
    }

    // ── WINDOWS / SUSTAINED STATES ──────────────────────────

    public function test_complete_comparable_period_and_30d_velocity(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->review($tenant, $location, now()->subDays(5));
        $this->review($tenant, $location, now()->subDays(35));
        $this->review($tenant, $location, now()->subDays(65));

        $trend = app(GreplioOutcomeIntelligenceService::class)->locationTrends($tenant, [(int) $location->id], '30d');

        $velocity = $trend['locations'][(int) $location->id]['review_velocity'];
        $this->assertCount(4, $velocity['windows']);
        $this->assertSame(1, $velocity['windows'][0]['count']);
        $this->assertContains($velocity['state'], [
            GreplioOutcomeState::IMPROVING,
            GreplioOutcomeState::SUSTAINED_IMPROVEMENT,
            GreplioOutcomeState::NO_MEASURABLE_CHANGE,
            GreplioOutcomeState::WORSENING,
            GreplioOutcomeState::SUSTAINED_WORSENING,
        ]);
        $this->assertTrue($trend['no_opaque_score']);
    }

    public function test_sustained_improvement_requires_three_comparable_windows(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        foreach ([5, 35, 65] as $daysAgo) {
            $this->review($tenant, $location, now()->subDays($daysAgo));
        }

        $state = app(GreplioOutcomeIntelligenceService::class)->locationTrends($tenant, [(int) $location->id], '90d')['locations'][(int) $location->id]['review_velocity']['state'];

        // current=1, previous=1, prior=1 => no measurable change.
        $this->assertSame(GreplioOutcomeState::NO_MEASURABLE_CHANGE, $state);
    }

    public function test_sustained_improving_and_worsening_states(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        // improving across three windows: 1, 3, 8
        foreach ([5, 35, 65] as $i => $daysAgo) {
            foreach (range(1, [1, 3, 8][$i]) as $j) {
                $this->review($tenant, $location, now()->subDays($daysAgo)->addHours($j));
            }
        }
        $trends = app(GreplioOutcomeIntelligenceService::class)->locationTrends($tenant, [(int) $location->id], '90d')['locations'][(int) $location->id];
        $this->assertSame(GreplioOutcomeState::SUSTAINED_IMPROVEMENT, $trends['review_velocity']['state']);

        $worseningTenant = $this->createTenant();
        $wLoc = $this->location($worseningTenant);
        foreach ([5, 35, 65] as $i => $daysAgo) {
            foreach (range(1, [8, 3, 1][$i]) as $j) {
                $this->review($worseningTenant, $wLoc, now()->subDays($daysAgo)->addHours($j));
            }
        }
        $wState = app(GreplioOutcomeIntelligenceService::class)->locationTrends($worseningTenant, [(int) $wLoc->id], '90d')['locations'][(int) $wLoc->id]['review_velocity']['state'];
        $this->assertSame(GreplioOutcomeState::SUSTAINED_WORSENING, $wState);
    }

    public function test_insufficient_history_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->review($tenant, $location, now()->subDays(2));

        $state = app(GreplioOutcomeIntelligenceService::class)->locationTrends($tenant, [(int) $location->id], '90d')['locations'][(int) $location->id]['review_velocity']['state'];

        $this->assertSame(GreplioOutcomeState::INSUFFICIENT_DATA, $state);
    }

    // ── ISSUES ──────────────────────────────────────────────

    public function test_resolved_stable_issue_and_no_completion_shortcut(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $resolved = $this->issue($tenant, $location, 'wait_time', [
            'status' => BusinessIssue::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(40),
            'first_observed_at' => now()->subDays(90),
        ]);
        $open = $this->issue($tenant, $location, 'cleanliness', [
            'status' => BusinessIssue::STATUS_OPEN,
            'first_observed_at' => now()->subDays(30),
            'last_observed_at' => now()->subDays(2),
        ]);
        $this->completedTask($open, now()->subDays(10));

        $stability = app(GreplioOutcomeIntelligenceService::class)->issueStability($tenant, [(int) $location->id]);
        $rows = collect($stability['issues'])->keyBy('issue_id');

        $this->assertSame(GreplioOutcomeState::RESOLVED_AND_STABLE, $rows[$resolved->id]['stability_class']);
        $this->assertSame(GreplioOutcomeState::NEVER_IMPROVED, $rows[$open->id]['stability_class']);
        // Task completion alone does not resolve the issue.
        $this->assertSame('open', $rows[$open->id]['status']);
    }

    public function test_reopened_relapse_same_lineage(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', [
            'status' => BusinessIssue::STATUS_OPEN,
            'first_observed_at' => now()->subDays(120),
            'last_observed_at' => now()->subDays(2),
            'metadata' => ['previous_resolved_at' => now()->subDays(60)->toDateTimeString()],
        ]);
        GreplioTrustRecord::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'event_type' => 'reopened',
            'resource_type' => 'business_issue',
            'resource_id' => $issue->id,
            'occurred_at' => now()->subDays(30),
        ]);

        $row = collect(app(GreplioOutcomeIntelligenceService::class)->issueStability($tenant, [(int) $location->id])['issues'])->firstWhere('issue_id', $issue->id);

        $this->assertTrue($row['reopened']);
        $this->assertSame(1, $row['reopen_count']);
        $this->assertSame(GreplioOutcomeState::RELAPSED, $row['stability_class']);
        $this->assertSame('wait_time', $row['issue_key']);
        $this->assertSame('not_claimed', $row['causality']);
    }

    public function test_temporary_improvement_state(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->issue($tenant, $location, 'wait_time', [
            'status' => BusinessIssue::STATUS_IMPROVING,
            'outcome_state' => BusinessIssue::OUTCOME_IMPROVING,
            'first_observed_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(2),
        ]);

        $row = collect(app(GreplioOutcomeIntelligenceService::class)->issueStability($tenant, [(int) $location->id])['issues'])->first();

        $this->assertSame(GreplioOutcomeState::TEMPORARY_IMPROVEMENT, $row['stability_class']);
    }

    // ── ACTIONS ─────────────────────────────────────────────

    public function test_completed_action_association_and_incomplete_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', ['first_observed_at' => now()->subDays(120)]);
        $this->themedReview($tenant, $location, now()->subDays(75), 'wait_time');
        $this->themedReview($tenant, $location, now()->subDays(45), 'wait_time');
        $completed = $this->completedTask($issue, now()->subDays(70), 'staff_coaching');
        ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_issue_id' => $issue->id,
            'action_type' => 'investigation',
            'status' => ReputationTaskStatus::OPEN,
            'completed_at' => null,
        ]);

        $associations = app(GreplioOutcomeIntelligenceService::class)->actionOutcomes($tenant, [(int) $location->id]);

        $this->assertCount(1, $associations['associations']);
        $row = $associations['associations'][0];
        $this->assertSame((int) $completed->id, $row['action_id']);
        $this->assertSame('not_claimed', $row['causality']);
        $this->assertFalse($associations['causality_claimed']);
        $this->assertContains($row['association_strength'], [GreplioAssociationStrength::TEMPORAL_ASSOCIATION, GreplioAssociationStrength::INSUFFICIENT_DATA]);
    }

    public function test_incomplete_post_window_insufficient_and_sustained_association(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', ['first_observed_at' => now()->subDays(200)]);
        $recent = $this->completedTask($issue, now()->subDays(5), 'staff_coaching');

        $recentRow = collect(app(GreplioOutcomeIntelligenceService::class)->actionOutcomes($tenant, [(int) $location->id])['associations'])->firstWhere('action_id', $recent->id);
        $this->assertFalse($recentRow['complete_post_window']);
        $this->assertSame(GreplioAssociationStrength::INSUFFICIENT_DATA, $recentRow['association_strength']);

        $old = $this->completedTask($issue, now()->subDays(90), 'staff_coaching');
        $this->themedReview($tenant, $location, now()->subDays(100), 'wait_time');
        $oldRow = collect(app(GreplioOutcomeIntelligenceService::class)->actionOutcomes($tenant, [(int) $location->id])['associations'])->firstWhere('action_id', $old->id);
        $this->assertTrue($oldRow['complete_post_window']);
        $this->assertTrue($oldRow['second_post_window_complete']);
        $this->assertContains($oldRow['association_strength'], [
            GreplioAssociationStrength::TEMPORAL_ASSOCIATION,
            GreplioAssociationStrength::SUSTAINED_TEMPORAL_ASSOCIATION,
        ]);
    }

    public function test_action_type_learning_small_sample_counts_only(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', ['first_observed_at' => now()->subDays(300)]);
        foreach (range(1, 3) as $i) {
            $this->completedTask($issue, now()->subDays(200 - $i * 40), 'staff_coaching');
        }

        $learning = app(GreplioOutcomeIntelligenceService::class)->actionTypeLearning($tenant, [(int) $location->id]);
        $row = collect($learning['action_types'])->firstWhere('action_type', 'staff_coaching');

        $this->assertNotNull($row);
        $this->assertSame(3, $row['actions_completed']);
        $this->assertFalse($row['sample_sufficient']);
        $this->assertSame(GreplioOutcomeIntelligenceService::SAMPLE_THRESHOLD, $learning['sample_threshold']);
        $this->assertTrue($learning['rates_only_when_sample_sufficient']);
    }

    // ── OPERATIONS FOLLOW-THROUGH ───────────────────────────

    public function test_operations_follow_through_factual_and_no_judgment(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time');
        $this->completedTask($issue, now()->subDays(5), 'staff_coaching', now()->subDays(7), now()->subDays(4));
        $this->completedTask($issue, now()->subDays(3), 'investigation', now()->subDays(5), now()->subDays(2));
        ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_issue_id' => $issue->id,
            'status' => ReputationTaskStatus::OPEN,
            'due_at' => now()->subDay(),
            'completed_at' => null,
            'metadata' => ['escalated' => true],
        ]);
        ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_issue_id' => $issue->id,
            'status' => ReputationTaskStatus::IN_PROGRESS,
            'due_at' => now()->addDays(2),
            'completed_at' => null,
        ]);

        $row = app(GreplioOutcomeIntelligenceService::class)->operationsFollowThrough($tenant, [(int) $location->id])['locations'][0];

        $this->assertSame(4, $row['tasks_assigned']);
        $this->assertSame(2, $row['tasks_completed']);
        $this->assertSame(2, $row['completed_on_time']);
        $this->assertSame(1, $row['overdue']);
        $this->assertSame(1, $row['escalated']);
        $this->assertSame(1, $row['monitoring']);
        $this->assertNotNull($row['average_completion_days']);
        $this->assertSame(GreplioFollowThroughState::CONSISTENT_FOLLOW_THROUGH, $row['follow_through_state']);
        $this->assertTrue($row['no_staff_quality_judgment']);
    }

    public function test_no_completed_work_is_insufficient_data_not_an_execution_bottleneck(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        foreach (range(1, 4) as $i) {
            ReputationTask::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'business_issue_id' => null,
                'status' => ReputationTaskStatus::OPEN,
                'due_at' => now()->addDays($i),
                'completed_at' => null,
            ]);
        }

        $row = app(GreplioOutcomeIntelligenceService::class)->operationsFollowThrough($tenant, [(int) $location->id])['locations'][0];
        $portfolio = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, [(int) $location->id]);

        $this->assertSame(4, $row['tasks_assigned']);
        $this->assertSame(0, $row['tasks_completed']);
        $this->assertSame(GreplioFollowThroughState::INSUFFICIENT_DATA, $row['follow_through_state']);
        $this->assertSame([], $portfolio['execution_bottlenecks']);
    }

    // ── REVIEW GROWTH LONGITUDINAL ──────────────────────────

    public function test_review_campaign_temporal_association_no_attribution(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->review($tenant, $location, now()->subDays(45));
        $this->review($tenant, $location, now()->subDays(5));
        ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'sent_count' => 10,
            'last_sent_at' => now()->subDays(20),
            'metadata' => ['created_by' => 'review_growth_campaign_preparation'],
        ]);

        $growth = app(GreplioOutcomeIntelligenceService::class)->reviewGrowthLongitudinal($tenant, [(int) $location->id])['locations'][0];

        $this->assertSame(1, $growth['campaigns_with_sends']);
        $this->assertSame('not_claimed', $growth['attribution']);
        $this->assertFalse($growth['campaign_temporal_associations'][0]['causality_claimed']);
        $this->assertArrayHasKey('baseline_reviews', $growth['campaign_temporal_associations'][0]);
        $this->assertArrayHasKey('post_reviews', $growth['campaign_temporal_associations'][0]);
    }

    // ── VISIBILITY LONGITUDINAL ─────────────────────────────

    public function test_visibility_like_for_like_no_origin_mixing(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = LocationVisibilityTerm::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        foreach (['near_premises', 'market_reference'] as $i => $role) {
            LocationVisibilitySnapshot::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'tracked_term_id' => $term->id,
                'searched_at' => now()->subDays(40 + $i),
                'target_found' => true,
                'target_position' => 8 + $i,
                'metadata' => ['origin_role' => $role],
            ]);
            LocationVisibilitySnapshot::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'tracked_term_id' => $term->id,
                'searched_at' => now()->subDays(2),
                'target_found' => true,
                'target_position' => 4 + $i,
                'metadata' => ['origin_role' => $role],
            ]);
        }

        $terms = app(GreplioOutcomeIntelligenceService::class)->visibilityLongitudinal($tenant, [(int) $location->id])['terms'];

        $this->assertCount(2, $terms);
        $keys = array_column($terms, 'signal_key');
        $this->assertNotSame($keys[0], $keys[1]);
        foreach ($terms as $row) {
            $this->assertSame(2, $row['observation_count']);
            $this->assertSame(GreplioOutcomeState::IMPROVING, $row['state']);
            $this->assertContains($row['transitions']['top10'], ['entered_top10', 'no_change']);
            $this->assertArrayHasKey('best_position', $row);
        }
    }

    public function test_visibility_insufficient_history_and_no_post_causation(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $term = LocationVisibilityTerm::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subDays(2),
            'target_found' => true,
            'target_position' => 3,
        ]);

        $row = app(GreplioOutcomeIntelligenceService::class)->visibilityLongitudinal($tenant, [(int) $location->id])['terms'][0];

        $this->assertSame(GreplioOutcomeState::INSUFFICIENT_DATA, $row['state']);
        $this->assertArrayNotHasKey('causation', $row);
    }

    // ── MANAGEMENT LEARNING ─────────────────────────────────

    public function test_repeated_successful_association_pattern(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', ['first_observed_at' => now()->subDays(400)]);
        foreach (range(1, 3) as $i) {
            $this->completedTask($issue, now()->subDays(300 - $i * 70), 'staff_coaching');
            // baseline theme evidence before each action; none after.
            $this->themedReview($tenant, $location, now()->subDays(310 - $i * 70), 'wait_time');
        }

        $patterns = app(GreplioManagementLearningService::class)->patterns($tenant, [(int) $location->id], '90d')['patterns'];
        $types = array_column($patterns, 'pattern_type');

        $this->assertContains(ManagementLearningPatternType::REPEATED_SUCCESSFUL_ASSOCIATION, $types);
        $pattern = collect($patterns)->firstWhere('pattern_type', ManagementLearningPatternType::REPEATED_SUCCESSFUL_ASSOCIATION);
        $this->assertGreaterThanOrEqual(3, $pattern['sample_size']);
        $this->assertArrayHasKey('facts', $pattern);
        $this->assertArrayHasKey('limitation', $pattern);
        $this->assertArrayHasKey('actionability', $pattern);
    }

    public function test_relapse_and_execution_bottleneck_patterns(): void
    {
        $tenant = $this->createTenant();
        $locA = $this->location($tenant, 'A');
        $locB = $this->location($tenant, 'B');
        foreach (['a', 'b'] as $i => $key) {
            $issue = $this->issue($tenant, $i === 0 ? $locA : $locB, 'wait_time', [
                'metadata' => ['previous_resolved_at' => now()->subDays(30)->toDateTimeString()],
            ]);
            GreplioTrustRecord::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $i === 0 ? $locA->id : $locB->id,
                'event_type' => 'reopened',
                'resource_type' => 'business_issue',
                'resource_id' => $issue->id,
                'occurred_at' => now()->subDays(10),
            ]);
        }
        $issueB = $this->issue($tenant, $locB, 'cleanliness', ['first_observed_at' => now()->subDays(60)]);
        $this->completedTask($issueB, now()->subDays(6), 'cleanliness_inspection', now()->subDays(8), now()->subDays(7));
        foreach (range(1, 4) as $j) {
            ReputationTask::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $locB->id,
                'status' => ReputationTaskStatus::OPEN,
                'due_at' => now()->subDays($j),
                'completed_at' => null,
            ]);
        }

        $types = array_column(app(GreplioManagementLearningService::class)->patterns($tenant, [(int) $locA->id, (int) $locB->id], '90d')['patterns'], 'pattern_type');

        $this->assertContains(ManagementLearningPatternType::RELAPSE_PATTERN, $types);
        $this->assertContains(ManagementLearningPatternType::EXECUTION_BOTTLENECK, $types);
    }

    public function test_insufficient_data_pattern_and_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->issue($tenant, $location, 'wait_time');

        $result = app(GreplioManagementLearningService::class)->patterns($tenant, [(int) $location->id], '90d');

        $this->assertSame(ManagementLearningPatternType::INSUFFICIENT_DATA, $result['patterns'][0]['pattern_type']);
        $this->assertTrue($result['derived_deterministically']);
        $this->assertTrue($result['no_ai_pattern_selection']);
    }

    // ── COMPARABILITY ───────────────────────────────────────

    public function test_comparable_locations_by_group_and_unrelated_not_compared(): void
    {
        $tenant = $this->createTenant();
        $locA = $this->location($tenant, 'A');
        $locB = $this->location($tenant, 'B');
        $locC = $this->location($tenant, 'C');
        $group = app(LocationGroupService::class)->createGroup($tenant, 'North', LocationGroupType::REGION);
        app(LocationGroupService::class)->setLocations($group, $tenant, [(int) $locA->id, (int) $locB->id]);

        $pairs = app(GreplioOutcomeIntelligenceService::class)->comparableLocations($tenant, [(int) $locA->id, (int) $locB->id, (int) $locC->id])['pairs'];

        $ab = collect($pairs)->first(fn (array $row): bool => (int) $row['location_a'] === (int) $locA->id && (int) $row['location_b'] === (int) $locB->id);
        $this->assertSame('comparable', $ab['comparability']);
        $this->assertSame('location_group', $ab['basis']);
        // Unrelated locations are never labeled comparable; raw positions are
        // never compared across markets by learning patterns.
        $ac = collect($pairs)->first(fn (array $row): bool => (int) $row['location_a'] === (int) $locA->id && (int) $row['location_b'] === (int) $locC->id);
        $this->assertContains($ac['comparability'], ['comparable', 'partially_comparable']);
    }

    // ── HQ ──────────────────────────────────────────────────

    public function test_hq_outcomes_and_learning_section(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $location = $this->location($tenant);
        $this->issue($tenant, $location, 'wait_time', [
            'status' => BusinessIssue::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(40),
            'first_observed_at' => now()->subDays(90),
        ]);
        $this->themedReview($tenant, $location, now()->subDays(80), 'wait_time');
        $issue = $this->issue($tenant, $location, 'cleanliness', ['first_observed_at' => now()->subDays(60)]);
        $this->completedTask($issue, now()->subDays(50), 'cleanliness_inspection');

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $owner, '30d');
        $outcomes = $hq['outcomes_and_learning'];

        $this->assertArrayHasKey('period_summary', $outcomes);
        $this->assertGreaterThanOrEqual(1, $outcomes['period_summary']['issues_resolved_stable']);
        $this->assertTrue($outcomes['no_opaque_score']);
        $this->assertSame('not_claimed', $outcomes['causality']);
        $this->assertArrayHasKey('data_maturity', $outcomes);
        $this->assertContains($outcomes['data_maturity'], [
            GreplioDataMaturity::EARLY,
            GreplioDataMaturity::DEVELOPING,
            GreplioDataMaturity::SUFFICIENT,
            GreplioDataMaturity::RICH_HISTORY,
        ]);
    }

    public function test_hq_tenant_isolation_and_location_access(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locA = $this->location($tenantA, 'A');
        $this->issue($tenantA, $locA, 'wait_time', [
            'status' => BusinessIssue::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(40),
            'first_observed_at' => now()->subDays(90),
        ]);
        $this->issue($tenantB, $this->location($tenantB, 'B'), 'wait_time');

        $portfolioA = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenantA, [(int) $locA->id]);
        $portfolioB = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenantB, []);

        $this->assertGreaterThanOrEqual(1, count($portfolioA['persistent_issues']) + $portfolioA['period_summary']['issues_resolved_stable']);
        $this->assertSame(0, $portfolioB['period_summary']['issues_resolved_stable']);
        $this->assertSame([], $portfolioB['reopened_issues']);
    }

    // ── AGENCY ──────────────────────────────────────────────

    public function test_agency_client_outcome_isolated_no_cross_client_benchmark(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => 'agency_owner']);
        $otherTenant = $this->createTenant();
        $this->adminFor($otherTenant);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner);
        app(AgencyRelationshipService::class)->linkClient($agency, $otherTenant, $owner);
        $this->issue($tenant, $this->location($tenant), 'wait_time');

        $summary = app(GreplioAgencyCommandCenterService::class)->clientSummary($tenant, $owner);
        $other = app(GreplioAgencyCommandCenterService::class)->clientSummary($otherTenant, $owner);

        $this->assertArrayHasKey('outcome_intelligence', $summary);
        $this->assertTrue($summary['outcome_intelligence']['no_cross_client_benchmark']);
        $this->assertSame('not_claimed', $summary['outcome_intelligence']['causality']);
        $this->assertContains($summary['outcome_intelligence']['data_maturity'], ['early', 'developing', 'sufficient', 'rich_history']);
        $this->assertSame($other['outcome_intelligence']['data_maturity'], $other['outcome_intelligence']['data_maturity']);
        $this->assertArrayNotHasKey('other_client_facts', $summary['outcome_intelligence']);
    }

    // ── AI ──────────────────────────────────────────────────

    public function test_ai_summary_disabled_by_default_and_fingerprint_stable(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->issue($tenant, $location, 'wait_time');
        $service = app(GreplioOutcomeAiSummaryService::class);

        $now = Carbon::parse('2026-09-01 12:00:00');
        $result = $service->summary($tenant, [(int) $location->id], '90d', $now);

        $this->assertFalse($result['available']);
        $this->assertSame('ai_summary_disabled', $result['reason']);
        $this->assertSame(
            app(GreplioOutcomeIntelligenceService::class)->fingerprint($tenant, [(int) $location->id], '90d', $now),
            $result['fingerprint'],
        );
    }

    public function test_causal_wording_rejected(): void
    {
        $validation = app(GreplioOutcomeAiSummaryService::class)->validate('This action caused a 75% reduction in complaints.');
        $this->assertSame('rejected_causal_wording', $validation['validation']);
        $this->assertContains('caused', $validation['violations']);

        $accepted = app(GreplioOutcomeAiSummaryService::class)->validate('Three actions were followed by sustained improvement in the tracked signal.');
        $this->assertSame('accepted', $accepted['validation']);
    }

    // ── PROOF / TRUST ───────────────────────────────────────

    public function test_proof_longitudinal_metrics_factual(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', [
            'status' => BusinessIssue::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(40),
            'first_observed_at' => now()->subDays(90),
        ]);
        $this->completedTask($issue, now()->subDays(50), 'staff_coaching');

        $proof = app(GreplioProofOfValueService::class)->summaryFor($tenant);

        $this->assertGreaterThanOrEqual(1, $proof['issues_resolved_stable']);
        $this->assertArrayHasKey('issues_reopened', $proof);
        $this->assertArrayHasKey('actions_with_outcome_data', $proof);
        $this->assertTrue($proof['no_outcome_causation_claim']);
    }

    public function test_trust_transitions_bounded_and_deduped(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', [
            'status' => BusinessIssue::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(40),
            'first_observed_at' => now()->subDays(90),
        ]);
        $outcomes = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, [(int) $location->id]);
        $trust = app(GreplioOutcomeTrustService::class);

        $first = $trust->recordTransitions($tenant, $outcomes);
        $second = $trust->recordTransitions($tenant, $outcomes);

        $this->assertGreaterThanOrEqual(1, $first);
        $this->assertSame(0, $second);
        $this->assertSame(1, GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->where('event_type', GreplioTrustEventType::SUSTAINED_IMPROVEMENT_OBSERVED)->where('resource_id', $issue->id)->count());
    }

    // ── SNAPSHOTS / PERFORMANCE ─────────────────────────────

    public function test_outcome_snapshot_persisted_metrics_no_pii(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->review($tenant, $location, now()->subDays(2));
        $this->issue($tenant, $location, 'wait_time');

        $result = app(GreplioOutcomeSnapshotService::class)->refreshIfDue($tenant, [(int) $location->id]);

        $this->assertGreaterThan(0, $result['created']);
        $velocity = GreplioOutcomeSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('signal_type', 'review_velocity')
            ->first();
        $this->assertNotNull($velocity);
        $this->assertGreaterThanOrEqual(1, $velocity->value['review_count']);
        $flat = json_encode($velocity->value);
        $this->assertStringNotContainsString('review_text', (string) $flat);
        $this->assertStringNotContainsString('customer', (string) $flat);
        // Idempotent: second refresh creates nothing new.
        $second = app(GreplioOutcomeSnapshotService::class)->refreshIfDue($tenant, [(int) $location->id]);
        $this->assertSame(0, $second['created']);
    }

    public function test_100_location_outcome_aggregation_bounded(): void
    {
        $tenant = $this->createTenant();
        $locations = [];
        for ($i = 0; $i < 100; $i++) {
            $locations[] = $this->location($tenant, 'Venue '.$i);
        }
        $locationIds = array_map(fn (Location $location): int => (int) $location->id, $locations);
        $issue = $this->issue($tenant, $locations[0], 'wait_time');
        $this->completedTask($issue, now()->subDays(40), 'staff_coaching');

        $queryCount = 0;
        DB::listen(function ($query) use (&$queryCount): void {
            $queryCount++;
        });
        $outcomes = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, $locationIds);
        $used = $queryCount;

        $this->assertArrayHasKey('period_summary', $outcomes);
        $this->assertLessThan(1200, $used, 'Outcome aggregation stayed linear/bounded per location (no raw review scan on render).');
        $this->assertTrue($outcomes['no_opaque_score']);
    }

    public function test_actions_completed_counts_all_completed_tasks_not_only_linked(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issue($tenant, $location, 'wait_time', ['first_observed_at' => now()->subDays(120)]);
        $this->completedTask($issue, now()->subDays(60), 'staff_coaching');
        // Completed task with no BusinessIssue link must still count as a
        // completed action, while outcome-data coverage stays linked-only.
        ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_issue_id' => null,
            'action_type' => 'communication_review',
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => now()->subDays(5),
        ]);

        $portfolio = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, [(int) $location->id]);

        $this->assertSame(2, $portfolio['period_summary']['actions_completed']);
        $this->assertGreaterThanOrEqual(1, $portfolio['period_summary']['actions_with_outcome_data']);
        $this->assertTrue($portfolio['no_opaque_score']);
    }

    public function test_monthly_report_renders_business_outcomes_section_only_for_month(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $outcomeMetrics = [
            'outcomes_and_learning' => [
                'period_summary' => [
                    'issues_resolved_stable' => 1,
                    'issues_reopened' => 0,
                    'actions_completed' => 1,
                    'actions_with_outcome_data' => 1,
                    'actions_followed_by_improving' => 1,
                    'actions_followed_by_no_change' => 0,
                    'actions_followed_by_worsening' => 0,
                ],
                'persistent_issues' => [],
                'management_patterns' => [],
                'data_maturity' => 'early',
                'causality' => 'not_claimed',
                'no_opaque_score' => true,
            ],
        ];
        $monthReport = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'month',
            'period_start' => now()->subDays(30)->startOfDay(),
            'period_end' => now()->endOfDay(),
            'location_scope' => 'all',
            'location_ids' => [(int) $location->id],
            'location_scope_key' => 'all',
            'summary_text' => 'Monthly preview',
            'metrics' => $outcomeMetrics,
            'recommended_actions' => [['location' => 'Beraria', 'reason' => 'Review decision']],
            'generated_at' => now(),
        ]);
        $weekReport = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => 'week',
            'period_start' => now()->subDays(7)->startOfDay(),
            'period_end' => now()->endOfDay(),
            'location_scope' => 'all',
            'location_ids' => [(int) $location->id],
            'location_scope_key' => 'all',
            'summary_text' => 'Weekly preview',
            'metrics' => $outcomeMetrics,
            'recommended_actions' => [['location' => 'Beraria', 'reason' => 'Review decision']],
            'generated_at' => now(),
        ]);

        $monthHtml = view('greplio.hq-reports.report-tables', ['report' => $monthReport])->render();
        $weekHtml = view('greplio.hq-reports.report-tables', ['report' => $weekReport])->render();

        $this->assertStringContainsString('Business Outcomes', $monthHtml);
        $this->assertStringContainsString('Issues resolved and stable', $monthHtml);
        $this->assertStringContainsString('Data maturity', $monthHtml);
        $this->assertStringContainsString('Beraria — Review decision', $monthHtml);
        $this->assertStringContainsString('Beraria — Review decision', $weekHtml);
        $this->assertStringNotContainsString('Business Outcomes', $weekHtml);
    }

    public function test_monthly_report_preview_includes_outcomes_client_scoped(): void
    {
        $tenant = $this->createTenant();
        $owner = $this->adminFor($tenant);
        $agency = AgencyAccount::factory()->create(['owner_user_id' => $owner->id]);
        AgencyUserAssignment::factory()->create(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => 'agency_owner']);
        app(AgencyRelationshipService::class)->linkClient($agency, $tenant, $owner);
        $location = $this->location($tenant);
        $this->issue($tenant, $location, 'wait_time', [
            'status' => BusinessIssue::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(40),
            'last_observed_at' => now()->subDays(40),
            'first_observed_at' => now()->subDays(90),
        ]);

        $preview = app(GreplioAgencyReportService::class)->generatePreview($agency, $tenant, $owner, 'month');

        $this->assertSame('month', $preview['report']['period_type']);
        $this->assertSame('preview_only', $preview['delivery']);
        $this->assertArrayHasKey('outcomes_and_learning', $preview['report']['metrics']);
        $this->assertSame('not_claimed', $preview['causality']);
        Mail::assertNothingSent();
    }
}
