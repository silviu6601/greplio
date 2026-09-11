<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertType;
use App\Constants\GreplioCapability;
use App\Constants\GreplioGoLiveState;
use App\Constants\LocationStatus;
use App\Constants\ReportLocationScope;
use App\Constants\ReportPeriodType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Filament\Dashboard\Resources\MonthlyValueReviews\MonthlyValueReviewResource;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilitySnapshot;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use App\Services\Greplio\CustomerSuccess\GreplioOperationalHealthService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * Step 23A — Executive Monthly Value Review + Renewal Proof V1.
 */
class GreplioMonthlyValueReviewStep23ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_month_identity_is_one_canonical_review_per_tenant_month_scope(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $service = app(GreplioMonthlyValueReviewService::class);
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 31);

        $month = CarbonImmutable::parse('2026-08-15');
        $now = CarbonImmutable::parse('2026-09-01 08:00:00');

        $first = $service->generateForMonth($tenant, $month, $user, $now);
        $this->assertSame('created', $first['status']);
        $this->assertSame('2026-08-01', $first['review']->period_start->toDateString());
        $this->assertSame('2026-08-31', $first['review']->period_end->toDateString());
        $this->assertSame(ReportLocationScope::ALL, $first['review']->location_scope_key);
        $this->assertSame(ReportPeriodType::MONTHLY_VALUE_REVIEW, $first['review']->period_type);
        $this->assertNotNull($first['review']->material_fingerprint);

        $alertsAfterFirstRun = GreplioAlert::query()->where('tenant_id', $tenant->id)->count();

        $second = $service->generateForMonth($tenant, $month, $user, $now);
        $this->assertSame('unchanged', $second['status']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertFalse($second['notification_created']);
        $this->assertSame(1, $this->monthlyRows($tenant)->count());
        $this->assertSame($alertsAfterFirstRun, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
        Http::assertNothingSent();
    }

    public function test_month_boundaries_follow_the_tenant_timezone(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation('America/Chicago');
        $boundaryReview = CarbonImmutable::parse('2026-09-01 02:00:00', 'UTC');

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'created_at' => $boundaryReview,
            'reviewed_at' => $boundaryReview,
        ]);

        $service = app(GreplioMonthlyValueReviewService::class);
        $august = $service->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-02 12:00:00'));
        $september = $service->generateForMonth($tenant, CarbonImmutable::parse('2026-09-15'), $user, CarbonImmutable::parse('2026-10-02 12:00:00'));

        $this->assertSame('America/Chicago', $august['review']->facts['timezone']);
        $this->assertSame(1, $august['review']->facts['reputation']['new_reviews']);
        $this->assertSame(0, $september['review']->facts['reputation']['new_reviews']);
    }

    public function test_material_change_updates_the_canonical_review_and_creates_one_alert(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $service = app(GreplioMonthlyValueReviewService::class);
        $month = CarbonImmutable::parse('2026-08-15');
        $now = CarbonImmutable::parse('2026-09-01 08:00:00');

        $first = $service->generateForMonth($tenant, $month, $user, $now);
        $this->assertSame('created', $first['status']);
        $fingerprintBefore = $first['review']->material_fingerprint;
        $alertsBefore = GreplioAlert::query()->where('tenant_id', $tenant->id)->count();

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_risky' => true,
            'is_answered' => false,
            'created_at' => CarbonImmutable::parse('2026-08-20 10:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-08-20 10:00:00'),
        ]);

        $changed = $service->generateForMonth($tenant, $month, $user, $now);

        $this->assertSame('updated', $changed['status']);
        $this->assertNotSame($fingerprintBefore, $changed['review']->material_fingerprint);
        $this->assertSame(1, $this->monthlyRows($tenant)->count());
        $this->assertSame(1, $this->monthlyRows($tenant)->where('status', 'current')->count());
        $this->assertSame($alertsBefore + 1, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, $changed['review']->facts['reputation']['important_reviews']);

        $again = $service->generateForMonth($tenant, $month, $user, $now);
        $this->assertSame('unchanged', $again['status']);
        $this->assertSame($alertsBefore + 1, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
        Http::assertNothingSent();
    }

    public function test_historical_snapshot_survives_underlying_source_changes(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $service = app(GreplioMonthlyValueReviewService::class);

        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_risky' => true,
            'created_at' => CarbonImmutable::parse('2026-07-10 10:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-07-10 10:00:00'),
        ]);

        $result = $service->generateForMonth($tenant, CarbonImmutable::parse('2026-07-15'), $user, CarbonImmutable::parse('2026-08-01 08:00:00'));
        $this->assertSame(1, $result['review']->facts['reputation']['important_reviews']);

        $review->forceDelete();
        ReputationTask::query()->where('tenant_id', $tenant->id)->delete();

        $history = $service->historyFor($tenant, 12, $user);
        $this->assertCount(1, $history);
        $this->assertSame(1, $history->first()->facts['reputation']['important_reviews']);
        $this->assertStringContainsString('Monthly Greplio value review', (string) $history->first()->summary_text);
    }

    public function test_prepared_completed_resolved_and_open_states_stay_distinct(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $service = app(GreplioMonthlyValueReviewService::class);

        $preparedReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'created_at' => CarbonImmutable::parse('2026-08-03 09:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-08-03 09:00:00'),
        ]);

        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $preparedReview->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'created_at' => CarbonImmutable::parse('2026-08-04 09:00:00'),
        ]);
        $completedReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'is_answered' => true,
            'created_at' => CarbonImmutable::parse('2026-08-04 09:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-08-04 09:00:00'),
        ]);

        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $completedReview->id,
            'status' => ReviewReplyDraftStatus::APPROVED,
            'created_at' => CarbonImmutable::parse('2026-08-05 09:00:00'),
            'approved_at' => CarbonImmutable::parse('2026-08-06 09:00:00'),
        ]);

        BusinessIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'profile_completeness',
            'issue_key' => 'profile_completeness',
            'status' => BusinessIssue::STATUS_RESOLVED,
            'created_at' => CarbonImmutable::parse('2026-08-07 09:00:00'),
            'resolved_at' => CarbonImmutable::parse('2026-08-09 09:00:00'),
        ]);
        BusinessIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'profile_missing_hours',
            'issue_key' => 'profile_missing_hours',
            'status' => BusinessIssue::STATUS_OPEN,
            'created_at' => CarbonImmutable::parse('2026-08-10 09:00:00'),
        ]);

        $result = $service->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'));
        $facts = $result['review']->facts;

        $this->assertSame(2, $facts['reputation']['replies_prepared']);
        $this->assertSame(1, $facts['reputation']['replies_approved']);
        $this->assertSame(2, $facts['profile_health']['issues_found']);
        $this->assertSame(1, $facts['profile_health']['issues_resolved']);
        $this->assertSame(1, $facts['profile_health']['issues_open']);
        $this->assertStringContainsString('1 review reply approved', implode('; ', $facts['executive_summary']['completed']));
    }

    public function test_needs_you_and_next_month_reuse_next_best_action(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_risky' => true,
            'is_answered' => false,
            'created_at' => CarbonImmutable::parse('2026-08-12 09:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-08-12 09:00:00'),
        ]);

        $result = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'));
        $facts = $result['review']->facts;

        $this->assertNotEmpty($facts['needs_you']['priority_title']);
        $this->assertSame($facts['needs_you']['priority_title'], $facts['next_month']['priority_title']);
        $this->assertSame('reviews', $facts['needs_you']['priority_link']);
        $this->assertNotEmpty($facts['executive_summary']['next']);
    }

    public function test_owner_metrics_come_from_google_profile_snapshots(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.6,
            'review_count' => 300,
            'synced_at' => CarbonImmutable::parse('2026-08-01 01:00:00'),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.8,
            'review_count' => 320,
            'synced_at' => CarbonImmutable::parse('2026-08-31 22:00:00'),
        ]);

        Review::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'created_at' => CarbonImmutable::parse('2026-08-15 09:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-08-15 09:00:00'),
        ]);

        $facts = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review']->facts;

        $owner = $facts['reputation']['owner_metrics'];
        $this->assertTrue($owner['available']);
        $this->assertSame(4.6, $owner['rating_start']);
        $this->assertSame(4.8, $owner['rating_end']);
        $this->assertSame(300, $owner['review_count_start']);
        $this->assertSame(320, $owner['review_count_end']);
        $this->assertSame(3, $facts['reputation']['new_reviews']);
    }

    public function test_google_post_status_facts_are_reported_separately(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();

        foreach (['draft', 'ready'] as $status) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'publish_status' => $status,
                'created_at' => CarbonImmutable::parse('2026-08-05 09:00:00'),
            ]);
        }
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'published',
            'created_at' => CarbonImmutable::parse('2026-08-06 09:00:00'),
            'provider_confirmed_at' => CarbonImmutable::parse('2026-08-07 09:00:00'),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'failed_retryable',
            'created_at' => CarbonImmutable::parse('2026-08-08 09:00:00'),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'rejected',
            'created_at' => CarbonImmutable::parse('2026-08-09 09:00:00'),
        ]);

        $facts = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review']->facts;

        $this->assertSame(3, $facts['google_posts']['prepared']);
        $this->assertSame(2, $facts['google_posts']['approved']);
        $this->assertSame(1, $facts['google_posts']['published']);
        $this->assertSame(1, $facts['google_posts']['failed']);
        $this->assertSame(1, $facts['google_posts']['cancelled']);
    }

    public function test_local_visibility_section_is_omitted_when_no_observations_exist(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocation();

        $result = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'));

        $this->assertNull($result['review']->facts['local_visibility']);
        $this->assertNotContains('local_visibility', $result['review']->facts['sections']);
    }

    public function test_local_visibility_facts_are_reported_when_observations_exist(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();

        LocationVisibilitySnapshot::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'searched_at' => CarbonImmutable::parse('2026-08-14 10:00:00'),
            'target_found' => false,
        ]);

        $facts = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review']->facts;

        $this->assertContains('local_visibility', $facts['sections']);
        $this->assertSame(3, $facts['local_visibility']['observations']);
        $this->assertSame(3, $facts['local_visibility']['gaps_observed']);
    }

    public function test_outcomes_never_claim_causality(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();

        BusinessIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'profile_completeness',
            'issue_key' => 'profile_completeness',
            'status' => BusinessIssue::STATUS_RESOLVED,
            'created_at' => CarbonImmutable::parse('2026-08-02 09:00:00'),
            'resolved_at' => CarbonImmutable::parse('2026-08-20 09:00:00'),
        ]);

        $result = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'));
        $facts = $result['review']->facts;

        $this->assertSame('not_claimed', $facts['outcomes']['causality']);
        $lower = mb_strtolower((string) $result['review']->summary_text);
        foreach (['revenue', 'money saved', 'customers won', 'caused by greplio', 'led to', 'attributable to'] as $phrase) {
            $this->assertStringNotContainsString($phrase, $lower);
        }
    }

    public function test_operational_interruption_is_disclosed_honestly(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 21);

        $result = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'));
        $facts = $result['review']->facts;

        $this->assertTrue($facts['monitoring']['interrupted']);
        $this->assertSame(10, $facts['monitoring']['interruption_days']);
        $this->assertSame(21, $facts['monitoring']['covered_days']);
        $this->assertStringContainsString('interrupted', (string) $result['review']->summary_text);
        $this->assertStringContainsString('interrupted for 10 of 31 day(s)', (string) $result['review']->summary_text);
        $this->assertStringContainsString('confirmed monitoring on 21 day(s)', (string) $result['review']->summary_text);
        $this->assertStringNotContainsString('confirmed monitoring on 31 of 31', (string) $result['review']->summary_text);
    }

    public function test_expired_google_connection_is_operational_not_business_health(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 31);

        $facts = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review']->facts;

        $connection = collect($facts['operational_health']['items'])->firstWhere('type', 'google_connection');

        $this->assertNotNull($connection);
        $this->assertSame('critical', $connection['state']);
        $this->assertSame('reconnect', $connection['action']);
        $this->assertSame('critical', $facts['monitoring']['connection_state']);
        $this->assertArrayHasKey('status', $facts['business_health']);
        $this->assertArrayNotHasKey('google_connection', $facts['business_health']);
        $this->assertGreaterThanOrEqual(1, $facts['operational_health']['attention_count']);
    }

    public function test_continuous_monitoring_is_reported_when_coverage_is_complete(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 31);

        $this->mock(GreplioOperationalHealthService::class, function ($mock): void {
            $mock->shouldReceive('healthFor')->andReturn([
                'operational' => [
                    ['type' => 'google_connection', 'state' => 'ok', 'label' => 'Google connection', 'detail' => 'Connected and monitored.'],
                    ['type' => 'sync_freshness', 'state' => 'ok', 'label' => 'Sync freshness', 'detail' => 'Recent confirmed sync exists.'],
                    ['type' => 'background_jobs', 'state' => 'ok', 'label' => 'Background monitoring', 'detail' => 'The latest monitoring cycle completed.'],
                ],
                'business_health' => ['separate' => true, 'managed_by' => 'reputation_manager'],
            ]);
        });

        $result = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'));

        $this->assertFalse($result['review']->facts['monitoring']['interrupted']);
        $this->assertSame(0, $result['review']->facts['operational_health']['attention_count']);
        $this->assertStringContainsString('confirmed monitoring on 31 of 31', (string) $result['review']->summary_text);
    }

    public function test_single_location_reports_do_not_use_portfolio_language(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocation();

        $facts = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review']->facts;

        $this->assertTrue($facts['single_location']);
        $this->assertSame(1, $facts['location_count']);
        $this->assertStringNotContainsString('portfolio', mb_strtolower((string) $facts['summary_text']));
    }

    public function test_multi_location_reports_aggregate_the_portfolio(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $second = $this->activeLocation($tenant, 'Second Location');
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 31);
        $this->seedSyncCoverage($tenant, $second, CarbonImmutable::parse('2026-08-01'), 31);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $second->id,
            'rating' => 1,
            'is_risky' => true,
            'created_at' => CarbonImmutable::parse('2026-08-11 09:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-08-11 09:00:00'),
        ]);

        $facts = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review']->facts;

        $this->assertFalse($facts['single_location']);
        $this->assertSame(2, $facts['location_count']);
        $this->assertSame(2, $facts['monitoring']['locations_monitored']);
        $this->assertSame(1, $facts['reputation']['important_reviews']);
    }

    public function test_demo_review_is_sample_only_and_never_notifies(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocation();
        $tenant->update(['is_demo' => true]);

        $result = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'));

        $this->assertTrue($result['review']->facts['sample_data']);
        $this->assertFalse($result['notification_created']);
        $this->assertSame(0, GreplioAlert::query()
            ->where('tenant_id', $tenant->id)
            ->where('alert_type', GreplioAlertType::MONTHLY_REPORT)
            ->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_entitlement_aware_sections_are_omitted_when_locked(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'searched_at' => CarbonImmutable::parse('2026-08-14 10:00:00'),
            'target_found' => false,
        ]);

        $mock = $this->mock(GreplioEntitlementService::class);
        $mock->shouldReceive('canUse')->andReturnUsing(fn ($t, string $capability): bool => ! in_array($capability, [
            GreplioCapability::OUTCOME_INTELLIGENCE,
            GreplioCapability::LOCAL_VISIBILITY,
        ], true));

        $facts = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review']->facts;

        $this->assertNull($facts['outcomes']);
        $this->assertNull($facts['local_visibility']);
        $this->assertNotContains('outcomes', $facts['sections']);
        $this->assertNotContains('local_visibility', $facts['sections']);
    }

    public function test_monthly_review_page_and_history_render_without_ai_or_provider_calls(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 31);

        $review = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review'];

        $subscriptionsBefore = Subscription::query()->where('tenant_id', $tenant->id)->count();

        $this->setDashboardTenant($tenant, $user);
        $this->actingAs($user)
            ->get(MonthlyValueReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Monthly Greplio value review')
            ->assertSee('Needs you');

        $this->actingAs($user)
            ->get(MonthlyValueReviewResource::getUrl('index', [], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('August 2026');

        $this->actingAs($user)
            ->get(CustomerSummary::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Monthly Greplio value review');

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        $this->assertSame($subscriptionsBefore, Subscription::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_cross_tenant_monthly_review_access_is_denied(): void
    {
        [$tenantA, $userA, $locationA] = $this->liveTenantWithLocation();
        $review = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenantA, CarbonImmutable::parse('2026-08-15'), $userA, CarbonImmutable::parse('2026-09-01 08:00:00'))['review'];

        $tenantB = $this->createTenant();
        $tenantB->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => CarbonImmutable::parse('2026-06-01 09:00:00')->toDateTimeString(),
            'activation_completed_at' => CarbonImmutable::parse('2026-06-01 09:00:00')->toDateTimeString(),
        ]);
        $userB = $this->adminUserFor($tenantB);
        $this->activeLocation($tenantB, 'Other Location');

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
        $this->assertTrue($denied, 'Cross-tenant monthly review access must be denied.');

        $this->setDashboardTenant($tenantB, $userB);
        $this->assertFalse(
            MonthlyValueReviewResource::getEloquentQuery()->whereKey($review->id)->exists(),
            'The monthly review resource query must never expose another tenant review.',
        );

        $this->assertNotSame($tenantA->id, $tenantB->id);
        $this->assertNull($locationA->refresh()->tenant_id === $tenantB->id ? $locationA : null);
    }

    public function test_command_generates_for_live_tenants_without_customer_logins(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 31);

        $demo = $this->createTenant();
        $demo->update([
            'is_demo' => true,
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => CarbonImmutable::parse('2026-06-01 09:00:00')->toDateTimeString(),
            'activation_completed_at' => CarbonImmutable::parse('2026-06-01 09:00:00')->toDateTimeString(),
        ]);

        $this->artisan('greplio:monthly-value-review:run', [
            '--all-tenants' => true,
            '--now' => '2026-09-01 07:45:00',
        ])->assertExitCode(0);

        $this->assertSame(1, $this->monthlyRows($tenant)->count());
        $this->assertSame(0, $this->monthlyRows($demo)->count());
        $this->assertTrue($user->canAccessTenant($tenant));
        Http::assertNothingSent();
    }

    public function test_report_text_never_claims_fake_roi(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $this->seedSyncCoverage($tenant, $location, CarbonImmutable::parse('2026-08-01'), 31);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_risky' => true,
            'created_at' => CarbonImmutable::parse('2026-08-09 09:00:00'),
            'reviewed_at' => CarbonImmutable::parse('2026-08-09 09:00:00'),
        ]);

        $review = app(GreplioMonthlyValueReviewService::class)
            ->generateForMonth($tenant, CarbonImmutable::parse('2026-08-15'), $user, CarbonImmutable::parse('2026-09-01 08:00:00'))['review'];

        $lower = mb_strtolower((string) $review->summary_text);
        foreach (['revenue generated', 'money saved', 'customers won', 'sales generated', 'rankings improved', 'caused by greplio'] as $phrase) {
            $this->assertStringNotContainsString($phrase, $lower);
        }

        $this->setDashboardTenant($tenant, $user);
        $response = $this->actingAs($user)->get(MonthlyValueReviewResource::getUrl('view', ['record' => $review], true, 'dashboard', tenant: $tenant));
        $response->assertOk();
        $html = mb_strtolower($response->getContent());
        foreach (['revenue generated', 'money saved', 'customers won', 'sales generated', 'caused by greplio'] as $phrase) {
            $this->assertStringNotContainsString($phrase, $html);
        }

        // Internal jargon never appears in the report copy itself.
        foreach (['material_fingerprint', 'manager_reasoning', 'provider run', 'work item id', 'dataforseo'] as $jargon) {
            $this->assertStringNotContainsString($jargon, mb_strtolower((string) $review->summary_text));
        }
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function liveTenantWithLocation(string $timezone = 'UTC'): array
    {
        $tenant = $this->createTenant();
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => CarbonImmutable::parse('2026-06-01 09:00:00')->toDateTimeString(),
            'activation_completed_at' => CarbonImmutable::parse('2026-06-01 09:00:00')->toDateTimeString(),
        ]);
        $user = $this->adminUserFor($tenant);
        $location = $this->activeLocation($tenant, 'Test Location', $timezone);

        return [$tenant, $user, $location];
    }

    private function adminUserFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function activeLocation(Tenant $tenant, string $name = 'Test Location', string $timezone = 'UTC'): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Testville',
            'state' => 'TX',
            'country' => 'US',
            'timezone' => $timezone,
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }

    private function seedSyncCoverage(Tenant $tenant, Location $location, CarbonImmutable $monthStart, int $days): void
    {
        for ($day = 0; $day < $days; $day++) {
            $date = $monthStart->addDays($day)->setTime(4, 0);

            ReviewSyncRun::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'status' => ReviewSyncStatus::COMPLETED,
                'started_at' => $date,
                'finished_at' => $date->addMinutes(5),
            ]);
        }
    }

    /**
     * @return Builder<WeeklyReport>
     */
    private function monthlyRows(Tenant $tenant)
    {
        return WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', ReportPeriodType::MONTHLY_VALUE_REVIEW);
    }

    private function setDashboardTenant(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
