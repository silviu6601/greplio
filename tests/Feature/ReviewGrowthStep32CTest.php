<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Constants\LocationStatus;
use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Review;
use App\Models\ReviewGrowthAnalysis;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthDataSufficiency;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthEvidenceBuilder;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthManagerService;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthManagerValidator;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthOpportunityGate;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthPlaybook;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthPreparedWorkPlanner;
use App\Services\TenantPermissionService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\File;
use Mockery;

/**
 * Step 32C — focused coverage for the Review Growth Manager shadow intelligence.
 *
 * Every test must prove that Greplio prefers doing nothing, never invents
 * facts, never gates reviews, never selects customers by sentiment, and never
 * touches production campaign/sending behaviour.
 */
class ReviewGrowthStep32CTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function actor(float $rating = 4.6, int $reviews = 400, int $recentReviews = 6): array
    {
        config()->set('services.greplio.review_growth.manager.stale_profile_days', 3650);

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Evidence Bar',
            'status' => LocationStatus::ACTIVE,
            'city' => 'New York',
        ]);

        BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviews,
            'primary_category' => 'bar',
            'synced_at' => now(),
        ]);

        /*
         * Review rows are recent activity only — never the owner rating source.
         * They are spread over months so the deterministic history-span rule
         * (minimum review history) is satisfied.
         */
        for ($i = 0; $i < $recentReviews; $i++) {
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 1,
                'reviewed_at' => now()->subDays($i * 30 + 1),
            ]);
        }

        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);

        return [$tenant, $user, $location];
    }

    private function addRecurringCompetitors(Location $location, float $rating = 4.9, int $reviews = 1500, int $occurrences = 4): void
    {
        $term = LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => 'review growth probe',
            'source_type' => 'manual',
            'is_active' => true,
        ]);

        for ($i = 0; $i < $occurrences; $i++) {
            $snapshot = LocationVisibilitySnapshot::factory()->forTerm($term)->create([
                'searched_at' => now()->subDays($i),
                'status' => 'success',
            ]);

            LocationVisibilityResult::factory()->create([
                'snapshot_id' => $snapshot->id,
                'position' => 2,
                'business_name' => 'Recurring Rival',
                'rating_value' => $rating,
                'votes_count' => $reviews,
                'is_target' => false,
            ]);
        }
    }

    private function addEligibleCustomer(Location $location, string $email = 'consented@example.test'): ReviewRequestRecipient
    {
        return ReviewRequestRecipient::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'email' => $email,
            'email_consent' => true,
            'consented_at' => now(),
        ]);
    }

    private function manager(): ReviewGrowthManagerService
    {
        return app(ReviewGrowthManagerService::class);
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function fakeRouter(array $output): void
    {
        $result = new GreplioAiResult(
            task: 'review_growth_manager',
            provider: 'deepseek',
            model: 'deepseek-v4-pro',
            protocol: 'responses',
            content: (string) json_encode($output),
            structured: $output,
            requestId: 'test-request',
            inputTokens: 100,
            outputTokens: 200,
            reasoningTokens: 50,
            latencyMs: 12.5,
        );

        $mock = Mockery::mock(GreplioAiRouter::class);
        $mock->shouldReceive('run')->andReturn($result);
        app()->instance(GreplioAiRouter::class, $mock);
    }

    /**
     * @return array<string, mixed>
     */
    private function aiOutput(array $overrides = []): array
    {
        return array_merge([
            'decision' => 'PREPARE_REVIEW_CAMPAIGN',
            'reason_summary' => 'Recent review flow is weaker than the previous period.',
            'evidence_refs' => ['reviews.reviews_last_30d', 'reviews.previous_90d', 'audience.eligible_email'],
            'customer_message' => 'Would you share honest feedback about your recent visit?',
            'recommended_channel' => 'email',
            'suggested_campaign_goal' => 'Ask recent customers for honest feedback.',
            'verification_plan' => [
                'what_will_be_compared' => 'New reviews and the verified rating after the campaign.',
                'windows_days' => [30, 60, 90],
                'recheck_after_days' => 30,
            ],
            'confidence_basis' => 'Two review windows compared with observed competitor evidence.',
            'message_assessment' => [
                'existing_default_adequate' => true,
                'proposed_message' => null,
                'why' => 'The approved default template already asks for honest feedback.',
            ],
        ], $overrides);
    }

    public function test_owner_rating_and_review_count_come_from_the_verified_profile_snapshot(): void
    {
        [$tenant, , $location] = $this->actor(rating: 4.2, reviews: 321, recentReviews: 9);

        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);

        $this->assertSame(4.2, $packet['profile']['rating']);
        $this->assertSame(321, $packet['profile']['total_reviews']);
        $this->assertSame('business_profile_snapshot.latest', $packet['profile']['source']);
        $this->assertStringContainsString('recent_activity_only', $packet['reviews']['source']);

        /* The nine 1-star rows must never move the owner rating. */
        $this->assertSame(1.0, (float) Review::query()->where('location_id', $location->id)->avg('rating'));
        $this->assertSame(4.2, $packet['profile']['rating']);
        $this->assertSame(9, $packet['reviews']['history_rows']);
    }

    public function test_deterministic_evidence_calculations_are_auditable(): void
    {
        [$tenant, , $location] = $this->actor(rating: 4.4, reviews: 120, recentReviews: 0);

        Review::query()->where('location_id', $location->id)->delete();

        foreach ([5 => 10, 20 => 5, 100 => 20] as $daysAgo => $count) {
            for ($i = 0; $i < $count; $i++) {
                Review::factory()->create([
                    'tenant_id' => $tenant->id,
                    'location_id' => $location->id,
                    'rating' => 4,
                    'reviewed_at' => now()->subDays($daysAgo),
                ]);
            }
        }

        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);

        $this->assertSame(15, $packet['reviews']['reviews_last_30d']);
        $this->assertSame(20, $packet['reviews']['previous_90d']);
        $this->assertSame(5, $packet['reviews']['days_since_latest_review']);
        $this->assertGreaterThan(0, $packet['reviews']['velocity_per_day_90d']);
        $this->assertSame('review_rows.recent_activity_only', $packet['reviews']['source']);
        $this->assertSame('local_visibility.observed_results_only', $packet['competitors']['source']);
    }

    public function test_insufficient_data_never_forces_a_recommendation(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);
        $this->addEligibleCustomer($location);

        $service = $this->manager();
        $result = $service->decide($location);

        $this->assertSame(ReviewGrowthDataSufficiency::INSUFFICIENT_PROFILE, $result['data_state']);
        $this->assertSame('GATHER_MORE_DATA', $result['decision']['decision']);
        $this->assertSame(0, $result['ai_calls'], 'Thin evidence must never spend an AI call.');
    }

    public function test_visibility_weakness_alone_never_justifies_asking_for_reviews(): void
    {
        [$tenant, , $location] = $this->actor(rating: 4.7, reviews: 900, recentReviews: 14);
        $this->addEligibleCustomer($location);

        /* Weak Local Visibility observations with no competitor rating/count gap. */
        $term = LocationVisibilityTerm::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'term' => 'weak visibility probe',
            'source_type' => 'manual',
            'is_active' => true,
        ]);

        for ($i = 0; $i < 4; $i++) {
            $snapshot = LocationVisibilitySnapshot::factory()->forTerm($term)->create([
                'searched_at' => now()->subDays($i),
                'status' => 'success',
                'target_found' => false,
                'target_position' => null,
            ]);

            LocationVisibilityResult::factory()->create([
                'snapshot_id' => $snapshot->id,
                'position' => 1,
                'business_name' => 'Rival Without Metrics',
                'rating_value' => null,
                'votes_count' => null,
            ]);
        }

        $result = $this->manager()->decide($location, ['force_deterministic' => true]);

        $this->assertSame('MONITOR', $result['decision']['decision']);
        $this->assertSame(ReviewGrowthOpportunityGate::OUTCOME_MONITOR, $result['gate']['outcome']);
        $this->assertSame([], $result['gate']['signals'], 'Visibility weakness alone must never produce an action signal.');
        $this->assertContains(
            $result['gate']['reason'],
            ['no_review_growth_gap_supported_by_evidence', 'healthy_review_flow', 'strong_rating_and_healthy_flow'],
        );
    }

    public function test_strong_healthy_location_is_monitored(): void
    {
        [, , $location] = $this->actor(rating: 4.9, reviews: 5000, recentReviews: 25);
        $this->addRecurringCompetitors($location, rating: 4.2, reviews: 200);
        $this->addEligibleCustomer($location);

        $result = $this->manager()->decide($location, ['force_deterministic' => true]);

        $this->assertSame('MONITOR', $result['decision']['decision']);
        $this->assertSame(0, $result['ai_calls']);
    }

    public function test_no_eligible_customers_becomes_need_customers_without_fake_preparation(): void
    {
        [, , $location] = $this->actor(rating: 4.1, reviews: 80, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.8, reviews: 900);

        $result = $this->manager()->decide($location, ['force_deterministic' => true]);

        $this->assertSame(ReviewGrowthDataSufficiency::NO_ELIGIBLE_CUSTOMERS, $result['data_state']);
        $this->assertSame('NEED_CUSTOMERS', $result['decision']['decision']);
        $this->assertSame(ReviewGrowthPreparedWorkPlanner::NO_ACTION, $result['decision']['prepared_work']['outcome']);
    }

    public function test_campaign_already_waiting_for_review_is_monitored_and_never_duplicated(): void
    {
        [$tenant, $user, $location] = $this->actor(rating: 4.2, reviews: 300, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1200);
        $this->addEligibleCustomer($location);

        $existing = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'name' => 'Waiting for review',
        ]);

        $this->fakeRouter($this->aiOutput([
            'decision' => 'MONITOR',
            'reason_summary' => 'A campaign is already waiting for review.',
            'evidence_refs' => ['campaign.open_campaign_id'],
            'customer_message' => 'Nothing to do right now — Greplio is monitoring.',
            'recommended_channel' => 'none',
        ]));

        $service = $this->manager();
        $result = $service->decide($location);

        $this->assertSame(ReviewGrowthOpportunityGate::OUTCOME_MONITOR_BLOCKED, $result['gate']['outcome']);
        $this->assertContains('campaign_already_waiting_for_review', $result['gate']['blockers']);
        $this->assertSame(ReviewGrowthPreparedWorkPlanner::WOULD_REUSE, $result['decision']['prepared_work']['outcome']);
        $this->assertSame($existing->id, $result['decision']['prepared_work']['target_campaign_id']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_recent_campaign_send_blocks_new_work_until_the_cooldown_passes(): void
    {
        [, , $location] = $this->actor(rating: 4.2, reviews: 300, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1200);
        $this->addEligibleCustomer($location);

        ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'sent_count' => 2,
            'last_sent_at' => now()->subDays(5),
        ]);

        $result = $this->manager()->decide($location, ['force_deterministic' => true]);

        $this->assertSame('MONITOR', $result['decision']['decision']);
        $this->assertContains('campaign_sent_within_cooldown_window', $result['gate']['blockers']);
    }

    public function test_action_requires_real_evidence_and_the_model_cannot_force_one(): void
    {
        [, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);

        $service = $this->manager();
        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);
        $sufficiency = app(ReviewGrowthDataSufficiency::class)->evaluate($packet);
        $gate = app(ReviewGrowthOpportunityGate::class)->evaluate($packet, $sufficiency);

        $this->assertSame(ReviewGrowthOpportunityGate::OUTCOME_CONSIDER, $gate['outcome']);
        $this->assertContains('materially_weaker_rating_than_recurring_competitors', $gate['signals']);

        /* A prepare decision against a non-considerable gate is rejected. */
        $rejected = app(ReviewGrowthManagerValidator::class)->validate(
            $packet,
            ['outcome' => ReviewGrowthOpportunityGate::OUTCOME_MONITOR, 'signals' => [], 'blockers' => [], 'reason' => 'healthy'],
            $this->aiOutput(),
        );

        $this->assertFalse($rejected['ok']);
        $this->assertContains('prepare_without_supported_opportunity', $rejected['errors']);
    }

    public function test_validator_blocks_review_gating_incentives_and_customer_selection(): void
    {
        [, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);

        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);
        $sufficiency = app(ReviewGrowthDataSufficiency::class)->evaluate($packet);
        $gate = app(ReviewGrowthOpportunityGate::class)->evaluate($packet, $sufficiency);
        $validator = app(ReviewGrowthManagerValidator::class);

        $gating = $validator->validate($packet, $gate, $this->aiOutput([
            'customer_message' => 'If you had a good experience, please leave us 5 star review.',
        ]));
        $this->assertFalse($gating['ok']);
        $this->assertTrue((bool) collect($gating['errors'])->contains(fn (string $error): bool => str_starts_with($error, 'prohibited_wording')));

        $incentive = $validator->validate($packet, $gate, $this->aiOutput([
            'customer_message' => 'Leave a review and receive a free coffee on your next visit.',
        ]));
        $this->assertFalse($incentive['ok']);

        $selection = $validator->validate($packet, $gate, $this->aiOutput([
            'reason_summary' => 'Only contact the customers likely to leave a positive review.',
        ]));
        $this->assertFalse($selection['ok']);

        $identifiers = $validator->validate($packet, $gate, $this->aiOutput([
            'reason_summary' => 'Ask consented@example.test first.',
        ]));
        $this->assertFalse($identifiers['ok']);
        $this->assertContains('output_contains_customer_identifiers', $identifiers['errors']);
    }

    public function test_proposed_message_must_pass_the_production_compliance_validator(): void
    {
        [, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);

        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);
        $sufficiency = app(ReviewGrowthDataSufficiency::class)->evaluate($packet);
        $gate = app(ReviewGrowthOpportunityGate::class)->evaluate($packet, $sufficiency);

        $validator = app(ReviewGrowthManagerValidator::class);

        /* A compliant proposal without the link token is normalised and kept. */
        $compliant = $validator->validate($packet, $gate, $this->aiOutput([
            'message_assessment' => [
                'existing_default_adequate' => false,
                'proposed_message' => 'Thanks for visiting. Would you share honest feedback about your experience?',
                'why' => 'A shorter, warmer version of the default.',
            ],
        ]));

        $this->assertTrue($compliant['ok'], json_encode($compliant['errors']));
        $this->assertNotNull($compliant['proposed_message']);
        $this->assertStringContainsString('{{Review Link}}', (string) $compliant['proposed_message']);

        /* A gating proposal is rejected by the compliance validator itself. */
        $unsafe = $validator->validate($packet, $gate, $this->aiOutput([
            'message_assessment' => [
                'existing_default_adequate' => false,
                'proposed_message' => 'Only ask happy customers: leave a 5 star review if you enjoyed it.',
                'why' => 'Targeted copy.',
            ],
        ]));

        $this->assertFalse($unsafe['ok']);
    }

    public function test_fingerprint_reuse_makes_zero_ai_calls_and_changed_evidence_invalidates(): void
    {
        [$tenant, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->aiOutput());

        $service = $this->manager();
        $first = $service->decide($location);

        $this->assertSame(ReviewGrowthManagerService::STATUS_OK, $first['status']);
        $this->assertSame(1, $first['ai_calls']);

        $second = $service->decide($location);

        $this->assertSame(ReviewGrowthManagerService::STATUS_REUSED, $second['status']);
        $this->assertSame(0, $second['ai_calls'], 'Unchanged evidence must reuse the stored decision.');
        $this->assertSame($first['context_fingerprint'], $second['context_fingerprint']);
        $this->assertSame(1, ReviewGrowthAnalysis::query()->where('location_id', $location->id)->count());

        /* Changed evidence invalidates the fingerprint and re-runs the manager. */
        BusinessProfileSnapshot::query()
            ->where('location_id', $location->id)
            ->update(['rating' => 3.6, 'synced_at' => now()]);

        $third = $service->decide($location);

        $this->assertSame(ReviewGrowthManagerService::STATUS_OK, $third['status']);
        $this->assertSame(1, $third['ai_calls']);
        $this->assertNotSame($first['context_fingerprint'], $third['context_fingerprint']);
    }

    public function test_provider_failure_keeps_the_last_good_result(): void
    {
        [, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->aiOutput());

        $service = $this->manager();
        $good = $service->decide($location);
        $this->assertSame(ReviewGrowthManagerService::STATUS_OK, $good['status']);
        $storedPayload = ReviewGrowthAnalysis::query()->where('location_id', $location->id)->firstOrFail()->payload;

        /* Now the provider fails. */
        $failing = Mockery::mock(GreplioAiRouter::class);
        $failing->shouldReceive('run')->andThrow(new \RuntimeException('provider down'));
        app()->instance(GreplioAiRouter::class, $failing);

        $result = app(ReviewGrowthManagerService::class)->decide($location, ['refresh' => true]);

        $this->assertSame(ReviewGrowthManagerService::STATUS_FAILED, $result['status']);
        $this->assertSame(
            $storedPayload['decision'],
            $result['decision']['decision'],
            'A provider failure must keep the last good decision, never invent one.',
        );
        $this->assertSame($good['context_fingerprint'], $result['context_fingerprint']);
    }

    public function test_render_helpers_never_call_the_provider(): void
    {
        [, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->aiOutput());

        $service = $this->manager();
        $service->decide($location);

        $router = Mockery::mock(GreplioAiRouter::class);
        $router->shouldNotReceive('run');
        app()->instance(GreplioAiRouter::class, $router);

        $stored = app(ReviewGrowthManagerService::class)->currentDecision($location);

        $this->assertNotNull($stored);
        $this->assertSame('PREPARE_REVIEW_CAMPAIGN', $stored['decision']);
    }

    public function test_prepared_work_is_never_written_to_production(): void
    {
        [$tenant, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->aiOutput());

        $before = ReviewRequestCampaign::query()->count();

        $result = $this->manager()->decide($location);

        $this->assertSame(ReviewGrowthPreparedWorkPlanner::WOULD_CREATE, $result['decision']['prepared_work']['outcome']);
        $this->assertSame($before, ReviewRequestCampaign::query()->count(), 'Shadow analysis must never create a campaign.');
        $this->assertSame(0, (int) ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->sum('sent_count'));
    }

    public function test_existing_prepared_campaign_is_reused_instead_of_duplicated(): void
    {
        [$tenant, , $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);
        $this->addEligibleCustomer($location);

        $existing = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'name' => 'Review growth — Evidence Bar',
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => 'greplio_review_growth_manager'],
        ]);

        $result = $this->manager()->decide($location, ['force_deterministic' => true]);

        $this->assertSame(ReviewGrowthPreparedWorkPlanner::WOULD_REUSE, $result['decision']['prepared_work']['outcome']);
        $this->assertSame($existing->id, $result['decision']['prepared_work']['target_campaign_id']);
        $this->assertSame(1, ReviewRequestCampaign::query()->where('location_id', $location->id)->count());
    }

    public function test_artifact_download_requires_authentication(): void
    {
        $tenant = $this->createTenant();
        $thrown = null;

        try {
            $this->get(route('dashboard.review-growth-archive.download', $tenant));
        } catch (AuthenticationException $exception) {
            $thrown = $exception;
        }

        $this->assertInstanceOf(AuthenticationException::class, $thrown);
    }

    public function test_artifact_download_is_tenant_admin_only(): void
    {
        $tenant = $this->createTenant();
        $foreignTenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole(
            $tenant,
            $admin,
            TenancyPermissionConstants::ROLE_ADMIN,
        );

        /*
         * Isolated path: this test must never write to or delete the real
         * forensic artifact that the live download route serves.
         */
        $path = storage_path('app/greplio/review-growth/testing/review-growth-test-archive.zip');
        config()->set('services.greplio.review_growth_archive_path', $path);

        File::ensureDirectoryExists(dirname($path));
        File::put($path, 'zip-placeholder');

        try {
            $this->assertTrue(File::exists($path), 'placeholder archive must exist at '.$path);

            /* The suite disables exception handling, so HTTP status codes are read directly. */
            $this->withExceptionHandling();

            $this->actingAs($admin)
                ->get(route('dashboard.review-growth-archive.download', $tenant))
                ->assertOk();

            $foreignAdmin = $this->createUser($foreignTenant);
            app(TenantPermissionService::class)->assignTenantUserRole(
                $foreignTenant,
                $foreignAdmin,
                TenancyPermissionConstants::ROLE_ADMIN,
            );

            $this->actingAs($foreignAdmin)
                ->get(route('dashboard.review-growth-archive.download', $tenant))
                ->assertForbidden();
        } finally {
            File::delete($path);
            config()->set('services.greplio.review_growth_archive_path', null);
        }
    }

    public function test_playbook_and_evidence_contracts_stay_stable(): void
    {
        $this->assertSame(
            ['PREPARE_REVIEW_CAMPAIGN', 'NEED_CUSTOMERS', 'MONITOR', 'GATHER_MORE_DATA'],
            ReviewGrowthPlaybook::DECISIONS,
        );
        $this->assertContains('review_growth_manager', GreplioAiTask::supported());
        $this->assertFalse((bool) config('services.greplio.review_request_sending.enabled'), 'The production send gate stays closed.');
        $this->assertStringContainsString('Prefer doing nothing', ReviewGrowthPlaybook::systemPrompt());
    }
}
