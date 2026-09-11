<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertType;
use App\Constants\GreplioCapability;
use App\Constants\GreplioGoLiveState;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReportLocationScope;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\CustomerSummary;
use App\Models\BusinessIssue;
use App\Models\GreplioAlert;
use App\Models\GreplioPortfolioRun;
use App\Models\GreplioTrustRecord;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerLifecycleService;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSuccessLoopService;
use App\Services\Greplio\CustomerSuccess\GreplioCustomerSummaryService;
use App\Services\Greplio\CustomerSuccess\GreplioOperationalHealthService;
use App\Services\Greplio\CustomerSuccess\GreplioStaleApprovalService;
use App\Services\Greplio\Demo\GreplioDemoBusinessService;
use App\Services\Greplio\Notifications\GreplioNotificationPolicyService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon as IlluminateCarbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class GreplioCustomerSuccessStep22ATest extends FeatureTest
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

    public function test_lifecycle_prefers_go_live_at_and_windows_map_to_age(): void
    {
        $tenant = $this->createTenant();
        $service = app(GreplioCustomerLifecycleService::class);

        $this->assertFalse($service->stateFor($tenant, CarbonImmutable::parse('2026-09-09'))['available']);

        $tenant->update(['go_live_at' => '2026-09-09 09:00:00', 'activation_completed_at' => '2026-09-01 09:00:00']);
        $day0 = $service->stateFor($tenant, CarbonImmutable::parse('2026-09-09 12:00:00'));
        $this->assertSame('DAY_0_1', $day0['window']);
        $this->assertSame('go_live_at', $day0['source']);
        $this->assertSame(0, $day0['age_days']);

        $day7 = $service->stateFor($tenant, CarbonImmutable::parse('2026-09-16 12:00:00'));
        $this->assertSame('DAY_2_7', $day7['window']);
        $day14 = $service->stateFor($tenant, CarbonImmutable::parse('2026-09-23 12:00:00'));
        $this->assertSame('DAY_8_14', $day14['window']);
        $day30 = $service->stateFor($tenant, CarbonImmutable::parse('2026-10-09 12:00:00'));
        $this->assertSame('DAY_15_30', $day30['window']);
        $day31 = $service->stateFor($tenant, CarbonImmutable::parse('2026-10-10 12:00:00'));
        $this->assertSame('ESTABLISHED', $day31['window']);

        $fallback = $this->createTenant();
        GreplioTrustRecord::factory()->create([
            'tenant_id' => $fallback->id,
            'event_type' => GreplioTrustEventType::ACTIVATION_COMPLETED,
            'occurred_at' => '2026-08-01 09:00:00',
        ]);
        $state = $service->stateFor($fallback, CarbonImmutable::parse('2026-09-09'));
        $this->assertTrue($state['available']);
        $this->assertSame('trust_record', $state['source']);
        $this->assertSame(39, $state['age_days']);
    }

    public function test_weekly_brief_persisted_and_unchanged_rerun_is_free(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $tenant->update(['go_live_at' => now()->subDays(3)->toDateTimeString()]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'is_answered' => false,
            'created_at' => now()->subDay(),
            'reviewed_at' => now()->subDay(),
        ]);

        $service = app(GreplioCustomerSummaryService::class);
        $first = $service->generateWeeklyBrief($tenant, $user);

        $this->assertSame('created', $first['status']);
        $this->assertSame(0, $first['ai_calls']);
        $brief = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY)
            ->firstOrFail();
        $this->assertSame(1, $brief->facts['changes']['important_new_reviews']);
        $this->assertNotNull($brief->material_fingerprint);

        $second = $service->generateWeeklyBrief($tenant, $user);
        $this->assertSame('unchanged', $second['status']);
        $this->assertFalse($second['notification_created']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY)
            ->count());
    }

    /**
     * Step 22A: the first-month windows use a rolling week-to-date period, so
     * a later daily run in the same week must update the existing brief
     * instead of creating a second canonical brief for that week.
     */
    public function test_same_week_daily_runs_keep_one_canonical_brief(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $goLive = CarbonImmutable::parse('2026-08-01 09:00:00');
        $tenant->update([
            'go_live_at' => $goLive->toDateTimeString(),
            'activation_completed_at' => $goLive->toDateTimeString(),
        ]);
        $service = app(GreplioCustomerSummaryService::class);

        Carbon::setTestNow($goLive->addDays(2)->setTime(8, 0));
        $first = $service->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance(now()));
        $this->assertSame('created', $first['status']);
        $alertsAfterFirstRun = GreplioAlert::query()->where('tenant_id', $tenant->id)->count();

        Carbon::setTestNow($goLive->addDays(3)->setTime(8, 0));
        $second = $service->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance(now()));

        $this->assertSame('unchanged', $second['status']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertFalse($second['notification_created']);
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY)
            ->count());
        $this->assertSame($alertsAfterFirstRun, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(
            $goLive->addDays(3)->toDateString(),
            $second['brief']->fresh()->period_end->toDateString()
        );
        Http::assertNothingSent();
    }

    /**
     * Step 22A: briefs persisted before the stable week identity existed (one
     * row per daily run because period_end was part of the key) are kept as
     * history but consolidated to one current canonical brief.
     */
    public function test_legacy_duplicate_week_rows_consolidate_to_one_current_brief(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocation();
        $goLive = CarbonImmutable::parse('2026-08-01 09:00:00');
        $tenant->update([
            'go_live_at' => $goLive->toDateTimeString(),
            'activation_completed_at' => $goLive->toDateTimeString(),
        ]);
        $service = app(GreplioCustomerSummaryService::class);

        Carbon::setTestNow($goLive->addDays(3)->setTime(8, 0));
        $first = $service->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance(now()));
        $this->assertSame('created', $first['status']);

        // The pre-fix code created a second row for the same week on the next
        // daily run because period_end was part of the brief identity.
        Carbon::setTestNow($goLive->addDays(4)->setTime(7, 30));
        $legacy = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => GreplioCustomerSummaryService::KIND_WEEKLY,
            'period_start' => $first['brief']->period_start->toDateString(),
            'period_end' => $goLive->addDays(4)->toDateString(),
            'location_scope' => ReportLocationScope::ALL,
            'location_scope_key' => ReportLocationScope::ALL,
            'summary_text' => 'legacy duplicate',
            'metrics' => [],
            'facts' => [],
            'recommended_actions' => [],
            'generated_at' => now(),
            'material_fingerprint' => $first['brief']->material_fingerprint,
            'lifecycle_window' => $first['brief']->lifecycle_window,
            'status' => 'current',
            'ai_used' => false,
        ]);

        Carbon::setTestNow($goLive->addDays(4)->setTime(8, 0));
        $second = $service->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance(now()));

        $weeklyRows = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY);

        $this->assertSame('unchanged', $second['status']);
        $this->assertSame($legacy->id, $second['brief']->id);
        $this->assertSame(2, (clone $weeklyRows)->count());
        $this->assertSame(1, (clone $weeklyRows)->where('status', 'current')->count());
        $this->assertSame('superseded', WeeklyReport::query()->findOrFail($first['brief']->id)->status);
        $this->assertSame($goLive->addDays(4)->toDateString(), $second['brief']->fresh()->period_end->toDateString());

        // The next daily run keeps the same canonical row and only advances the
        // week-to-date window.
        Carbon::setTestNow($goLive->addDays(5)->setTime(8, 0));
        $third = $service->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance(now()));

        $this->assertSame('unchanged', $third['status']);
        $this->assertSame($legacy->id, $third['brief']->id);
        $this->assertSame(2, (clone $weeklyRows)->count());
        $this->assertSame(1, (clone $weeklyRows)->where('status', 'current')->count());
        $this->assertSame($goLive->addDays(5)->toDateString(), $third['brief']->fresh()->period_end->toDateString());
    }

    public function test_material_change_updates_brief_and_creates_single_alert(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $tenant->update(['go_live_at' => now()->subDays(3)->toDateTimeString()]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'created_at' => now()->subDay(),
            'reviewed_at' => now()->subDay(),
        ]);
        $service = app(GreplioCustomerSummaryService::class);
        $service->generateWeeklyBrief($tenant, $user);
        $alertsBefore = GreplioAlert::query()->where('tenant_id', $tenant->id)->count();

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_risky' => true,
            'created_at' => now(),
            'reviewed_at' => now(),
        ]);
        $changed = $service->generateWeeklyBrief($tenant, $user);

        $this->assertSame('updated', $changed['status']);
        $this->assertSame($alertsBefore + 1, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());

        $again = $service->generateWeeklyBrief($tenant, $user);
        $this->assertSame('unchanged', $again['status']);
        $this->assertFalse($again['notification_created']);
        $this->assertSame($alertsBefore + 1, GreplioAlert::query()->where('tenant_id', $tenant->id)->count());
        Http::assertNothingSent();
    }

    public function test_first_month_summary_only_when_day_30_reached(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocation();
        $tenant->update(['go_live_at' => now()->subDays(29)->toDateTimeString()]);
        $service = app(GreplioCustomerSummaryService::class);

        $skipped = $service->generateFirstMonthSummary($tenant, $user);
        $this->assertSame('skipped', $skipped['status']);
        $this->assertSame(0, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_FIRST_MONTH)
            ->count());

        $tenant->update(['go_live_at' => now()->subDays(30)->toDateTimeString()]);
        $created = $service->generateFirstMonthSummary($tenant, $user);
        $this->assertSame('created', $created['status']);
        $this->assertSame(1, WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_FIRST_MONTH)
            ->count());

        $second = $service->generateFirstMonthSummary($tenant, $user);
        $this->assertSame('unchanged', $second['status']);
    }

    public function test_stale_approvals_exclude_completed_and_detect_waiting_work(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'created_at' => now()->subDays(5),
            'reviewed_at' => now()->subDays(5),
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'created_at' => now()->subDays(4),
        ]);
        $secondReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'created_at' => now()->subDays(4),
            'reviewed_at' => now()->subDays(4),
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $secondReview->id,
            'status' => ReviewReplyDraftStatus::APPROVED,
            'approved_at' => now()->subDay(),
            'created_at' => now()->subDays(4),
        ]);

        $items = app(GreplioStaleApprovalService::class)->staleItems($tenant, [(int) $location->id]);

        $this->assertCount(1, $items);
        $this->assertSame('review_reply_approval', $items[0]['type']);
        $this->assertSame('important', $items[0]['severity']);
        $this->assertGreaterThanOrEqual(3, $items[0]['waiting_days']);
    }

    public function test_operational_health_is_separate_from_business_health(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'completed',
            'started_at' => now()->subHours(50),
            'finished_at' => now()->subHours(49),
        ]);
        GreplioPortfolioRun::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed_with_failures',
            'started_at' => now()->subHours(2),
            'completed_at' => now()->subHours(1),
            'failures' => 1,
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'created_at' => now(),
            'reviewed_at' => now(),
        ]);

        $health = app(GreplioOperationalHealthService::class)->healthFor($tenant, [(int) $location->id]);
        $states = collect($health['operational'])->pluck('state')->all();

        $this->assertContains('attention', $states);
        $this->assertContains('critical', $states);
        $this->assertTrue($health['business_health']['separate']);
        $this->assertSame('separate', $health['business_health']['separate'] ? 'separate' : 'mixed');

        $loop = app(GreplioCustomerSuccessLoopService::class)->stateFor($tenant, $user);
        $this->assertNotEmpty($loop['operational_health']['attention_items']);
        $this->assertNotEmpty($loop['needs_you']);
    }

    public function test_single_and_multi_location_facts_are_distinct(): void
    {
        [$singleTenant, $singleUser] = $this->liveTenantWithLocation();
        $singleTenant->update(['go_live_at' => now()->subDays(2)->toDateTimeString()]);
        $single = app(GreplioCustomerSummaryService::class)->generateWeeklyBrief($singleTenant, $singleUser);
        $this->assertTrue((bool) $single['brief']->facts['single_location']);
        $this->assertSame(1, $single['brief']->facts['location_count']);

        $multiTenant = $this->createTenant();
        $multiTenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(2)->toDateTimeString(),
        ]);
        $multiUser = $this->adminUserFor($multiTenant);
        Location::factory()->create(['tenant_id' => $multiTenant->id, 'status' => LocationStatus::ACTIVE]);
        Location::factory()->create(['tenant_id' => $multiTenant->id, 'status' => LocationStatus::ACTIVE]);

        $multi = app(GreplioCustomerSummaryService::class)->generateWeeklyBrief($multiTenant, $multiUser);
        $this->assertFalse((bool) $multi['brief']->facts['single_location']);
        $this->assertSame(2, $multi['brief']->facts['location_count']);
    }

    public function test_demo_summaries_are_sample_only_and_never_notify(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);

        $weekly = WeeklyReport::query()
            ->where('tenant_id', $demo->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY)
            ->first();
        $month = WeeklyReport::query()
            ->where('tenant_id', $demo->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_FIRST_MONTH)
            ->first();

        $this->assertNotNull($weekly);
        $this->assertNotNull($month);
        $this->assertTrue((bool) ($month->facts['sample_data'] ?? false));
        $this->assertStringContainsString('Sample', $month->summary_text);
        $this->assertSame(0, GreplioAlert::query()->where('tenant_id', $demo->id)->where('alert_type', GreplioAlertType::WEEKLY_REPORT)->count());
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_customer_absence_full_30_day_fixture_without_page_visits(): void
    {
        $tenant = $this->createTenant();
        $goLive = CarbonImmutable::parse('2026-08-01 09:00:00');
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => $goLive->toDateTimeString(),
            'activation_completed_at' => $goLive->toDateTimeString(),
        ]);
        $user = $this->adminUserFor($tenant);
        $location = $this->activeLocation($tenant);
        $service = app(GreplioCustomerSummaryService::class);

        // Day 2 — important review arrives while the customer is away.
        Carbon::setTestNow($goLive->addDays(2)->setTime(11, 0));
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'is_answered' => false,
            'created_at' => now(),
            'reviewed_at' => now(),
        ]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'completed',
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        // Day 4 — reply prepared automatically.
        Carbon::setTestNow($goLive->addDays(4)->setTime(10, 0));
        $draft = ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'created_at' => now(),
        ]);

        // Day 6 — reply approved/completed internally.
        Carbon::setTestNow($goLive->addDays(6)->setTime(10, 0));
        $draft->update(['status' => ReviewReplyDraftStatus::APPROVED, 'approved_at' => now()]);

        // Day 7 acceptance — jobs still run with zero customer logins.
        Carbon::setTestNow($goLive->addDays(7)->setTime(8, 0));
        $week1 = $service->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance(now()));
        $this->assertSame('created', $week1['status']);
        $day7Brief = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY)
            ->firstOrFail();
        $this->assertSame(1, $day7Brief->facts['changes']['important_new_reviews']);
        $staleAtDay7 = app(GreplioStaleApprovalService::class)->staleItems($tenant, [(int) $location->id], CarbonImmutable::instance(now()));
        // The prepared reply was approved internally on day 6, so it is not
        // stale and nothing is left waiting for the customer at day 7.
        $this->assertEmpty($staleAtDay7);
        $this->assertSame(1, $day7Brief->facts['prepared']['replies_completed']);

        // Day 8 — profile issue appears.
        Carbon::setTestNow($goLive->addDays(8)->setTime(10, 0));
        $issue = BusinessIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'profile_completeness',
            'issue_key' => 'profile_completeness',
            'status' => BusinessIssue::STATUS_OPEN,
            'created_at' => now(),
            'first_observed_at' => now(),
        ]);
        ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN,
            'created_at' => now(),
        ]);

        // Day 12 — issue resolved and task completed.
        Carbon::setTestNow($goLive->addDays(12)->setTime(10, 0));
        $issue->update(['status' => BusinessIssue::STATUS_RESOLVED, 'resolved_at' => now()]);
        ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', ReputationTaskStatus::OPEN)
            ->update(['status' => ReputationTaskStatus::COMPLETED, 'completed_at' => now()]);

        // Day 14 acceptance — week-two brief reflects resolved work, no causality claim.
        Carbon::setTestNow($goLive->addDays(14)->setTime(8, 0));
        $week2 = $service->generateWeeklyBrief($tenant, $user, now: CarbonImmutable::instance(now()));
        $this->assertSame('created', $week2['status']);
        $this->assertSame(0, $week2['brief']->facts['open_state']['issues_open']);
        $this->assertSame('not_claimed', $week2['brief']->facts['outcomes']['causality']);

        // Day 15 — Google Post prepared.
        Carbon::setTestNow($goLive->addDays(15)->setTime(10, 0));
        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'ready',
            'status' => 'ready',
            'created_at' => now(),
        ]);

        // Day 18 — post reaches a completed/published-equivalent TEST state.
        Carbon::setTestNow($goLive->addDays(18)->setTime(10, 0));
        $post->update([
            'publish_status' => 'published',
            'published_at' => now(),
            'provider_confirmed_at' => now(),
        ]);

        // Day 30 — first-month summary persisted from backend work only.
        Carbon::setTestNow($goLive->addDays(30)->setTime(8, 0));
        $month = $service->generateFirstMonthSummary($tenant, $user, now: CarbonImmutable::instance(now()));
        $this->assertSame('created', $month['status']);
        $summary = $month['brief'];
        $facts = $summary->facts;

        $this->assertSame(1, $facts['changes']['important_new_reviews']);
        $this->assertSame(1, $facts['prepared']['reply_drafts']);
        $this->assertSame(1, $facts['prepared']['replies_completed']);
        $this->assertSame(1, $facts['prepared']['issues_found']);
        $this->assertSame(1, $facts['prepared']['issues_resolved']);
        $this->assertSame(1, $facts['prepared']['google_post_drafts']);
        $this->assertSame(1, $facts['prepared']['google_posts_published']);
        $this->assertSame(1, $facts['prepared']['tasks_created']);
        $this->assertSame(1, $facts['prepared']['tasks_completed']);
        $this->assertSame(0, $facts['open_state']['issues_open']);

        $lower = mb_strtolower($summary->summary_text);
        $this->assertStringNotContainsString('revenue', $lower);
        $this->assertStringNotContainsString('money saved', $lower);
        $this->assertStringNotContainsString('customers won', $lower);
        $this->assertStringNotContainsString('caused by greplio', $lower);
        $this->assertStringNotContainsString('led to', $lower);
        $this->assertStringNotContainsString('attributable to', $lower);

        // The customer only appears when the month summary page is finally
        // opened; the summary existed before that page render.
        $this->setDashboardTenant($tenant, $user);
        $this->actingAs($user)
            ->get(CustomerSummary::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('First month with Greplio')
            ->assertSee('resolved and stable', false);
    }

    public function test_page_render_makes_zero_ai_provider_calls_and_billing_stays_untouched(): void
    {
        [$tenant, $user, $location] = $this->liveTenantWithLocation();
        $tenant->update(['go_live_at' => now()->subDays(2)->toDateTimeString()]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'created_at' => now()->subHours(2),
            'reviewed_at' => now()->subHours(2),
        ]);
        app(GreplioCustomerSummaryService::class)->generateWeeklyBrief($tenant, $user);
        $subscriptionsBefore = Subscription::query()->where('tenant_id', $tenant->id)->count();

        $this->setDashboardTenant($tenant, $user);
        $this->actingAs($user)
            ->get(CustomerSummary::getUrl([], true, 'dashboard', tenant: $tenant))
            ->assertOk()
            ->assertSee('Weekly Greplio brief');

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        $this->assertSame($subscriptionsBefore, Subscription::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_entitlement_aware_sections_are_omitted_when_locked(): void
    {
        [$tenant, $user] = $this->liveTenantWithLocation();
        $tenant->update(['go_live_at' => now()->subDays(2)->toDateTimeString()]);

        $mock = $this->mock(GreplioEntitlementService::class);
        $mock->shouldReceive('canUse')->andReturnUsing(fn ($t, string $capability): bool => ! in_array($capability, [
            GreplioCapability::OUTCOME_INTELLIGENCE,
            GreplioCapability::LOCAL_VISIBILITY,
        ], true));

        $brief = app(GreplioCustomerSummaryService::class)->generateWeeklyBrief($tenant, $user);

        $this->assertArrayNotHasKey('outcomes', $brief['brief']->facts);
        $this->assertArrayNotHasKey('visibility', $brief['brief']->facts);
    }

    public function test_quiet_hours_and_critical_bypass_policy(): void
    {
        [$tenant] = $this->liveTenantWithLocation();
        $policy = app(GreplioNotificationPolicyService::class);

        $quiet = $policy->quietHours($tenant, null, 'info', IlluminateCarbon::parse('2026-09-09 23:30:00'));
        $this->assertFalse($quiet['allowed']);
        $this->assertSame('quiet_hours', $quiet['reason']);

        $bypass = $policy->quietHours($tenant, null, 'critical', IlluminateCarbon::parse('2026-09-09 23:30:00'));
        $this->assertTrue($bypass['allowed']);
        $this->assertSame('critical_bypass', $bypass['reason']);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function liveTenantWithLocation(): array
    {
        $tenant = $this->createTenant();
        $tenant->update([
            'go_live_state' => GreplioGoLiveState::LIVE,
            'go_live_at' => now()->subDays(1)->toDateTimeString(),
            'activation_completed_at' => now()->subDays(1)->toDateTimeString(),
        ]);
        $user = $this->adminUserFor($tenant);
        $location = $this->activeLocation($tenant);

        return [$tenant, $user, $location];
    }

    private function adminUserFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function activeLocation(Tenant $tenant): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Test Location',
            'city' => 'Testville',
            'state' => 'TX',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }

    private function setDashboardTenant(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
