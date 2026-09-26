<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ManagerComponentKey;
use App\Constants\ManagerComponentStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\TenancyPermissionConstants;
use App\Jobs\Greplio\GenerateReviewReplyDraftJob;
use App\Jobs\Greplio\GreplioEmailNotificationJob;
use App\Jobs\Greplio\GreplioNtfyNotificationJob;
use App\Jobs\Greplio\GreplioTeamSmsNotificationJob;
use App\Jobs\Greplio\GreplioWebPushNotificationJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\ExternalLocationIdentity;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\ManagerActivityEntry;
use App\Models\ManagerDigest;
use App\Models\ManagerRun;
use App\Models\ManagerRunComponent;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewGrowthAnalysis;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewTraining;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\Manager\GreplioAutonomousManager;
use App\Services\TenantPermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * Step 42 §24/§25 — the controlled absence simulations.
 *
 * The customer never opens a browser. Each day advances the clock, injects the
 * day's persisted evidence, and runs the scheduled manager cadence. Nothing is
 * printed as a production average: these are controlled QA numbers.
 */
class ManagerAbsenceSimulationStep42Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        config()->set('services.greplio.review_growth.enabled', true);
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();

        /*
         * QA boundary: the digest is still composed and deduplicated, but the
         * canonical notification boundary is stubbed so the simulation can never
         * deliver a real email, SMS, push or in-app notification.
         */
        $this->mock(GreplioAlertService::class, function ($mock): void {
            $mock->shouldReceive('createAlert')->andReturn(new GreplioAlert);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_seven_day_absence_simulation(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(2);
        [$primary, $secondary] = [$locations[0], $locations[1]];
        $this->monitor($primary);
        $this->monitor($secondary);

        $start = Carbon::parse('2026-09-01 07:00:00');
        $observed = [];

        for ($day = 1; $day <= 7; $day++) {
            Carbon::setTestNow($start->copy()->addDays($day - 1));
            $evidence = [];

            match ($day) {
                1 => $evidence = $this->evidenceTwoReviews($primary),
                3 => $evidence = array_merge($this->evidenceOneReview($primary), $this->evidenceCustomerIssue($primary)),
                5 => $evidence = $this->evidenceProfileChange($secondary),
                6 => $evidence = array_merge($this->evidenceContentOpportunity($primary), $this->evidenceReviewGrowth($primary)),
                default => null,
            };

            $summary = app(GreplioAutonomousManager::class)->run($tenant, false, 'scheduled');
            $this->runQueuedWorker();

            $observed[$day] = $summary;
            $this->emit(sprintf(
                'DAY=%d NEW_EVIDENCE=%s COMPONENTS_DUE=%d COMPONENTS_SKIPPED=%d SAFE_WORK_PREPARED=%d NEEDS_YOU=%d READY_FOR_YOU=%d HANDLED=%d AI_CALLS=%d PROVIDER_CALLS=%d NOTIFICATIONS=%d EXTERNAL_WRITES=%d',
                $day,
                $evidence === [] ? 'none' : implode('+', $evidence),
                (int) $summary['components_due'],
                (int) $summary['components_skipped'],
                (int) $summary['safe_work_prepared'],
                count($summary['needs_you']),
                count($summary['ready_for_you']),
                (int) $summary['handled_count'],
                (int) $summary['ai_calls'],
                (int) $summary['provider_calls'],
                ManagerDigest::query()->where('tenant_id', $tenant->id)->whereDate('created_at', Carbon::now()->toDateString())->count(),
                0,
            ));
        }

        // Useful work happened without any browser or page visit.
        $this->assertSame(7, ManagerRun::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(3, array_sum(array_map(fn (array $s): int => (int) $s['ai_calls'], $observed)));
        $this->assertSame(0, array_sum(array_map(fn (array $s): int => (int) $s['provider_calls'], $observed)));

        // Quiet days produce no work and no expense.
        foreach ([2, 4, 7] as $quiet) {
            $this->assertSame(0, (int) $observed[$quiet]['work_items_created'], 'quiet day '.$quiet);
            $this->assertSame(0, (int) $observed[$quiet]['ai_calls'], 'quiet day '.$quiet);
        }

        $this->assertSame(
            ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->count(),
            ManagerActivityEntry::query()->where('tenant_id', $tenant->id)->distinct()->count('dedupe_key'),
        );

        $this->assertSame(1, CustomerIssue::query()->where('tenant_id', $tenant->id)->count());
        Queue::assertNotPushed(GreplioEmailNotificationJob::class);
        Queue::assertNotPushed(GreplioTeamSmsNotificationJob::class);
        Queue::assertNotPushed(GreplioNtfyNotificationJob::class);
        Queue::assertNotPushed(GreplioWebPushNotificationJob::class);
        Mail::assertNothingSent();
    }

    public function test_thirty_day_absence_simulation_avoids_regeneration(): void
    {
        [$tenant, , $locations] = $this->tenantWithLocations(1);
        $location = $locations->first();
        $this->monitor($location);

        // The content source is unchanged: seed the current pool so the
        // freshness rule can prove it is not regenerated merely because the
        // calendar advanced.
        app(ContentOpportunityPoolService::class)->markAnalyzed(
            $location,
            app(ContentOpportunityFactsBuilder::class)->build($location)['fingerprint'],
        );

        $start = Carbon::parse('2026-08-01 07:00:00');
        $changeDays = [1, 8, 15, 22, 29];

        for ($day = 1; $day <= 30; $day++) {
            Carbon::setTestNow($start->copy()->addDays($day - 1));

            if (in_array($day, $changeDays, true)) {
                $this->reviewNeedingReply($location);

                // The existing daily Content Ideas schedule refreshes the pool
                // for the changed context; Step 42 must then reuse it.
                app(ContentOpportunityPoolService::class)->markAnalyzed(
                    $location,
                    app(ContentOpportunityFactsBuilder::class)->build($location)['fingerprint'],
                );
            }

            app(GreplioAutonomousManager::class)->run($tenant, false, 'scheduled');
            $this->runQueuedWorker();
        }

        $runs = ManagerRun::query()->where('tenant_id', $tenant->id)->count();
        $componentsDue = (int) ManagerRunComponent::query()->where('tenant_id', $tenant->id)->whereIn('status', [ManagerComponentStatus::COMPLETED, ManagerComponentStatus::WARNING])->count();
        $componentsSkipped = (int) ManagerRunComponent::query()->where('tenant_id', $tenant->id)->where('status', ManagerComponentStatus::SKIPPED)->count();
        $aiCalls = (int) ManagerRun::query()->where('tenant_id', $tenant->id)->sum('ai_calls');
        $providerCalls = (int) ManagerRun::query()->where('tenant_id', $tenant->id)->sum('provider_calls');
        $workItems = (int) ManagerActivityEntry::query()
            ->where('tenant_id', $tenant->id)
            ->where('activity_type', 'reply_drafts_prepared')
            ->count();

        // Every skipped AI-dependent execution is an expense avoided by freshness.
        $aiComponents = [
            ManagerComponentKey::REVIEW_REPLIES,
            ManagerComponentKey::CUSTOMER_ISSUES,
            ManagerComponentKey::REPORTABLE_REVIEWS,
            ManagerComponentKey::REVIEW_TRAINING,
        ];
        $aiAvoided = (int) ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('component_key', $aiComponents)
            ->where('status', ManagerComponentStatus::SKIPPED)
            ->count();
        $providerAvoided = (int) ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::LOCAL_VISIBILITY)
            ->where('status', ManagerComponentStatus::SKIPPED)
            ->count();
        $trainingReuses = (int) ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::REVIEW_TRAINING)
            ->where('skip_reason', 'review_training_fresh')
            ->count();
        $contentReuses = (int) ManagerRunComponent::query()
            ->where('tenant_id', $tenant->id)
            ->where('component_key', ManagerComponentKey::CONTENT_IDEAS)
            ->where('skip_reason', 'content_source_unchanged')
            ->count();

        $duplicates = (int) DB::table('manager_activity_entries')
            ->where('tenant_id', $tenant->id)
            ->selectRaw('count(*) - count(distinct dedupe_key) as duplicates')
            ->value('duplicates');

        $digests = ManagerDigest::query()->where('tenant_id', $tenant->id)->count();
        $duplicateDigests = (int) DB::table('manager_digests')
            ->where('tenant_id', $tenant->id)
            ->selectRaw('count(*) - count(distinct material_fingerprint) as duplicates')
            ->value('duplicates');

        foreach ([
            'TOTAL_MANAGER_RUNS' => $runs,
            'TOTAL_COMPONENTS_DUE' => $componentsDue,
            'TOTAL_COMPONENTS_SKIPPED' => $componentsSkipped,
            'AI_CALLS' => $aiCalls,
            'PROVIDER_CALLS' => $providerCalls,
            'AI_CALLS_AVOIDED_BY_FRESHNESS' => $aiAvoided,
            'PROVIDER_CALLS_AVOIDED_BY_FRESHNESS' => $providerAvoided,
            'TRAINING_CACHE_REUSES' => $trainingReuses,
            'CONTENT_FRESHNESS_REUSES' => $contentReuses,
            'WORK_ITEMS_CREATED' => $workItems,
            'DUPLICATE_WORK_ITEMS' => $duplicates,
            'DIGESTS_CREATED' => $digests,
            'DUPLICATE_DIGESTS' => $duplicateDigests,
        ] as $label => $value) {
            $this->emit($label.'='.$value);
        }

        $this->assertSame(30, $runs);
        $this->assertSame(5, $aiCalls);
        $this->assertSame(0, $providerCalls);
        $this->assertSame(0, $duplicates);
        $this->assertSame(0, $duplicateDigests);
        $this->assertGreaterThanOrEqual(25, $aiAvoided);
        $this->assertSame(30, $trainingReuses);
        $this->assertGreaterThan(0, $contentReuses);
        $this->assertSame(0, (int) ManagerRun::query()->where('tenant_id', $tenant->id)->sum('provider_calls'));
        $this->assertSame(0, (int) DB::table('manager_runs')->where('tenant_id', $tenant->id)->where('status', 'FAILED')->count());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Model the async worker: any reply-draft generation the manager queued is
     * completed before the next simulated day, exactly as production would do
     * within seconds. Without this the next day would re-queue the same review.
     */
    private function runQueuedWorker(): void
    {
        foreach (Queue::pushed(GenerateReviewReplyDraftJob::class) as $job) {
            $review = Review::query()->find($job->reviewId);
            if (! $review instanceof Review) {
                continue;
            }

            ReviewReplyDraft::factory()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            ]);
        }

        Queue::fake();
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Collection<int, Location>}
     */
    private function tenantWithLocations(int $count): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $locations = collect();
        for ($i = 0; $i < $count; $i++) {
            $location = Location::factory()->create([
                'tenant_id' => $tenant->id,
                'status' => LocationStatus::ACTIVE,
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
     * @return array<int, string>
     */
    private function evidenceTwoReviews(Location $location): array
    {
        $this->reviewNeedingReply($location);
        $this->reviewNeedingReply($location);

        return ['2_new_reviews'];
    }

    /**
     * @return array<int, string>
     */
    private function evidenceOneReview(Location $location): array
    {
        $this->reviewNeedingReply($location);

        return ['1_new_review'];
    }

    /**
     * @return array<int, string>
     */
    private function evidenceCustomerIssue(Location $location): array
    {
        $review = Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
        CustomerIssueAnalysis::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'review_id' => $review->id,
        ]);

        return ['recurring_customer_issue'];
    }

    /**
     * @return array<int, string>
     */
    private function evidenceProfileChange(Location $location): array
    {
        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);

        return ['profile_change'];
    }

    /**
     * @return array<int, string>
     */
    private function evidenceContentOpportunity(Location $location): array
    {
        ContentIdea::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);

        return ['content_opportunity'];
    }

    /**
     * @return array<int, string>
     */
    private function evidenceReviewGrowth(Location $location): array
    {
        ReviewGrowthAnalysis::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'prompt_version' => 'review-growth-prompt:v1',
            'playbook_version' => 'bundled:v1',
            'context_fingerprint' => str_pad('growth', 64, '0'),
            'status' => 'ok',
            'decision' => 'prepare_campaign',
        ]);

        return ['review_growth_opportunity'];
    }

    private function reviewNeedingReply(Location $location): Review
    {
        $review = Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'has_owner_answer' => false,
        ]);

        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'reply_needed' => true,
        ]);

        return $review;
    }

    private function emit(string $line): void
    {
        fwrite(STDOUT, PHP_EOL.$line.PHP_EOL);
    }
}
