<?php

namespace Tests\Feature;

use App\Constants\LocationSocialDestinationStatus;
use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\SocialConnectionStatus;
use App\Constants\SocialPlatform;
use App\Constants\SocialWorkspaceRole;
use App\Constants\SocialWorkspaceStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioManagerBriefService;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Step 5A — Greplio Next Best Action foundation.
 *
 * Deterministic arbitration over specialized manager outputs: exactly one
 * primary action, no AI, no providers, no writes, stable tie-breaking, and
 * cross-manager deduplication. Specialized managers remain authoritative.
 */
class GreplioNextBestActionStep5ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.local_visibility.enabled', false);
        config()->set('services.greplio.local_visibility.max_terms_per_location', 5);
        config()->set('services.greplio.local_visibility.market_references', [
            'jersey city' => 'Jersey City,New Jersey,United States',
        ]);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_no_candidates_returns_safe_no_action_state(): void
    {
        $tenant = $this->createTenant();
        $this->visibilityLocation($tenant);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertNull($nba['winner']);
        $this->assertSame(0, $nba['total_candidates']);
        $this->assertNull($nba['why_winner_beat_runner_up']);
        Http::assertNothingSent();
    }

    public function test_visibility_opportunity_supported_as_growth(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->visibilityOpportunityFixture($location);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertNotNull($nba['winner']);
        $this->assertSame('visibility_opportunity', $nba['winner']['action_type']);
        $this->assertSame('local_visibility', $nba['winner']['deep_link']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_PURSUE_GROWTH_OPPORTUNITY, $nba['winner']['priority_class']);
        $this->assertSame((int) $location->id, $nba['winner']['target_location_id']);
        $this->assertSame(1, $nba['total_candidates']);
    }

    public function test_review_candidate_outranks_visibility_growth(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->visibilityOpportunityFixture($location);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('answer_review', $nba['winner']['action_type']);
        $this->assertTrue($nba['winner']['needs_human']);
        $this->assertSame('reviews', $nba['winner']['deep_link']);
        $this->assertSame((int) $location->id, $nba['winner']['target_location_id']);
        $this->assertSame(2, $nba['total_candidates']);
        $this->assertNotNull($nba['why_winner_beat_runner_up']);
        $this->assertSame('visibility_opportunity', $nba['runner_up']['action_type']);
    }

    public function test_reputation_risk_outranks_growth(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->visibilityOpportunityFixture($location);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_human_decision', $nba['winner']['action_type']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_PROTECT_CUSTOMER_REPUTATION, $nba['winner']['priority_class']);
    }

    public function test_prepared_post_connection_blocker_is_high_priority(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->managerPreparedPost($location);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('connect_google_for_prepared_post', $nba['winner']['action_type']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_UNBLOCK_PREPARED_VALUE, $nba['winner']['priority_class']);
        $this->assertTrue($nba['winner']['blocks_existing_value']);
        $this->assertTrue($nba['winner']['prepared_work_exists']);
        $this->assertSame('locations', $nba['winner']['deep_link']);
    }

    public function test_prepared_post_ready_for_review_supported(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->managerPreparedPost($location);
        $this->verifiedDestination($location);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_prepared_post', $nba['winner']['action_type']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_REVIEW_PREPARED_WORK, $nba['winner']['priority_class']);
        $this->assertTrue($nba['winner']['prepared_work_exists']);
        $this->assertSame('google_posts', $nba['winner']['deep_link']);
    }

    public function test_visibility_already_handled_never_duplicates_content_action(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->visibilityOpportunityFixture($location);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 5,
            'latest_post_at' => now()->subDays(60),
            'days_since_latest_post' => 60,
            'synced_at' => now(),
        ]);
        $this->managerPreparedPost($location);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));
        $types = array_column($nba['candidates_considered'], 'action_type');

        $this->assertNotContains('visibility_opportunity', $types);
        $this->assertContains('connect_google_for_prepared_post', $types);
        $this->assertCount(1, $nba['candidates_considered']);
    }

    public function test_profile_foundational_gap_supported(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone'],
            'synced_at' => now(),
        ]);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('profile_foundational_gap', $nba['winner']['action_type']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_FIX_FOUNDATIONAL_PROFILE_GAP, $nba['winner']['priority_class']);
        $this->assertSame('profile_health', $nba['winner']['deep_link']);
    }

    public function test_review_reply_approval_is_prepared_work(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_reply_approval', $nba['winner']['action_type']);
        $this->assertSame(GreplioNextBestActionService::PRIORITY_REVIEW_PREPARED_WORK, $nba['winner']['priority_class']);
        $this->assertTrue($nba['winner']['prepared_work_exists']);
    }

    public function test_resolved_review_removes_candidate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);
        $this->assertSame('answer_review', $this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']['action_type']);

        $review->forceFill(['is_answered' => true, 'has_owner_answer' => true])->save();

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));
        $this->assertNull($nba['winner']);
    }

    public function test_published_post_removes_content_candidate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $post = $this->managerPreparedPost($location);
        $this->assertSame('connect_google_for_prepared_post', $this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']['action_type']);

        $post->forceFill(['publish_status' => 'published', 'provider_confirmed_at' => now()])->save();

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));
        $this->assertNull($nba['winner']);
    }

    public function test_google_reconnect_changes_blocker_to_review(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->managerPreparedPost($location);
        $this->assertSame('connect_google_for_prepared_post', $this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']['action_type']);

        $this->verifiedDestination($location);
        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('review_prepared_post', $nba['winner']['action_type']);
    }

    public function test_fixed_profile_issue_removes_candidate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $snapshot = LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone'],
            'synced_at' => now(),
        ]);
        $this->assertSame('profile_foundational_gap', $this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']['action_type']);

        $snapshot->forceFill(['missing_profile_fields' => []])->save();

        $this->assertNull($this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']);
    }

    public function test_resolved_visibility_opportunity_removes_candidate(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $term = $this->term($location, 'bars jersey city');
        $this->dualSnapshots($term, near: 1, market: 31);
        $this->assertSame('visibility_opportunity', $this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']['action_type']);

        // Market improves to #1 => strong_both => no action.
        $snapshot = LocationVisibilitySnapshot::query()
            ->where('tracked_term_id', $term->id)
            ->where('metadata->origin_role', 'market_reference')
            ->latest('searched_at')
            ->firstOrFail();
        $snapshot->forceFill(['target_found' => true, 'target_position' => 1])->save();

        $this->assertNull($this->nba()->determineFor($tenant, $this->adminFor($tenant))['winner']);
    }

    public function test_cross_location_arbitration_picks_higher_priority_location(): void
    {
        $tenant = $this->createTenant();
        $visibilityLocation = $this->visibilityLocation($tenant, 'Alpha Spot');
        $this->visibilityOpportunityFixture($visibilityLocation);
        $reviewLocation = $this->visibilityLocation($tenant, 'Beta Spot');
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $reviewLocation->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('answer_review', $nba['winner']['action_type']);
        $this->assertSame('Beta Spot', $nba['winner']['target_location_name']);
    }

    public function test_deterministic_tie_breaking_stable_across_runs(): void
    {
        $tenant = $this->createTenant();
        $locationA = $this->visibilityLocation($tenant, 'Alpha Spot');
        $this->visibilityOpportunityFixture($locationA);
        $locationB = $this->visibilityLocation($tenant, 'Beta Spot');
        $this->visibilityOpportunityFixture($locationB);

        $first = $this->nba()->determineFor($tenant, $this->adminFor($tenant));
        $second = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame($first['winner']['stable_key'], $second['winner']['stable_key']);
        $this->assertNotNull($first['winner']);
    }

    public function test_same_resource_duplicate_suppressed(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $first = $this->managerPreparedPost($location);
        // Second prepared post for the same location — same stable resource.
        $second = $this->managerPreparedPost($location);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame(1, $nba['total_candidates']);
        $this->assertSame((int) $second->id, $nba['winner']['target_resource_id']);
        $this->assertNotSame((int) $first->id, $nba['winner']['target_resource_id']);
    }

    public function test_ai_text_cannot_change_priority(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->visibilityOpportunityFixture($location);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);

        // Arbitrary "AI prose" in the visibility decision must not matter.
        $decision = app(LocalVisibilityManagerDecisionService::class)->decisionFor($location);
        $decision['ai'] = ['summary' => 'This visibility issue is the most urgent thing in the world.'];

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('answer_review', $nba['winner']['action_type']);
    }

    public function test_greplio_handling_candidate_is_not_human_task(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 3,
            'latest_post_at' => now()->subDays(60),
            'days_since_latest_post' => 60,
            'synced_at' => now(),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'suggested',
            'title' => 'Rooftop weekend',
            'generated_at' => now(),
        ]);
        $this->verifiedDestination($location);

        $nba = $this->nba()->determineFor($tenant, $this->adminFor($tenant));

        $this->assertSame('content_opportunity', $nba['winner']['action_type']);
        $this->assertFalse($nba['winner']['needs_human']);
        $this->assertTrue($nba['winner']['greplio_already_handling']);
    }

    public function test_brief_delegates_to_canonical_nba(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->visibilityOpportunityFixture($location);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'has_owner_answer' => false,
            'reviewed_at' => now()->subDay(),
        ]);
        $user = $this->adminFor($tenant);

        $brief = app(GreplioManagerBriefService::class)->briefFor($tenant, $user);

        $this->assertSame(2, $brief['metrics']['next_best_action_total_candidates']);
        $this->assertSame('answer_review', $brief['metrics']['next_best_action_winner_action_type']);
        $this->assertSame('reviews', $brief['next_opportunity']['link']);
        $this->assertSame($location->name, $brief['metrics']['next_best_action_winner_location_name']);
    }

    public function test_dashboard_shows_a_single_priority_action_on_the_status_hero(): void
    {
        $tenant = $this->createTenant();
        $location = $this->visibilityLocation($tenant);
        $this->visibilityOpportunityFixture($location);
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $html = (string) $this->get(Dashboard::getUrl(tenant: $tenant))->getContent();

        $this->assertLessThanOrEqual(1, substr_count($html, 'data-greplio-primary-cta'));
        $this->assertStringNotContainsString('next_best_action_tasks', $html);
        Http::assertNothingSent();
    }

    private function nba(): GreplioNextBestActionService
    {
        return app(GreplioNextBestActionService::class);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function visibilityLocation(Tenant $tenant, ?string $name = null): Location
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Rooftop At Exchange Place',
            'city' => 'Jersey City',
            'state' => 'NJ',
            'country' => 'US',
            'status' => LocationStatus::ACTIVE,
            'address_line_1' => '1 Exchange Place',
            'formatted_address' => '1 Exchange Place, Jersey City, NJ',
            'latitude' => 40.7157003,
            'longitude' => -74.0337627,
        ]);

        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJS41uHKlQwokRw7d-cj2eWew',
            'last_verified_at' => now(),
        ]);

        return $location;
    }

    private function term(Location $location, string $term): LocationVisibilityTerm
    {
        return LocationVisibilityTerm::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'term' => $term,
            'source_type' => LocationVisibilityTerm::SOURCE_EXPLICIT,
            'metadata' => [
                'provenance' => 'test fixture provenance',
                'intent_class' => app(LocationVisibilityTermService::class)->classifyIntent($term, $location),
            ],
        ]);
    }

    private function visibilityOpportunityFixture(Location $location): void
    {
        $this->dualSnapshots($this->term($location, 'bars jersey city'), near: 1, market: 31, previousMarket: 29);
        $this->dualSnapshots($this->term($location, 'rooftop bar jersey city'), near: 1, market: 1);
    }

    private function dualSnapshots(
        LocationVisibilityTerm $term,
        int $near,
        int $market,
        ?int $previousMarket = null,
    ): void {
        if ($previousMarket !== null) {
            $previous = $this->snapshot($term, 'market_reference', found: true, position: $previousMarket, hoursAgo: 25);
            $this->createResult($previous, $previousMarket, 'Rooftop At Exchange Place', 'ChIJS41uHKlQwokRw7d-cj2eWew', isTarget: true);
        }
        $nearSnapshot = $this->snapshot($term, 'near_premises', found: true, position: $near, hoursAgo: 2);
        $marketSnapshot = $this->snapshot($term, 'market_reference', found: true, position: $market, hoursAgo: 1);
        $this->createResult($nearSnapshot, $near, 'Rooftop At Exchange Place', 'ChIJS41uHKlQwokRw7d-cj2eWew', isTarget: true);
        $this->createResult($marketSnapshot, $market, 'Rooftop At Exchange Place', 'ChIJS41uHKlQwokRw7d-cj2eWew', isTarget: true);
    }

    private function snapshot(
        LocationVisibilityTerm $term,
        string $originRole,
        bool $found,
        ?int $position,
        int $hoursAgo,
    ): LocationVisibilitySnapshot {
        $originType = $originRole === 'market_reference' ? 'location_name' : 'location_coordinate';
        $originLabel = $originRole === 'market_reference'
            ? 'market_reference:location_name:Jersey City,New Jersey,United States'
            : 'near_premises:location_coordinate:40.7157003,-74.0337627,14z';

        return LocationVisibilitySnapshot::factory()->create([
            'tenant_id' => $term->tenant_id,
            'location_id' => $term->location_id,
            'tracked_term_id' => $term->id,
            'searched_at' => now()->subHours($hoursAgo),
            'search_origin_latitude' => $originRole === 'near_premises' ? 40.7157003 : null,
            'search_origin_longitude' => $originRole === 'near_premises' ? -74.0337627 : null,
            'search_origin_label' => $originLabel,
            'target_found' => $found,
            'target_position' => $position,
            'result_count' => 1,
            'metadata' => [
                'origin_role' => $originRole,
                'origin_type' => $originType,
                'origin_label' => $originLabel,
            ],
        ]);
    }

    private function createResult(
        LocationVisibilitySnapshot $snapshot,
        int $position,
        string $name,
        ?string $placeId = null,
        bool $isTarget = false,
    ): LocationVisibilityResult {
        return LocationVisibilityResult::factory()->create([
            'snapshot_id' => $snapshot->id,
            'position' => $position,
            'business_name' => $name,
            'place_id' => $placeId,
            'is_target' => $isTarget,
            'metadata' => ['metric_source' => 'provider_reported_google_maps_result'],
        ]);
    }

    private function managerPreparedPost(Location $location): LocationSeoSuggestion
    {
        return LocationSeoSuggestion::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'title' => 'Prepared manager post',
            'suggestion_type' => 'google_post',
            'publish_status' => 'draft',
            'metadata' => [
                'manager' => ['prepared_by' => 'greplio_content_manager'],
            ],
        ]);
    }

    private function verifiedDestination(Location $location): void
    {
        $workspace = SocialWorkspace::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => SocialWorkspaceStatus::ACTIVE,
        ]);
        $channelId = 'channel_'.Str::uuid();
        $connection = SocialConnection::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_workspace_id' => $workspace->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'status' => SocialConnectionStatus::CONNECTED,
            'selected_channel_id' => $channelId,
        ]);
        $destination = SocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'social_connection_id' => $connection->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'external_channel_id' => $channelId,
        ]);
        LocationSocialDestination::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'social_workspace_id' => $workspace->id,
            'social_connection_id' => $connection->id,
            'social_destination_id' => $destination->id,
            'provider' => SocialPlatform::GOOGLE_BUSINESS,
            'provider_channel_id' => $channelId,
            'role' => SocialWorkspaceRole::PRIMARY,
            'status' => LocationSocialDestinationStatus::VERIFIED,
            'verified_at' => now(),
        ]);
    }
}
