<?php

namespace Tests\Feature;

use App\Constants\GreplioOperationsActionType;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\LocationStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GrowthAndIssues;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Filament\Dashboard\Pages\TrustActivity;
use App\Models\BusinessIssue;
use App\Models\GreplioTrustRecord;
use App\Models\HqOperationsInitiative;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioAutonomyExecutor;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\Operations\GreplioOperationsActionService;
use App\Services\Greplio\Operations\GreplioTaskReminderService;
use App\Services\Greplio\Operations\HqOperationsInitiativeService;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/**
 * Step 11A — Multi-Location Operations Automation + Issue Resolution V1.
 *
 * Issue → action → owner → due date → remind → escalate → complete →
 * monitor customer signal → outcome, with BusinessIssue as source of truth,
 * deterministic completion criteria, windowed outcomes, resolution/reopen
 * lineage, cross-location initiatives, Trust Record events, NBA/HQ/Proof
 * integration, and render safety. No fake causation; all notifications
 * mocked; no live external sends.
 */
class GreplioOperationsIssueResolutionStep11ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.operations.due_business_days.high', 1);
        config()->set('services.greplio.operations.due_business_days.medium', 3);
        config()->set('services.greplio.operations.due_business_days.low', 7);
        config()->set('services.greplio.operations.due_soon_hours', 24);
        config()->set('services.greplio.operations.reminder_cooldown_hours', 24);
        config()->set('services.greplio.operations.outcome_window_days', 30);
        config()->set('services.greplio.operations.default_owner_user_id', 0);
        config()->set('services.greplio.autonomy.enabled', true);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── ISSUE → ACTION ──────────────────────────────────────

    public function test_recurring_issue_reuses_canonical_issue(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));

        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $first = BusinessIssue::query()->where('location_id', $location->id)->firstOrFail();
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $this->assertSame(1, BusinessIssue::query()->where('location_id', $location->id)->count());
        $this->assertSame((int) $first->id, (int) BusinessIssue::query()->where('location_id', $location->id)->first()->id);
    }

    public function test_deterministic_action_mapping(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(GreplioOperationsActionType::WAIT_TIME_INVESTIGATION, $task->action_type);
        $this->assertStringContainsString('ONE concrete operational change', (string) $task->description);
        $this->assertNotNull($task->metadata['completion_criterion']);
    }

    public function test_existing_active_action_deduped(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'cleanliness', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $this->assertSame(1, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_completed_action_allows_followup_only_when_evidence_warrants(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $issue = BusinessIssue::query()->where('location_id', $location->id)->firstOrFail();
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        app(GreplioOperationsActionService::class)->complete($tenant, $task, $user, 'Changed queue process.');

        // No new evidence → no follow-up action.
        $issue->refresh()->update(['action_resource_id' => null]);
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $this->assertSame(1, ReputationTask::query()->where('tenant_id', $tenant->id)->count());

        // Fresh material recurrence → follow-up action allowed.
        $issue->update(['status' => BusinessIssue::STATUS_OPEN, 'current_period_count' => 6, 'previous_period_count' => 1]);
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $this->assertGreaterThanOrEqual(2, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_task_provenance(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'pricing', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('business_issue', $task->source);
        $this->assertSame(GreplioOperationsActionService::PREPARED_BY, $task->prepared_by);
        $this->assertSame('business_issues', $task->source_manager);
    }

    public function test_task_linked_to_issue(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'food_quality', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame((int) $issue->id, (int) $task->business_issue_id);
        $this->assertSame('reputation_task', $issue->action_resource_type);
    }

    public function test_no_vague_unsupported_action(): void
    {
        $service = app(GreplioOperationsActionService::class);

        foreach (['wait_time', 'cleanliness', 'staff_behavior', 'appointment_delay', 'pricing', 'food_quality', 'unknown_theme'] as $theme) {
            $template = $service->templateFor($theme);
            $this->assertNotNull($template);
            $this->assertNotEmpty($template['instructions']);
            $this->assertNotEmpty($template['completion_criterion']);
        }
    }

    // ── ASSIGNMENT ──────────────────────────────────────────

    public function test_configured_owner_assigned(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $owner = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS]);
        config()->set('services.greplio.operations.default_owner_user_id', $owner->id);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame((int) $owner->id, (int) $task->assigned_to_user_id);
    }

    public function test_fallback_owner_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $manager = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS]);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $manager->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
        ]);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame((int) $manager->id, (int) $task->assigned_to_user_id);
    }

    public function test_tenant_admin_fallback_when_no_manager(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $admin = $this->adminFor($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame((int) $admin->id, (int) $task->assigned_to_user_id);
    }

    public function test_no_available_owner_safe(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN,
            'title' => 'Test task',
            'source' => 'business_issue',
        ]);

        $owner = app(GreplioOperationsActionService::class)->assign($tenant, $task);

        $this->assertNull($owner);
        $this->assertNull($task->refresh()->assigned_to_user_id);
    }

    // ── DUE DATE / SLA ──────────────────────────────────────

    public function test_severity_due_date_mapping(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC')); // Tuesday
        $tenant = $this->createTenant();
        $location = $this->location($tenant, 'TZ Venue');
        $location->update(['timezone' => 'UTC']);
        $service = app(GreplioOperationsActionService::class);

        $high = $service->dueDateFor($this->issueWithSeverity($tenant, $location, 'high', issueKey: 'theme:wait_time:high'));
        $medium = $service->dueDateFor($this->issueWithSeverity($tenant, $location, 'medium', issueKey: 'theme:wait_time:medium'));
        $low = $service->dueDateFor($this->issueWithSeverity($tenant, $location, 'low', issueKey: 'theme:wait_time:low'));

        $this->assertSame('2026-09-02', $high->toDateString()); // +1 business day
        $this->assertSame('2026-09-04', $medium->toDateString()); // +3 business days (skips Sat/Sun)
        $this->assertSame('2026-09-10', $low->toDateString()); // +7 business days
    }

    public function test_override_respected(): void
    {
        config()->set('services.greplio.operations.due_business_days.high', 5);
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $due = app(GreplioOperationsActionService::class)->dueDateFor($this->issueWithSeverity($tenant, $location, 'high'));
        $this->assertSame('2026-09-08', $due->toDateString()); // 5 business days from Tue
    }

    public function test_cancelled_action_no_reminder(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => ReputationTaskStatus::SKIPPED,
            'title' => 'Cancelled',
            'due_at' => now()->subDay(),
            'source' => 'business_issue',
        ]);

        $stats = app(GreplioTaskReminderService::class)->process(tenant: $tenant);

        $this->assertSame(0, $stats['overdue']);
        $this->assertDatabaseMissing('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::OVERDUE]);
    }

    // ── REMINDERS / ESCALATION ──────────────────────────────

    public function test_due_soon_and_overdue_reminders(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $admin = $this->adminFor($tenant);
        $dueSoon = ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Due soon', 'due_at' => now()->addHours(20), 'source' => 'business_issue', 'assigned_to_user_id' => $admin->id,
        ]);
        $dueToday = ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Due today', 'due_at' => now()->addHours(6), 'source' => 'business_issue', 'assigned_to_user_id' => $admin->id,
        ]);
        $overdue = ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Overdue', 'due_at' => now()->subDay(), 'source' => 'business_issue', 'assigned_to_user_id' => $admin->id,
        ]);

        $stats = app(GreplioTaskReminderService::class)->process(tenant: $tenant);

        $this->assertSame(1, $stats['due_soon']);
        $this->assertSame(1, $stats['due_today']);
        $this->assertSame(1, $stats['overdue']);
        $this->assertSame(ReputationTaskStatus::OVERDUE, $overdue->refresh()->status);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'resource_id' => $overdue->id, 'event_type' => GreplioTrustEventType::OVERDUE]);
    }

    public function test_no_reminder_spam(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Overdue', 'due_at' => now()->subDay(), 'source' => 'business_issue',
            'metadata' => ['last_reminded_at' => now()->subMinutes(30)->toISOString()],
        ]);

        $stats = app(GreplioTaskReminderService::class)->process(tenant: $tenant);

        $this->assertSame(1, $stats['skipped']);
        $this->assertSame(0, $stats['overdue']);
    }

    public function test_overdue_escalates_deterministically(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Critical overdue', 'due_at' => now()->subDays(3), 'source' => 'business_issue',
            'metadata' => ['priority' => 'high'],
        ]);

        app(GreplioTaskReminderService::class)->process(tenant: $tenant);

        $task->refresh();
        $this->assertTrue((bool) ($task->metadata['escalated'] ?? false));
        $this->assertSame(1, (int) ($task->metadata['escalation_level'] ?? 0));
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'resource_id' => $task->id, 'event_type' => GreplioTrustEventType::ESCALATED]);
    }

    public function test_repeated_scheduler_does_not_duplicate_escalation(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OVERDUE, 'title' => 'Overdue', 'due_at' => now()->subDays(3), 'source' => 'business_issue',
            'metadata' => ['priority' => 'high', 'escalated' => true, 'escalated_at' => now()->toISOString(), 'escalation_level' => 1],
        ]);

        $service = app(GreplioTaskReminderService::class);
        $service->process(tenant: $tenant);
        $service->process(tenant: $tenant);

        $this->assertSame(1, (int) $task->refresh()->metadata['escalation_level']);
    }

    // ── AUTONOMY ────────────────────────────────────────────

    public function test_safe_task_creation_auto_allowed(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Task', 'source' => 'business_issue',
        ]);

        $summary = app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(1, $summary['executed']);
        $this->assertSame(ReputationTaskStatus::OPEN, $task->refresh()->status);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::POLICY_AUTHORIZED]);
    }

    public function test_autonomy_never_marks_task_completed(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Task', 'source' => 'business_issue',
        ]);

        app(GreplioAutonomyExecutor::class)->run($tenant, [(int) $location->id]);

        $this->assertSame(0, ReputationTask::query()->where('tenant_id', $tenant->id)->where('status', ReputationTaskStatus::COMPLETED)->count());
        $this->assertDatabaseMissing('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::COMPLETED]);
    }

    // ── COMPLETION ──────────────────────────────────────────

    public function test_completion_recorded_and_issue_moves_to_monitoring(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();

        app(GreplioOperationsActionService::class)->complete($tenant, $task, $user, 'Changed queue process.', 'process_changed', ['changed' => 'queue']);

        $task->refresh();
        $issue->refresh();
        $this->assertSame(ReputationTaskStatus::COMPLETED, $task->status);
        $this->assertSame('process_changed', $task->completion_evidence_type);
        $this->assertSame(BusinessIssue::STATUS_MONITORING, $issue->status);
        $this->assertNotSame(BusinessIssue::STATUS_RESOLVED, $issue->status);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::COMPLETED]);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::MONITORING]);
    }

    public function test_completed_is_not_resolved(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();

        app(GreplioOperationsActionService::class)->complete($tenant, $task, $user, 'Done.');

        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(BusinessIssue::STATUS_MONITORING, $issue->status);
        $this->assertNull($issue->resolved_at);
    }

    // ── OUTCOMES ────────────────────────────────────────────

    public function test_awaiting_data_until_window_complete(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $issue->update(['action_prepared_at' => now()->subDays(5)]);
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        app(GreplioOperationsActionService::class)->complete($tenant, $task, $user, 'Done.');

        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $issue->refresh();
        $this->assertSame(BusinessIssue::OUTCOME_AWAITING_DATA, $issue->outcome_state);
        $this->assertSame(BusinessIssue::STATUS_MONITORING, $issue->status);
        $this->assertArrayHasKey('early_current_value', $issue->metadata);
    }

    public function test_improving_worsening_and_not_recurring_outcomes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $user = $this->adminFor($tenant);
        $service = app(GreplioOperationsActionService::class);

        // Improving: baseline 4, post-window current 1.
        $locA = $this->location($tenant, 'A');
        $issueA = $this->issueWithSeverity($tenant, $locA, 'medium', 'wait_time');
        $issueA->update(['action_prepared_at' => now()->subDays(40), 'previous_period_count' => 4, 'baseline_value' => 4]);
        $this->themedReviews($locA, 'wait_time', 1, now()->subDays(5));
        $taskA = $this->completedTask($tenant, $locA, $issueA, $user);
        $service->complete($tenant, $taskA, $user, 'Done.');

        // Worsening: baseline 2, post-window current 5.
        $locB = $this->location($tenant, 'B');
        $issueB = $this->issueWithSeverity($tenant, $locB, 'medium', 'cleanliness');
        $issueB->update(['action_prepared_at' => now()->subDays(40), 'previous_period_count' => 2, 'baseline_value' => 2]);
        $this->themedReviews($locB, 'cleanliness', 5, now()->subDays(5));
        $taskB = $this->completedTask($tenant, $locB, $issueB, $user);
        $service->complete($tenant, $taskB, $user, 'Done.');

        // Not recurring: baseline 3, post-window current 0.
        $locC = $this->location($tenant, 'C');
        $issueC = $this->issueWithSeverity($tenant, $locC, 'medium', 'wait_time');
        $issueC->update(['action_prepared_at' => now()->subDays(40), 'previous_period_count' => 3, 'baseline_value' => 3]);
        $taskC = $this->completedTask($tenant, $locC, $issueC, $user);
        $service->complete($tenant, $taskC, $user, 'Done.');

        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $locA->id, (int) $locB->id, (int) $locC->id]);

        $this->assertSame(BusinessIssue::OUTCOME_IMPROVING, $issueA->refresh()->outcome_state);
        $this->assertSame(BusinessIssue::STATUS_IMPROVING, $issueA->status);
        $this->assertSame(BusinessIssue::OUTCOME_WORSENING, $issueB->refresh()->outcome_state);
        $this->assertSame(BusinessIssue::OUTCOME_NOT_RECURRING, $issueC->refresh()->outcome_state);
        $this->assertSame(BusinessIssue::STATUS_RESOLVED, $issueC->status);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'resource_id' => $issueC->id, 'event_type' => GreplioTrustEventType::RESOLVED]);
    }

    public function test_issue_reopens_with_lineage_preserved(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $issue = $this->issueWithSeverity($tenant, $location, 'medium');
        $issue->update([
            'status' => BusinessIssue::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(10),
            'current_period_count' => 0,
        ]);
        $this->themedReviews($location, 'wait_time', 5, now()->subDays(2));

        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);

        $issue->refresh();
        $this->assertSame(BusinessIssue::STATUS_ACTION_PREPARED, $issue->status);
        $this->assertNull($issue->resolved_at);
        $this->assertNotNull($issue->metadata['previous_resolved_at']);
        $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'resource_id' => $issue->id, 'event_type' => GreplioTrustEventType::REOPENED]);
        $this->assertSame(1, ReputationTask::query()->where('tenant_id', $tenant->id)->count());
    }

    // ── HQ PATTERNS / INITIATIVES ───────────────────────────

    public function test_cross_location_pattern_initiative(): void
    {
        $tenant = $this->createTenant();
        $locA = $this->location($tenant, 'A');
        $locB = $this->location($tenant, 'B');
        $this->themedReviews($locA, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($locB, 'wait_time', 3, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $locA->id, (int) $locB->id]);

        $initiatives = app(HqOperationsInitiativeService::class)->refresh($tenant, [(int) $locA->id, (int) $locB->id]);

        $this->assertSame(1, $initiatives);
        $initiative = HqOperationsInitiative::query()->firstOrFail();
        $this->assertSame('wait_time', $initiative->issue_type);
        $this->assertCount(2, $initiative->affected_location_ids);
        $summary = app(HqOperationsInitiativeService::class)->outcomeSummary($tenant, $initiative);
        $this->assertSame(2, $summary['locations_affected']);
    }

    public function test_initiative_threshold_two_locations(): void
    {
        $tenant = $this->createTenant();
        $locA = $this->location($tenant, 'A');
        $this->themedReviews($locA, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $locA->id]);

        $created = app(HqOperationsInitiativeService::class)->refresh($tenant, [(int) $locA->id]);

        $this->assertSame(0, $created);
        $this->assertSame(0, HqOperationsInitiative::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_different_issues_not_merged(): void
    {
        $tenant = $this->createTenant();
        $locA = $this->location($tenant, 'A');
        $locB = $this->location($tenant, 'B');
        $this->themedReviews($locA, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($locB, 'cleanliness', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $locA->id, (int) $locB->id]);

        $patterns = app(HqOperationsInitiativeService::class)->patternsFor($tenant, [(int) $locA->id, (int) $locB->id]);

        $this->assertCount(0, $patterns); // each type appears at only 1 location
    }

    // ── NBA ─────────────────────────────────────────────────

    public function test_unassigned_action_enters_nba(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Unassigned action', 'source' => 'business_issue',
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('assign_operational_action', $nba['winner']['action_type']);
    }

    public function test_assigned_on_track_action_not_human_nba(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $admin = $this->adminFor($tenant);
        ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Assigned action', 'source' => 'business_issue',
            'assigned_to_user_id' => $admin->id, 'due_at' => now()->addDays(3),
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $admin);

        $this->assertNotSame('assign_operational_action', $nba['winner']['action_type'] ?? null);
        $this->assertNotSame('operational_action_overdue', $nba['winner']['action_type'] ?? null);
    }

    public function test_reputation_risk_outranks_operations(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'cleanliness', 6, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        ReputationTask::query()->create([
            'tenant_id' => $tenant->id, 'location_id' => $location->id,
            'status' => ReputationTaskStatus::OPEN, 'title' => 'Unassigned', 'source' => 'business_issue',
        ]);

        $nba = app(GreplioNextBestActionService::class)->determineFor($tenant, $this->adminFor($tenant));

        $this->assertNotSame('pursue_growth_opportunity', $nba['winner']['priority_class'] ?? '');
    }

    // ── TRUST / PROOF / HQ / RENDER ─────────────────────────

    public function test_trust_lifecycle_events(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $issue = BusinessIssue::query()->where('tenant_id', $tenant->id)->firstOrFail();
        app(GreplioOperationsActionService::class)->assign($tenant, $task);
        app(GreplioOperationsActionService::class)->complete($tenant, $task, $user, 'Done.');

        foreach ([
            GreplioTrustEventType::OBSERVED,
            GreplioTrustEventType::PREPARED,
            GreplioTrustEventType::ASSIGNED,
            GreplioTrustEventType::COMPLETED,
            GreplioTrustEventType::MONITORING,
        ] as $eventType) {
            $this->assertDatabaseHas('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => $eventType]);
        }

        $this->assertDatabaseMissing('greplio_trust_records', ['tenant_id' => $tenant->id, 'event_type' => GreplioTrustEventType::COMPLETED, 'actor_type' => GreplioTrustActorType::GREPLIO]);
        $json = GreplioTrustRecord::query()->where('tenant_id', $tenant->id)->get()->toJson();
        $this->assertStringNotContainsString('@example.com', $json);
    }

    public function test_proof_counts_factual_and_distinct(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $user = $this->adminFor($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $task = ReputationTask::query()->where('tenant_id', $tenant->id)->firstOrFail();
        app(GreplioOperationsActionService::class)->complete($tenant, $task, $user, 'Done.');

        $proof = app(GreplioProofOfValueService::class)->summaryFor($tenant)['operations'];

        $this->assertSame(1, $proof['actions_prepared']);
        $this->assertSame(1, $proof['actions_completed']);
        $this->assertSame(1, $proof['issues_monitoring']);
        $this->assertSame(0, $proof['issues_resolved']);
        $this->assertSame(0, $proof['actions_overdue']);
    }

    public function test_hq_exceptions_bounded(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        for ($i = 0; $i < 5; $i++) {
            ReputationTask::query()->create([
                'tenant_id' => $tenant->id, 'location_id' => $location->id,
                'status' => ReputationTaskStatus::OVERDUE, 'title' => 'Overdue '.$i, 'source' => 'business_issue',
            ]);
        }

        $hq = app(GreplioHqIntelligenceService::class)->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertLessThanOrEqual(8, count($hq['operations']['exceptions']));
        $this->assertGreaterThanOrEqual(1, $hq['operations']['exceptions_count']);
        $this->assertTrue($hq['operations']['no_operations_score']);
    }

    public function test_pages_render_zero_calls_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        app(BusinessIssueManagerService::class)->refresh($tenant, [(int) $location->id]);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $trustBefore = GreplioTrustRecord::query()->count();

        $growthHtml = (string) $this->get(GrowthAndIssues::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();
        $hqHtml = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();
        $trustHtml = (string) $this->get(TrustActivity::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Operational actions', $growthHtml);
        $this->assertStringContainsString('Operations', $hqHtml);
        $this->assertStringContainsString('Greplio activity', $trustHtml);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame($trustBefore, GreplioTrustRecord::query()->count());
    }

    // ── HELPERS ─────────────────────────────────────────────

    private function issueWithSeverity(Tenant $tenant, Location $location, string $severity, string $issueType = 'wait_time', ?string $issueKey = null): BusinessIssue
    {
        return BusinessIssue::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => $issueType,
            'issue_key' => $issueKey ?? 'theme:'.$issueType,
            'title' => 'Wait time complaints',
            'summary' => 'Recurring wait time mentions.',
            'source_type' => 'review_theme',
            'severity' => $severity,
            'status' => BusinessIssue::STATUS_ACTION_PREPARED,
            'current_period_count' => 4,
            'previous_period_count' => 1,
        ]);
    }

    private function completedTask(Tenant $tenant, Location $location, BusinessIssue $issue, User $user): ReputationTask
    {
        $task = ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'business_issue_id' => $issue->id,
            'status' => ReputationTaskStatus::COMPLETED,
            'title' => 'Completed action',
            'source' => 'business_issue',
            'source_key' => (string) $issue->id,
            'completed_at' => now(),
            'completed_by_user_id' => $user->id,
        ]);
        $issue->update([
            'action_resource_type' => 'reputation_task',
            'action_resource_id' => (int) $task->id,
            'action_prepared_at' => now()->subDays(40),
        ]);

        return $task;
    }

    private function themedReviews(Location $location, string $theme, int $count, Carbon $reviewedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            $review = Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 2,
                'reviewed_at' => $reviewedAt->copy()->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'sentiment' => 'negative',
                'complaint_categories' => [$theme],
                'analyzed_at' => now(),
            ]);
        }
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, ?string $name = null): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Test Venue',
            'city' => 'Testville',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }
}
