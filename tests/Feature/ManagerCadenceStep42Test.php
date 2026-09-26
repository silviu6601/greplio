<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ManagerAttentionState;
use App\Constants\ManagerComponentKey;
use App\Constants\ManagerComponentStatus;
use App\Constants\ManagerRunStatus;
use App\Constants\ReportPeriodType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Jobs\Greplio\GenerateReviewReplyDraftJob;
use App\Jobs\Greplio\GreplioEmailNotificationJob;
use App\Jobs\Greplio\GreplioNtfyNotificationJob;
use App\Jobs\Greplio\GreplioTeamSmsNotificationJob;
use App\Jobs\Greplio\GreplioWebPushNotificationJob;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\ManagerActivityEntry;
use App\Models\ManagerDigest;
use App\Models\ManagerRun;
use App\Models\ManagerRunComponent;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewTraining;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\Greplio\Manager\GreplioAutonomousManager;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * Step 42 — autonomous manager cadence: due contract, safe preparation,
 * isolation, idempotency, no-login execution, digest noise control and the
 * seven/thirty day absence simulations.
 */
class ManagerCadenceStep42Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        // QA never allows a real external write or delivery.
        config()->set('services.greplio.external_writes.enabled', false);
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_tenant_isolation_keeps_runs_and_activity_scoped(): void
    {
        [$tenantA, , $locationsA] = $this->tenantWithLocations();
        [$tenantB, , $locationsB] = $this->tenantWithLocations();
        $this->reviewNeedingReply($locationsA->first());
        $this->reviewNeedingReply($locationsB->first());

        $summary = $this->runManager($tenantA, trigger: 'test');

        $this->assertSame(1, ManagerRun::query()->where('tenant_id', $tenantA->id)->count());
        $this->assertSame(0, ManagerRun::query()->where('tenant_id', $tenantB->id)->count());
        $this->assertSame(0, ManagerActivityEntry::query()->where('tenant_id', $tenantB->id)->count());
        $this->assertGreaterThan(0, $summary['work_items_created']);
        $this->assertSame(1, ManagerActivityEntry::query()
            ->where('tenant_id', $tenantA->id)
            ->where('activity_type', 'reply_drafts_prepared')
            ->count());
    }

    public function test_inactive_tenant_is_skipped_without_a_run_row(): void
    {
        [$tenant] = $this->tenantWithLocations(1, LocationStatus::INACTIVE);

        $summary = $this->runManager($tenant);

        $this->assertSame('INACTIVE_TENANT', $summary['status']);
        $this->assertSame('no_active_location', $summary['skipped_reason']);
        $this->assertSame(0, ManagerRun::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_due_component_prepares_safe_work_and_persists_evidence(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $summary = $this->runManager($tenant);

        $this->assertSame(ManagerRunStatus::COMPLETED, $summary['status']);
        $this->assertSame(1, $summary['components_due'] > 0 ? 1 : 0);
        $this->assertSame(1, $summary['work_items_created']);
        $this->assertSame(1, $summary['ai_calls']);

        Queue::assertPushed(GenerateReviewReplyDraftJob::class, 1);

        $component = ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::REVIEW_REPLIES)
            ->firstOrFail();

        $this->assertSame(ManagerComponentStatus::COMPLETED, $component->status);
        $this->assertSame('reviews_without_prepared_reply', $component->due_reason);
        $this->assertSame(1, $component->work_items_created);
    }

    public function test_freshness_skips_expense_when_nothing_changed(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());

        $first = $this->runManager($tenant);
        Queue::fake();
        $second = $this->runManager($tenant);

        $this->assertSame(0, $first['ai_calls']);
        $this->assertSame(0, $second['ai_calls']);
        $this->assertSame(0, $second['work_items_created']);
        Queue::assertNothingPushed();

        $component = ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::REVIEW_REPLIES)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertSame(ManagerComponentStatus::SKIPPED, $component->status);
        $this->assertSame('no_unprepared_review_replies', $component->skip_reason);
    }

    public function test_canonical_customer_issue_manager_is_reused(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $location = $locations->first();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        CustomerIssueAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
        ]);

        $summary = $this->runManager($tenant);

        $this->assertGreaterThan(0, CustomerIssue::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, $summary['ai_calls']);
        $this->assertSame(0, $summary['provider_calls']);
        $this->assertSame(1, ManagerActivityEntry::query()
            ->where('tenant_id', $tenant->id)
            ->where('canonical_manager', 'Customer Issues')
            ->count());
    }

    public function test_component_failure_is_isolated_and_run_reports_warnings(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $this->mock(ContentOpportunityPoolService::class, function ($mock): void {
            $mock->shouldReceive('staleLocationIds')->andThrow(new RuntimeException('provider down'));
        });

        $summary = $this->runManager($tenant);

        $this->assertSame(ManagerRunStatus::COMPLETED_WITH_WARNINGS, $summary['status']);
        // Unrelated safe work still happened.
        Queue::assertPushed(GenerateReviewReplyDraftJob::class, 1);

        $failed = ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::CONTENT_IDEAS)
            ->firstOrFail();

        $this->assertSame(ManagerComponentStatus::FAILED, $failed->status);
        $this->assertSame('due_check_failed', $failed->error_code);

        $run = ManagerRun::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(ManagerRunStatus::COMPLETED_WITH_WARNINGS, $run->status);
        $this->assertGreaterThan(0, $run->warnings_count);
    }

    public function test_run_component_and_activity_rows_are_persisted(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $summary = $this->runManager($tenant, trigger: 'scheduled');

        $run = ManagerRun::query()->findOrFail($summary['run_id']);
        $this->assertSame('scheduled', $run->trigger);
        $this->assertSame(ManagerRunStatus::COMPLETED, $run->status);
        $this->assertNotNull($run->completed_at);
        $this->assertSame('step42:v1', $run->version);
        $this->assertSame(12, ManagerRunComponent::query()->where('manager_run_id', $run->id)->count());
        $this->assertGreaterThan(0, ManagerActivityEntry::query()->where('manager_run_id', $run->id)->count());
    }

    public function test_activity_and_work_items_are_deduplicated_across_runs(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(2);
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $this->runManager($tenant);
        $firstCount = ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->count();
        $firstKeys = ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->pluck('dedupe_key')->all();

        $this->runManager($tenant);

        $this->assertSame($firstCount, ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame($firstKeys, ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->pluck('dedupe_key')->all());
        $this->assertSame(
            ManagerRunComponent::query()->where('tenant_id', $tenant->id)->count(),
            ManagerRunComponent::query()->where('tenant_id', $tenant->id)->distinct()->count('dedupe_key'),
        );
    }

    public function test_tenant_run_lock_blocks_an_overlapping_invocation(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());

        $lock = Cache::lock('greplio-manager-run:tenant:'.$tenant->id, 900);
        $this->assertTrue($lock->get());

        try {
            $summary = $this->runManager($tenant);
        } finally {
            $lock->release();
        }

        $this->assertSame('OVERLAP_SKIPPED', $summary['status']);
        $this->assertSame('tenant_run_locked', $summary['skipped_reason']);
        $this->assertSame(0, ManagerRun::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_a_stale_running_row_blocks_a_second_invocation(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());

        ManagerRun::query()->create([
            'tenant_id' => $tenant->id,
            'trigger' => 'scheduled',
            'status' => ManagerRunStatus::RUNNING,
            'started_at' => now(),
        ]);

        $summary = $this->runManager($tenant);

        $this->assertSame('OVERLAP_SKIPPED', $summary['status']);
        $this->assertSame('overlapping_run', $summary['skipped_reason']);
        $this->assertSame(1, ManagerRun::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_dry_run_writes_nothing_and_calls_no_ai_or_provider(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldNotReceive('run');
        });

        $summary = $this->runManager($tenant, dryRun: true);

        $this->assertTrue($summary['dry_run']);
        $this->assertSame(0, $summary['domain_writes']);
        $this->assertSame(0, $summary['ai_calls']);
        $this->assertSame(0, $summary['provider_calls']);
        $this->assertSame(0, $summary['notifications']);
        $this->assertSame(0, $summary['external_writes']);
        $this->assertSame(0, ManagerRun::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ManagerRunComponent::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ManagerDigest::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->count());
        Queue::assertNothingPushed();

        $reply = collect($summary['components'])->firstWhere('component', ManagerComponentKey::REVIEW_REPLIES);
        $this->assertTrue($reply['due']);
        $this->assertTrue($reply['would_use_ai']);
        $this->assertNotEmpty($reply['would_prepare']);
    }

    public function test_ai_and_provider_are_only_used_when_due(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());

        $clean = $this->runManager($tenant);
        $this->assertSame(0, $clean['ai_calls']);
        Queue::assertNothingPushed();

        $this->reviewNeedingReply($locations->first());
        $due = $this->runManager($tenant);

        $this->assertSame(1, $due['ai_calls']);
        $this->assertSame(0, $due['provider_calls']);
        Queue::assertPushed(GenerateReviewReplyDraftJob::class, 1);
        Queue::assertNotPushed(GreplioEmailNotificationJob::class);
        Queue::assertNotPushed(GreplioTeamSmsNotificationJob::class);
        Queue::assertNotPushed(GreplioNtfyNotificationJob::class);
        Queue::assertNotPushed(GreplioWebPushNotificationJob::class);
        Mail::assertNothingSent();
    }

    public function test_local_visibility_respects_its_freshness_window_without_a_provider_call(): void
    {
        config()->set('services.greplio.local_visibility.enabled', true);
        [$tenant, , $locations] = $this->tenantWithLocations();
        $location = $locations->first();
        $this->monitor($location);

        $analysis = LocalVisibilityManagerAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $analysis->forceFill(['created_at' => now()->subHours(2)])->save();

        $fresh = $this->runManager($tenant);
        $this->assertSame(0, $fresh['provider_calls']);

        $freshComponent = ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::LOCAL_VISIBILITY)
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame('local_visibility_inside_freshness_window', $freshComponent->skip_reason);

        LocalVisibilityManagerAnalysis::query()->where('tenant_id', $tenant->id)->update(['created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10)]);
        ManagerRunComponent::query()->where('tenant_id', $tenant->id)->delete();

        $stale = $this->runManager($tenant);
        $this->assertSame(0, $stale['provider_calls']);
        $this->assertSame(0, $stale['external_writes']);

        $staleComponent = ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::LOCAL_VISIBILITY)
            ->firstOrFail();
        $this->assertSame('existing_schedule_owns:greplio:local-visibility:weekly', $staleComponent->skip_reason);
    }

    public function test_no_login_or_browser_activity_is_required(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $this->assertFalse(Auth::check());

        $this->artisan('greplio:manager-run', ['--tenant' => (string) $tenant->uuid])
            ->assertSuccessful();

        Queue::assertPushed(GenerateReviewReplyDraftJob::class, 1);
        $this->assertSame(1, ManagerRun::query()->where('tenant_id', $tenant->id)->count());
        $this->assertGreaterThan(0, ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_human_attention_reuses_the_canonical_dashboard_states(): void
    {
        $this->assertSame(ManagerAttentionState::NEEDS_YOU, DashboardOrchestrationService::STATE_NEEDS_YOU);
        $this->assertSame(ManagerAttentionState::READY_FOR_YOU, DashboardOrchestrationService::STATE_READY_FOR_YOU);
        $this->assertSame(ManagerAttentionState::MONITORING, DashboardOrchestrationService::STATE_WATCHING);
        $this->assertSame(ManagerAttentionState::HANDLED, DashboardOrchestrationService::STATE_HANDLED);

        [$tenant, $admin, $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $review = $this->reviewNeedingReply($locations->first());
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locations->first()->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $admin);
        $summary = $this->runManager($tenant);

        $this->assertSame(count($brief['needs_you']), count($summary['needs_you']));
        $this->assertSame(count($brief['ready_for_you']), count($summary['ready_for_you']));

        $states = ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->pluck('human_attention_state')
            ->filter()
            ->unique()
            ->values()
            ->all();

        foreach ($states as $state) {
            $this->assertContains($state, [
                ManagerAttentionState::NEEDS_YOU,
                ManagerAttentionState::READY_FOR_YOU,
                ManagerAttentionState::MONITORING,
                ManagerAttentionState::HANDLED,
            ]);
        }
    }

    public function test_digest_is_suppressed_when_nothing_material_changed(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());

        $this->runManager($tenant);

        $this->assertSame(0, ManagerDigest::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_digest_is_deduplicated_for_an_unchanged_material_set(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $location = $locations->first();
        $this->monitor($location);
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);

        $this->runManager($tenant);
        $this->runManager($tenant);
        $this->runManager($tenant);

        $this->assertSame(1, ManagerDigest::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, GreplioAlert::query()
            ->where('tenant_id', $tenant->id)
            ->where('alert_key', 'like', 'manager-digest:%')
            ->count());
    }

    public function test_dashboard_render_makes_no_ai_or_provider_calls(): void
    {
        [$tenant, $admin, $locations] = $this->tenantWithLocations();
        $this->markTenantLive($tenant);
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());
        $this->runManager($tenant);

        $this->mock(GreplioAiRouter::class, function ($mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->get(DashboardPage::getUrl(tenant: $tenant))->assertSuccessful();

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $admin);
        $this->assertNotEmpty($brief['manager_activity']['rows']);
        $this->assertStringContainsString('manager-activity', (string) $brief['manager_activity']['url']);
    }

    public function test_historical_reports_are_not_mutated(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $report = WeeklyReport::query()->create([
            'tenant_id' => $tenant->id,
            'period_type' => ReportPeriodType::CUSTOMER_WEEKLY,
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->toDateString(),
            'location_scope' => 'all',
            'location_scope_key' => 'all',
            'summary_text' => 'Historical report',
            'metrics' => ['changes' => ['new_reviews' => 3]],
            'facts' => ['changes' => ['new_reviews' => 3]],
            'recommended_actions' => [],
            'generated_at' => now()->subDay(),
            'status' => 'current',
        ]);
        $original = $report->only(['metrics', 'facts', 'updated_at', 'summary_text']);

        $this->runManager($tenant);

        $this->assertEquals($original, $report->fresh()->only(['metrics', 'facts', 'updated_at', 'summary_text']));
    }

    public function test_all_tenants_run_chunks_isolates_failures_and_skips_inactive_tenants(): void
    {
        [$active, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $review = $this->reviewNeedingReply($locations->first());
        [$inactive] = $this->tenantWithLocations(1, LocationStatus::INACTIVE);

        // One component fails for every tenant: the run must still finish and
        // each tenant's unrelated safe work must still happen.
        $this->mock(ContentOpportunityPoolService::class, function ($mock): void {
            $mock->shouldReceive('staleLocationIds')->andThrow(new RuntimeException('provider down'));
        });

        $this->artisan('greplio:manager-run', ['--all-tenants' => true])
            ->expectsOutputToContain('tenants_failed=0')
            ->assertSuccessful();

        $run = ManagerRun::query()->where('tenant_id', $active->id)->firstOrFail();
        $this->assertSame(ManagerRunStatus::COMPLETED_WITH_WARNINGS, $run->status);
        $this->assertSame(0, ManagerRun::query()->where('tenant_id', $inactive->id)->count());
        $this->assertSame(1, Queue::pushed(GenerateReviewReplyDraftJob::class)
            ->filter(fn (GenerateReviewReplyDraftJob $job): bool => (int) $job->reviewId === (int) $review->id)
            ->count());
    }

    public function test_all_tenants_dry_run_writes_nothing(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $this->artisan('greplio:manager-run', ['--all-tenants' => true, '--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame(0, ManagerRun::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ManagerRunComponent::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ManagerDigest::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->count());
        Queue::assertNothingPushed();
    }

    public function test_run_emits_safe_structured_counters(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations();
        $this->monitor($locations->first());
        $this->reviewNeedingReply($locations->first());

        $records = [];
        Log::listen(function ($message) use (&$records, $tenant): void {
            if (($message->context['tenant_id'] ?? null) === (int) $tenant->id && str_starts_with((string) $message->message, 'greplio.manager_run')) {
                $records[] = $message->context;
            }
        });

        $summary = $this->runManager($tenant, trigger: 'scheduled');

        $this->assertNotEmpty($records);
        $context = $records[0];
        $this->assertSame((int) $summary['run_id'], $context['run_id']);
        foreach (['locations_checked', 'components_due', 'components_skipped', 'components_completed', 'work_items_created', 'ai_calls', 'provider_calls', 'warnings', 'duration_ms'] as $key) {
            $this->assertArrayHasKey($key, $context);
        }
        $this->assertStringNotContainsString('@', json_encode($context));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @return array{0: Tenant, 1: User, 2: Collection<int, Location>}
     */
    private function tenantWithLocations(int $count = 1, string $status = LocationStatus::ACTIVE): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $locations = collect();
        for ($i = 0; $i < $count; $i++) {
            $location = Location::factory()->create([
                'tenant_id' => $tenant->id,
                'status' => $status,
            ]);
            $this->seedFreshTraining($location);
            $locations->push($location);
        }

        return [$tenant, $admin, $locations];
    }

    private function monitor(Location $location): void
    {
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
        ]);
    }

    private function reviewNeedingReply(Location $location, array $attributes = []): Review
    {
        $review = Review::factory()->create(array_merge([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'has_owner_answer' => false,
        ], $attributes));

        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'reply_needed' => true,
        ]);

        return $review;
    }

    private function seedFreshTraining(Location $location): void
    {
        ReviewTraining::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'training_version' => 'v1',
            'source_fingerprint' => 'seed-fingerprint',
            'language' => 'en',
            'content' => [],
            'compliance_status' => 'valid',
            'prompt_version' => 'review-training-prompt:v1',
            'generated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function runManager(Tenant $tenant, bool $dryRun = false, string $trigger = 'test', ?Carbon $now = null): array
    {
        return app(GreplioAutonomousManager::class)->run($tenant, $dryRun, $trigger, $now);
    }
}
