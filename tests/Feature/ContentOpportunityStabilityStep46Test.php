<?php

namespace Tests\Feature;

use App\Constants\GreplioAiTask;
use App\Models\ContentIdeaRefreshState;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ContentIdeas\ContentOpportunityFactsBuilder;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;

/**
 * Step 46 — production-stability guard for the Content Ideas pipeline.
 *
 * Root cause fixed this step: the DeepSeek structured path truncated the answer
 * because reasoning tokens exhausted the 6000-token budget, and the schema
 * instruction asked for a "named" object that the model returned as a
 * single-key envelope. These tests lock the budget and the failure cooldown.
 */
class ContentOpportunityStabilityStep46Test extends FeatureTest
{
    public function test_content_opportunity_budget_leaves_reasoning_headroom(): void
    {
        $budget = (int) config('services.greplio.ai_manager.tasks.'.GreplioAiTask::CONTENT_OPPORTUNITY.'.max_output_tokens');

        // The live pilot observed ~5.4k reasoning tokens before the visible JSON.
        $this->assertGreaterThanOrEqual(10000, $budget);
    }

    public function test_recent_failed_analysis_is_not_redriven_for_the_unchanged_source(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $fingerprint = $this->fingerprint($location);

        ContentIdeaRefreshState::record($location, ContentIdeaRefreshState::STATUS_FAILED, 'v-test', $fingerprint);

        $pool = app(ContentOpportunityPoolService::class);

        $this->assertTrue($pool->poolIsCurrent($location, $fingerprint));
        $this->assertSame([], $pool->staleLocationIds($tenant));
    }

    public function test_changed_source_context_is_retried_even_after_a_recent_failure(): void
    {
        [$tenant, $location] = $this->tenantLocation();
        $fingerprint = $this->fingerprint($location);

        // The stored failure belongs to an OLD source context; the current one is
        // a different question, so it is due immediately.
        ContentIdeaRefreshState::record($location, ContentIdeaRefreshState::STATUS_FAILED, 'v-test', 'old-fingerprint');

        $pool = app(ContentOpportunityPoolService::class);

        $this->assertFalse($pool->poolIsCurrent($location, $fingerprint));
        $this->assertSame([$location->id], $pool->staleLocationIds($tenant));
    }

    public function test_failure_cooldown_expires_so_the_work_is_retried_later(): void
    {
        [, $location] = $this->tenantLocation();
        $fingerprint = $this->fingerprint($location);

        $state = ContentIdeaRefreshState::record($location, ContentIdeaRefreshState::STATUS_FAILED, 'v-test', $fingerprint);
        $state->forceFill(['decided_at' => now()->subHours(13)])->save();

        $this->assertFalse(app(ContentOpportunityPoolService::class)->poolIsCurrent($location, $fingerprint));
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        return [$tenant, $location];
    }

    private function fingerprint(Location $location): string
    {
        return app(ContentOpportunityFactsBuilder::class)->build($location)['fingerprint'];
    }
}
