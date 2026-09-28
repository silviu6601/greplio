<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\NextBestActionExplanation;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\GreplioNextBestActionExplanationService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\GreplioTrustSummaryService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 5B — Next Best Action executive explanation + trust signals.
 *
 * The deterministic NBA owns the winner; the AI explains only the
 * already-selected action through ONE manager_reasoning call; output is
 * validated deterministically; explanations are fingerprinted/persisted and
 * reused; the Dashboard reads stored explanations only; trust signals come
 * from real persisted lifecycle facts (never an "AI accuracy" score).
 */
class GreplioNextBestActionStep5BTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.ai_manager.provider', 'deepseek');
        config()->set('services.greplio.ai_manager.tasks.manager_reasoning.max_output_tokens', 2000);
        config()->set('services.greplio.ai_manager.providers.deepseek', [
            'api_key' => 'test-deepseek-key',
            'base_url' => 'https://deepseek.test',
            'protocol' => 'responses',
            'model' => 'deepseek-v4-flash',
        ]);
        config()->set('services.greplio.local_visibility.enabled', false);
        config()->set('services.greplio.local_visibility.max_terms_per_location', 5);
        config()->set('services.greplio.local_visibility.market_references', [
            'jersey city' => 'Jersey City,New Jersey,United States',
        ]);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_no_winner_means_no_ai_call(): void
    {
        $tenant = $this->createTenant();
        $this->location($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_BLOCKED, $result['status']);
        $this->assertSame('no_winner', $result['reason']);
        $this->assertSame(0, $result['ai_calls']);
        Http::assertNothingSent();
    }

    public function test_manager_reasoning_task_used_through_deepseek_responses(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_PREPARED, $result['status']);
        $this->assertSame(1, $result['ai_calls']);
        Http::assertSent(function ($request): bool {
            return str_contains((string) $request->url(), 'https://deepseek.test/responses')
                && ($request['model'] ?? null) === 'deepseek-v4-flash'
                && isset($request['input']);
        });
    }

    public function test_no_silent_openai_fallback(): void
    {
        config()->set('services.greplio.ai_manager.providers.deepseek.api_key', null);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_FAILED, $result['status']);
        $this->assertSame('provider_not_configured', $result['failure_code']);
        Http::assertNothingSent();
    }

    public function test_evidence_packet_is_bounded_and_pii_minimized(): void
    {
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);
        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $evidence = $this->explanation()->evidencePacket($tenant, $nba);
        $json = json_encode($evidence);

        $this->assertSame('review_human_decision', $evidence['winner']['action_type']);
        $this->assertSame('protect_customer_reputation', $evidence['winner']['priority_class']);
        $this->assertArrayHasKey('why_now_deterministic', $evidence);
        $this->assertArrayHasKey('runner_up', $evidence);
        $this->assertTrue($evidence['owner_facts']['pii_minimized']);
        $this->assertArrayNotHasKey('review_text', $evidence['owner_facts']);
        $this->assertStringNotContainsString('@', $json);
    }

    public function test_runner_up_cannot_be_promoted(): void
    {
        $output = $this->acceptingOutput();
        $output['priority_summary'] = 'Connecting Google is more important than the review decision.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_FAILED, $result['status']);
        $this->assertStringStartsWith('validation_', $result['failure_code']);
    }

    public function test_fabricated_roi_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['why_now'] = 'This review decision will generate $5,000 in revenue.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_FAILED, $result['status']);
    }

    public function test_overstated_policy_violation_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['why_now'] = 'This review definitely violates Google policy.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_FAILED, $result['status']);
    }

    public function test_invented_greplio_execution_rejected(): void
    {
        $output = $this->acceptingOutput();
        $output['greplio_already_did'] = 'Greplio published the reply for this review.';
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($output))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_FAILED, $result['status']);
    }

    public function test_structured_response_normalized_and_persisted(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_PREPARED, $result['status']);
        $row = NextBestActionExplanation::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'accepted')
            ->latest('generated_at')
            ->firstOrFail();
        $this->assertNotNull($row->priority_summary);
        $this->assertSame('review:human_decision', $row->winner_stable_key);
        $this->assertSame('deepseek', $row->provider);
        $this->assertSame($result['explanation']['decision_fingerprint'], $row->decision_fingerprint);
    }

    public function test_malformed_output_rejected_and_nba_intact(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse('not json'))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_FAILED, $result['status']);
        // The shared AI router rejects non-JSON structured output before the
        // local validator runs.
        $this->assertSame('provider_empty_response', $result['failure_code']);
        $this->assertTrue($result['deterministic_nba_intact']);
        $this->assertNotNull($this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']);
    }

    public function test_unchanged_fingerprint_reuses_explanation_zero_ai(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $first = $this->explanation()->prepare($tenant, $this->adminFor($tenant));
        $second = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_PREPARED, $first['status']);
        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_REUSED, $second['status']);
        $this->assertSame(0, $second['ai_calls']);
        Http::assertSentCount(1);
        $this->assertSame(1, NextBestActionExplanation::query()->where('tenant_id', $tenant->id)->where('status', 'accepted')->count());
    }

    public function test_winner_change_changes_fingerprint(): void
    {
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);
        $before = $this->fingerprintOf($tenant);

        // Resolve the review decision: answer the review.
        $review = Review::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $review->forceFill(['is_answered' => true, 'has_owner_answer' => true])->save();

        $after = $this->fingerprintOf($tenant);
        $this->assertNotSame($before, $after);
    }

    public function test_runner_up_change_changes_fingerprint(): void
    {
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);
        $before = $this->fingerprintOf($tenant);

        // Add a second unresolved review location so the runner-up set changes.
        $second = $this->location($tenant, 'Second Spot');
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $second->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);

        $after = $this->fingerprintOf($tenant);
        $this->assertNotSame($before, $after);
    }

    public function test_stale_race_prevents_persistence(): void
    {
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        Http::fake([
            'https://deepseek.test/responses' => function () use ($tenant) {
                // Winner changes DURING the AI call.
                Review::query()->where('tenant_id', $tenant->id)->update(['is_answered' => true, 'has_owner_answer' => true]);

                return Http::response($this->aiResponse($this->acceptingOutput()));
            },
        ]);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_STALE, $result['status']);
        $this->assertSame(0, NextBestActionExplanation::query()->where('tenant_id', $tenant->id)->where('status', 'accepted')->count());
    }

    public function test_provider_failure_falls_back_to_deterministic_nba(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response('', 500)]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);

        $result = $this->explanation()->prepare($tenant, $this->adminFor($tenant));

        $this->assertSame(GreplioNextBestActionExplanationService::STATUS_FAILED, $result['status']);
        $this->assertStringStartsWith('provider_', $result['failure_code']);
        $this->assertTrue($result['deterministic_nba_intact']);
        $this->assertNotNull($this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']);
    }

    public function test_dashboard_uses_persisted_explanation_with_zero_render_calls(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->markTenantLive($this->createTenant());
        $this->reviewDecisionFixture($tenant);
        $this->connectVerifiedGoogleDestination(
            Location::query()->where('tenant_id', $tenant->id)->firstOrFail(),
        );
        $user = $this->adminFor($tenant);
        $this->explanation()->prepare($tenant, $user);
        Http::assertSentCount(1);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $before = NextBestActionExplanation::query()->count();

        $this->get(Dashboard::getUrl(tenant: $tenant))->assertOk();

        // Rendering the dashboard reads the persisted explanation only; it must
        // never trigger another AI call or write a new row.
        Http::assertSentCount(1);
        $this->assertSame($before, NextBestActionExplanation::query()->count());
    }

    public function test_trust_service_counts_factual_lifecycle_facts(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
            'metadata' => ['manager' => ['prepared_by' => 'greplio_content_manager']],
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'publish_status' => 'published',
            'provider_confirmed_at' => now(),
        ]);
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'generator_slug' => 'openai',
            'status' => 'rejected',
        ]);

        $trust = app(GreplioTrustSummaryService::class)->summaryFor($tenant);

        $this->assertSame(1, $trust['content']['prepared']);
        $this->assertSame(1, $trust['content']['published_verified']);
        $this->assertSame(1, $trust['reviews']['prepared_ai']);
        $this->assertSame(1, $trust['reviews']['rejected']);
        $this->assertFalse($trust['content']['reliable_edit_detection']);
        $this->assertNull($trust['content']['approved_unchanged']);
        $this->assertTrue($trust['no_accuracy_score']);
        $this->assertArrayNotHasKey('accuracy', $trust);
        $this->assertArrayNotHasKey('approval_rate', $trust);
        Http::assertNothingSent();
    }

    public function test_draft_and_scheduled_never_counted_as_published(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        foreach (['draft', 'scheduled', 'submitted'] as $status) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'publish_status' => $status,
                'metadata' => ['manager' => ['prepared_by' => 'greplio_content_manager']],
            ]);
        }

        $trust = app(GreplioTrustSummaryService::class)->summaryFor($tenant);

        $this->assertSame(0, $trust['content']['published_verified']);
    }

    public function test_tenant_isolation_of_explanations(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenantA = $this->createTenant();
        $this->reviewDecisionFixture($tenantA);
        $this->explanation()->prepare($tenantA, $this->adminFor($tenantA));

        $tenantB = $this->createTenant();
        $this->assertNull($this->explanation()->latestAccepted((int) $tenantB->id));
        $this->assertNotNull($this->explanation()->latestAccepted((int) $tenantA->id));
    }

    public function test_brief_attaches_explanation_and_trust(): void
    {
        Http::fake(['https://deepseek.test/responses' => Http::response($this->aiResponse($this->acceptingOutput()))]);
        $tenant = $this->createTenant();
        $this->reviewDecisionFixture($tenant);
        $user = $this->adminFor($tenant);
        $this->explanation()->prepare($tenant, $user);

        $brief = app(GreplioManagerBriefService::class)->briefFor($tenant, $user);

        $this->assertNotNull($brief['executive_explanation']);
        $this->assertTrue($brief['metrics']['next_best_action_explanation_present']);
        $this->assertNotNull($brief['trust_summary']);
        $this->assertSame('review_human_decision', $brief['metrics']['next_best_action_winner_action_type']);
    }

    private function explanation(): GreplioNextBestActionExplanationService
    {
        return app(GreplioNextBestActionExplanationService::class);
    }

    private function nba(): GreplioNextBestActionService
    {
        return app(GreplioNextBestActionService::class);
    }

    private function fingerprintOf(Tenant $tenant): string
    {
        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        return $this->explanation()->fingerprint($this->explanation()->evidencePacket($tenant, $nba));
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
            'name' => $name ?? 'Berăria Veche',
            'city' => 'Iași',
            'state' => null,
            'country' => 'RO',
            'status' => LocationStatus::ACTIVE,
            'latitude' => 47.1814853,
            'longitude' => 27.5722627,
        ]);
    }

    private function reviewDecisionFixture(Tenant $tenant): void
    {
        $location = $this->location($tenant);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'rating' => 2,
            'reviewed_at' => now()->subDays(2),
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function acceptingOutput(): array
    {
        return [
            'priority_summary' => 'One review for Berăria Veche needs your decision before lower-priority growth work.',
            'why_now' => 'Greplio flagged it because it may involve a reputation/policy issue that needs human judgment.',
            'greplio_already_did' => 'Greplio has analyzed the review and prepared the relevant next step where supported.',
            'after_you_act' => 'Open Reviews to decide how to handle it.',
            'caveat' => 'Observed risk is a Greplio classification; it is not a confirmed Google policy violation.',
        ];
    }

    /**
     * @param  array<string, mixed>|string  $structured
     * @return array<string, mixed>
     */
    private function aiResponse(array|string $structured): array
    {
        $content = is_array($structured) ? json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $structured;

        return [
            'id' => 'resp_deepseek_5b',
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => $content,
                ]],
            ]],
            'usage' => [
                'input_tokens' => 900,
                'output_tokens' => 1200,
                'output_tokens_details' => [
                    'reasoning_tokens' => 700,
                ],
            ],
        ];
    }
}
