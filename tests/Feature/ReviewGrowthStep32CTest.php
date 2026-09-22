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
use App\Services\Greplio\ReviewGrowth\ReviewGrowthExecutionReadiness;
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
 * Step 32C (kept green under the corrected Step 32C.1 two-layer contract).
 *
 * Every test proves that Greplio prefers doing nothing, never invents facts,
 * never gates reviews, never selects customers by sentiment, and never touches
 * production campaign/sending behaviour.
 */
class ReviewGrowthStep32CTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function actor(float $rating = 4.0, int $reviews = 60, int $recentReviews = 3): array
    {
        config()->set('services.greplio.review_growth.manager.stale_profile_days', 3650);

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Evidence Bar',
            'status' => LocationStatus::ACTIVE,
            'city' => 'New York',
            /* A resolvable public review destination is an execution fact. */
            'google_maps_url' => 'https://maps.google.com/?cid=987654321',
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
         * They span months so the deterministic history-span rule is satisfied.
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

    private function addRecurringCompetitors(Location $location, float $rating = 4.9, int $reviews = 1400, int $occurrences = 4): void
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

    /**
     * A location whose reputation evidence genuinely supports asking customers.
     *
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function warrantedActor(): array
    {
        [$tenant, $user, $location] = $this->actor(rating: 4.0, reviews: 60, recentReviews: 3);
        $this->addRecurringCompetitors($location, rating: 4.9, reviews: 1400);

        return [$tenant, $user, $location];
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
    private function opportunityOutput(array $overrides = []): array
    {
        return array_merge([
            'decision' => 'ACTION_WARRANTED',
            'reason_summary' => 'The verified rating and review base are materially weaker than recurring competitors.',
            'evidence_refs' => ['profile.rating', 'profile.total_reviews', 'gaps.rating_gap', 'competitors.recurring_count'],
            'suggested_campaign_goal' => 'Ask recent customers for honest feedback.',
            'verification_plan' => [
                'what_will_be_compared' => 'New reviews and the verified rating after the campaign.',
                'windows_days' => [30, 60, 90],
                'recheck_after_days' => 30,
            ],
            'confidence_basis' => 'Two review windows compared with observed recurring competitor evidence.',
            'message_assessment' => [
                'existing_default_adequate' => true,
                'proposed_message' => null,
                'why' => 'The approved default template already asks for honest feedback.',
            ],
        ], $overrides);
    }

    public function test_owner_rating_and_review_count_come_from_the_verified_profile_snapshot(): void
    {
        [, , $location] = $this->actor(rating: 4.2, reviews: 321, recentReviews: 9);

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
        [$tenant, , $location] = $this->actor(rating: 4.4, reviews: 120, recentReviews: 3);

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

    public function test_insufficient_reputation_evidence_never_forces_a_recommendation(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => LocationStatus::ACTIVE]);
        $this->addEligibleCustomer($location);

        $result = $this->manager()->decide($location);

        $this->assertSame(ReviewGrowthDataSufficiency::INSUFFICIENT_PROFILE, $result['data_state']);
        $this->assertSame('GATHER_MORE_DATA', $result['opportunity']['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::NOT_APPLICABLE, $result['execution']['state']);
        $this->assertSame(0, $result['ai_calls'], 'Thin evidence must never spend an AI call.');
    }

    public function test_visibility_weakness_alone_never_justifies_asking_for_reviews(): void
    {
        [$tenant, , $location] = $this->actor(rating: 4.7, reviews: 900, recentReviews: 14);
        $this->addEligibleCustomer($location);

        /* Weak Local Visibility observations with no observed competitor rating/count. */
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

        $this->assertSame('MONITOR', $result['opportunity']['decision']);
        $this->assertSame(ReviewGrowthOpportunityGate::OUTCOME_MONITOR, $result['gate']['outcome']);
        $this->assertSame([], $result['gate']['signals'], 'Visibility weakness alone must never produce an action signal.');
    }

    public function test_strong_healthy_location_is_monitored(): void
    {
        [, , $location] = $this->actor(rating: 4.9, reviews: 5000, recentReviews: 25);
        $this->addRecurringCompetitors($location, rating: 4.2, reviews: 200);
        $this->addEligibleCustomer($location);

        $result = $this->manager()->decide($location, ['force_deterministic' => true]);

        $this->assertSame('MONITOR', $result['opportunity']['decision']);
        $this->assertSame(0, $result['ai_calls']);
    }

    public function test_action_requires_supported_evidence_and_the_model_cannot_force_one(): void
    {
        [$tenant, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);

        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);
        $sufficiency = app(ReviewGrowthDataSufficiency::class)->evaluate($packet);
        $gate = app(ReviewGrowthOpportunityGate::class)->evaluate($packet, $sufficiency);

        $this->assertSame(ReviewGrowthOpportunityGate::OUTCOME_CONSIDER, $gate['outcome']);
        $this->assertContains('materially_weaker_rating_than_recurring_competitors', $gate['signals']);

        /* A warranted decision against a non-considerable gate is rejected. */
        $rejected = app(ReviewGrowthManagerValidator::class)->validate(
            $packet,
            ['outcome' => ReviewGrowthOpportunityGate::OUTCOME_MONITOR, 'signals' => [], 'blockers' => [], 'reason' => 'healthy'],
            $this->opportunityOutput(),
        );

        $this->assertFalse($rejected['ok']);
        $this->assertContains('action_without_supported_opportunity', $rejected['errors']);
    }

    public function test_validator_blocks_review_gating_incentives_and_customer_selection(): void
    {
        [, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);

        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);
        $sufficiency = app(ReviewGrowthDataSufficiency::class)->evaluate($packet);
        $gate = app(ReviewGrowthOpportunityGate::class)->evaluate($packet, $sufficiency);
        $validator = app(ReviewGrowthManagerValidator::class);

        $gating = $validator->validate($packet, $gate, $this->opportunityOutput([
            'message_assessment' => [
                'existing_default_adequate' => false,
                'proposed_message' => 'If you had a good experience, please leave us 5 star review.',
                'why' => 'Warmer copy.',
            ],
        ]));
        $this->assertFalse($gating['ok']);

        $incentive = $validator->validate($packet, $gate, $this->opportunityOutput([
            'message_assessment' => [
                'existing_default_adequate' => false,
                'proposed_message' => 'Leave a review and receive a free coffee on your next visit.',
                'why' => 'Reward copy.',
            ],
        ]));
        $this->assertFalse($incentive['ok']);

        $selection = $validator->validate($packet, $gate, $this->opportunityOutput([
            'reason_summary' => 'Only contact the customers likely to leave a positive review.',
        ]));
        $this->assertFalse($selection['ok']);

        $identifiers = $validator->validate($packet, $gate, $this->opportunityOutput([
            'reason_summary' => 'Ask consented@example.test first.',
        ]));
        $this->assertFalse($identifiers['ok']);
        $this->assertContains('output_contains_customer_identifiers', $identifiers['errors']);
    }

    public function test_proposed_message_must_pass_the_production_compliance_validator(): void
    {
        [, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);

        $packet = app(ReviewGrowthEvidenceBuilder::class)->packet($location);
        $sufficiency = app(ReviewGrowthDataSufficiency::class)->evaluate($packet);
        $gate = app(ReviewGrowthOpportunityGate::class)->evaluate($packet, $sufficiency);
        $validator = app(ReviewGrowthManagerValidator::class);

        $compliant = $validator->validate($packet, $gate, $this->opportunityOutput([
            'message_assessment' => [
                'existing_default_adequate' => false,
                'proposed_message' => 'Thanks for visiting. Would you share honest feedback about your experience?',
                'why' => 'A shorter, warmer version of the default.',
            ],
        ]));

        $this->assertTrue($compliant['ok'], json_encode($compliant['errors']));
        $this->assertNotNull($compliant['proposed_message']);
        $this->assertStringContainsString('{{Review Link}}', (string) $compliant['proposed_message']);

        $unsafe = $validator->validate($packet, $gate, $this->opportunityOutput([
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
        [$tenant, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->opportunityOutput());

        $service = $this->manager();
        $first = $service->decide($location);

        $this->assertSame(ReviewGrowthManagerService::STATUS_OK, $first['status']);
        $this->assertSame(1, $first['ai_calls']);

        $second = $service->decide($location);

        $this->assertSame(ReviewGrowthManagerService::STATUS_REUSED, $second['status']);
        $this->assertSame(0, $second['ai_calls'], 'Unchanged evidence must reuse the stored decision.');
        $this->assertSame($first['context_fingerprint'], $second['context_fingerprint']);
        $this->assertSame(1, ReviewGrowthAnalysis::query()->where('location_id', $location->id)->count());

        /* Changed reputation evidence invalidates the fingerprint. */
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
        [, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->opportunityOutput());

        $service = $this->manager();
        $good = $service->decide($location);
        $this->assertSame(ReviewGrowthManagerService::STATUS_OK, $good['status']);
        $storedPayload = ReviewGrowthAnalysis::query()->where('location_id', $location->id)->firstOrFail()->payload;

        $failing = Mockery::mock(GreplioAiRouter::class);
        $failing->shouldReceive('run')->andThrow(new \RuntimeException('provider down'));
        app()->instance(GreplioAiRouter::class, $failing);

        $result = app(ReviewGrowthManagerService::class)->decide($location, ['refresh' => true]);

        $this->assertSame(ReviewGrowthManagerService::STATUS_FAILED, $result['status']);
        $this->assertSame(
            $storedPayload['opportunity']['decision'],
            $result['opportunity']['decision'],
            'A provider failure must keep the last good decision, never invent one.',
        );
        $this->assertSame($good['context_fingerprint'], $result['context_fingerprint']);
    }

    public function test_render_helpers_never_call_the_provider(): void
    {
        [, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->opportunityOutput());

        $service = $this->manager();
        $service->decide($location);

        $router = Mockery::mock(GreplioAiRouter::class);
        $router->shouldNotReceive('run');
        app()->instance(GreplioAiRouter::class, $router);

        $stored = app(ReviewGrowthManagerService::class)->currentDecision($location);

        $this->assertNotNull($stored);
        $this->assertSame('ACTION_WARRANTED', $stored['decision']);
        $this->assertSame(ReviewGrowthExecutionReadiness::READY_TO_PREPARE, $stored['execution']['state']);
    }

    public function test_both_layers_are_persisted_as_separate_concepts(): void
    {
        [, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->opportunityOutput());

        $this->manager()->decide($location);

        $row = ReviewGrowthAnalysis::query()->where('location_id', $location->id)->firstOrFail();

        $this->assertSame('ACTION_WARRANTED', $row->opportunity_decision);
        $this->assertSame(ReviewGrowthExecutionReadiness::READY_TO_PREPARE, $row->execution_state);
    }

    public function test_prepared_work_is_never_written_to_production(): void
    {
        [$tenant, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->opportunityOutput());

        $before = ReviewRequestCampaign::query()->count();

        $result = $this->manager()->decide($location);

        $this->assertSame(ReviewGrowthPreparedWorkPlanner::WOULD_CREATE, $result['prepared_work']['outcome']);
        $this->assertSame($before, ReviewRequestCampaign::query()->count(), 'Shadow analysis must never create a campaign.');
        $this->assertSame(0, (int) ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->sum('sent_count'));
    }

    public function test_existing_prepared_campaign_is_reused_instead_of_duplicated(): void
    {
        [$tenant, , $location] = $this->warrantedActor();
        $this->addEligibleCustomer($location);
        $this->fakeRouter($this->opportunityOutput());

        $existing = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'name' => 'Review growth — Evidence Bar',
            'status' => ReviewRequestCampaignStatus::DRAFT,
            'metadata' => ['created_by' => 'greplio_review_growth_manager'],
        ]);

        $result = $this->manager()->decide($location);

        $this->assertSame(ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED, $result['execution']['state']);
        $this->assertSame(ReviewGrowthPreparedWorkPlanner::WOULD_REUSE, $result['prepared_work']['outcome']);
        $this->assertSame($existing->id, $result['prepared_work']['target_campaign_id']);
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
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        /* Isolated path: never write to the real artifact the live route serves. */
        $path = storage_path('app/greplio/review-growth/testing/review-growth-test-archive.zip');
        config()->set('services.greplio.review_growth_archive_path', $path);

        File::ensureDirectoryExists(dirname($path));
        File::put($path, 'zip-placeholder');

        try {
            $this->assertTrue(File::exists($path), 'placeholder archive must exist at '.$path);
            $this->withExceptionHandling();

            $this->actingAs($admin)
                ->get(route('dashboard.review-growth-archive.download', $tenant))
                ->assertOk();

            $foreignAdmin = $this->createUser($foreignTenant);
            app(TenantPermissionService::class)->assignTenantUserRole($foreignTenant, $foreignAdmin, TenancyPermissionConstants::ROLE_ADMIN);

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
        $this->assertSame(['ACTION_WARRANTED', 'MONITOR', 'GATHER_MORE_DATA'], ReviewGrowthPlaybook::DECISIONS);
        $this->assertContains('review_growth_manager', GreplioAiTask::supported());
        $this->assertFalse((bool) config('services.greplio.review_request_sending.enabled'), 'The production send gate stays closed.');
        $this->assertStringContainsString('Prefer doing nothing', ReviewGrowthPlaybook::systemPrompt());

        foreach (['audience.eligible_email', 'campaign.open_campaign_id', 'destination.review_link_available'] as $executionKey) {
            $this->assertNotContains(
                $executionKey,
                ReviewGrowthPlaybook::evidenceKeys(),
                'Execution facts must never be part of the opportunity evidence contract.',
            );
        }
    }

    private function manager(): ReviewGrowthManagerService
    {
        return app(ReviewGrowthManagerService::class);
    }
}
