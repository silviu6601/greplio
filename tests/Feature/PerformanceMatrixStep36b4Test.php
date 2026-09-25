<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Widgets\GreplioPerformanceMatrixWidget;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\CustomerIssue;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use App\Services\Greplio\Reporting\PerformanceMatrixService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 36B.4 — Performance over time matrix.
 */
class PerformanceMatrixStep36b4Test extends FeatureTest
{
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-09-25 12:00:00');
    }

    public function test_period_columns_use_canonical_boundaries_and_equal_length_comparisons(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $matrix = $this->matrix($tenant, [$location->id]);
        $periods = collect($matrix['periods'])->keyBy('key');
        $now = $this->now();

        $this->assertSame($now->subHours(24)->toIso8601String(), $periods['24h']['start']);
        $this->assertSame($now->subHours(48)->toIso8601String(), $periods['24h']['comparison_start']);
        $this->assertSame($now->subDays(30)->toIso8601String(), $periods['30d']['start']);
        $this->assertSame($now->subDays(60)->toIso8601String(), $periods['30d']['comparison_start']);
        $this->assertSame($now->subDays(90)->toIso8601String(), $periods['90d']['start']);
        $this->assertSame($now->subDays(180)->toIso8601String(), $periods['180d']['start']);
        $this->assertSame($now->subDays(360)->toIso8601String(), $periods['180d']['comparison_start']);
        $this->assertSame($now->subDays(365)->toIso8601String(), $periods['365d']['start']);
        $this->assertSame($now->subDays(730)->toIso8601String(), $periods['365d']['comparison_start']);

        // Two reviews inside the last 24h, one inside the preceding 24h.
        $this->review($tenant, $location, 5, $now->subHours(5));
        $this->review($tenant, $location, 5, $now->subHours(20));
        $this->review($tenant, $location, 4, $now->subHours(25));

        $cell = $this->cell($this->matrix($tenant, [$location->id]), 'new_reviews', '24h');

        $this->assertSame('2', $cell['value']);
        $this->assertSame(1, $cell['previous']);
        $this->assertSame('+1 · +100.0%', $cell['change']);
    }

    public function test_official_rating_and_review_totals_come_from_profile_snapshots_only(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $this->snapshot($tenant, $location, rating: 4.4, reviewCount: 90, syncedAt: $now->subDays(32));
        $this->snapshot($tenant, $location, rating: 4.5, reviewCount: 100, syncedAt: $now->subDays(1));

        // Synced review rows must never be able to move the official totals.
        foreach (range(1, 25) as $i) {
            $this->review($tenant, $location, 5, $now->subDays(2)->addMinutes($i));
        }

        $matrix = $this->matrix($tenant, [$location->id]);

        $rating = $this->cell($matrix, 'overall_rating', '30d');
        $this->assertSame('4.50', $this->metricRow($matrix, 'overall_rating')['current']);
        $this->assertSame('+0.10', $rating['change']);

        $total = $this->cell($matrix, 'total_reviews', '30d');
        $this->assertSame('100', $this->metricRow($matrix, 'total_reviews')['current']);
        $this->assertSame('+10 · +11.1%', $total['change']);
    }

    public function test_history_boundary_without_a_profile_snapshot_is_reported_not_guessed(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $this->snapshot($tenant, $location, rating: 4.5, reviewCount: 100, syncedAt: $now->subDay());
        $this->snapshot($tenant, $location, rating: 4.4, reviewCount: 90, syncedAt: $now->subDays(32));

        $matrix = $this->matrix($tenant, [$location->id]);

        $this->assertSame('ok', $this->cell($matrix, 'overall_rating', '30d')['state']);
        $this->assertSame('not_enough_history', $this->cell($matrix, 'overall_rating', '90d')['state']);
        $this->assertSame('not_enough_history', $this->cell($matrix, 'overall_rating', '365d')['state']);
        $this->assertSame('not_enough_history', $this->cell($matrix, 'total_reviews', '180d')['state']);
    }

    public function test_star_activity_counts_observed_period_reviews_by_star(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $this->review($tenant, $location, 5, $now->subDays(2));
        $this->review($tenant, $location, 5, $now->subDays(3));
        $this->review($tenant, $location, 4, $now->subDays(4));
        $this->review($tenant, $location, 1, $now->subDays(5));
        $this->review($tenant, $location, 1, $now->subDays(45));

        $matrix = $this->matrix($tenant, [$location->id]);

        $this->assertSame('4', $this->cell($matrix, 'new_reviews', '30d')['value']);
        $this->assertSame('2', $this->cell($matrix, 'new_5_star_reviews', '30d')['value']);
        $this->assertSame('1', $this->cell($matrix, 'new_4_star_reviews', '30d')['value']);
        $this->assertSame('0', $this->cell($matrix, 'new_3_star_reviews', '30d')['value']);
        $this->assertSame('1', $this->cell($matrix, 'new_1_star_reviews', '30d')['value']);

        // The 45-day-old 1-star review belongs to the previous window only.
        $this->assertSame(1, $this->cell($matrix, 'new_1_star_reviews', '30d')['previous']);
    }

    public function test_percentage_rules_cover_normal_zero_and_drop_to_zero_baselines(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        // previous = 0, current > 0
        $this->review($tenant, $location, 5, $now->subDays(2));
        $this->assertSame('+1', $this->cell($this->matrix($tenant, [$location->id]), 'new_reviews', '30d')['change']);

        // current = 0, previous > 0
        $this->review($tenant, $location, 5, $now->subDays(45));
        Review::query()->where('location_id', $location->id)->where('created_at', '>=', $now->subDays(10))->delete();
        $this->assertSame('1 previous period', $this->cell($this->matrix($tenant, [$location->id]), 'new_reviews', '30d')['change']);

        // previous = 0, current = 0
        Review::query()->where('location_id', $location->id)->delete();
        $zero = $this->cell($this->matrix($tenant, [$location->id]), 'new_reviews', '30d');
        $this->assertSame('0', $zero['value']);
        $this->assertNull($zero['change'], 'a zero change shows the value only');
    }

    public function test_rating_change_is_an_absolute_delta_never_a_percentage(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $this->snapshot($tenant, $location, rating: 4.4, reviewCount: 100, syncedAt: $now->subDays(35));
        $this->snapshot($tenant, $location, rating: 4.29, reviewCount: 120, syncedAt: $now->subDay());

        $cell = $this->cell($this->matrix($tenant, [$location->id]), 'overall_rating', '30d');

        $this->assertSame('4.29', $this->metricRow($this->matrix($tenant, [$location->id]), 'overall_rating')['current']);
        $this->assertSame('−0.11', $cell['change']);
        $this->assertStringNotContainsString('%', (string) $cell['change']);
        $this->assertSame('warning', $cell['semantic']);
    }

    public function test_qr_scans_count_measured_locations_and_never_double_count_legacy(): void
    {
        [$tenant, $user, $locationA, $locationB] = $this->fixture();
        $now = $this->now();

        $asset = ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $locationA->id]);
        ReviewRequestAssetScanEvent::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationA->id,
            'review_request_asset_id' => $asset->id,
            'scanned_at' => $now->subDays(3),
        ]);

        $matrix = $this->matrix($tenant, [$locationA->id, $locationB->id]);
        $cell = $this->cell($matrix, 'qr_scans', '30d');

        $this->assertSame('2', $cell['value']);
        $this->assertStringContainsString('1 of 2', (string) $cell['tooltip']);

        // A location with no review QR asset is not a measured zero.
        $single = $this->matrix($tenant, [$locationB->id]);
        $this->assertSame('not_measured', $this->cell($single, 'qr_scans', '30d')['state']);

        // A legacy single-scan asset (no event rows) is counted exactly once.
        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locationB->id,
            'scan_count' => 1,
            'last_scanned_at' => $now->subDays(5),
        ]);

        $legacy = $this->matrix($tenant, [$locationB->id]);
        $this->assertSame('1', $this->cell($legacy, 'qr_scans', '30d')['value']);
        $this->assertSame('+1', $this->cell($legacy, 'qr_scans', '30d')['change']);
    }

    public function test_period_metrics_use_the_canonical_timestamp_not_current_state(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $review = $this->review($tenant, $location, 5, $now->subDays(2));

        // Draft prepared 40 days ago but published 2 days ago.
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'created_at' => $now->subDays(40),
            'published_at' => $now->subDays(2),
        ]);

        // Post created today but published to Google 45 days ago.
        LocationBusinessPost::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'post_date' => $now->subDays(45),
            'created_at' => $now->subDay(),
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggested_post_title' => 'Prepared post',
            'created_at' => $now->subDays(4),
        ]);

        ContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => $now->subDays(6),
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);

        $this->assertSame('0', $this->cell($matrix, 'replies_prepared', '30d')['value'], 'prepared uses created_at');
        $this->assertSame('1', $this->cell($matrix, 'replies_published', '30d')['value'], 'published uses published_at');
        $this->assertSame('0', $this->cell($matrix, 'posts_published', '30d')['value'], 'published posts use post_date');
        $this->assertSame('1', $this->cell($matrix, 'posts_published', '90d')['value']);
        $this->assertSame('1', $this->cell($matrix, 'post_drafts_created', '30d')['value'], 'drafts use created_at');
        $this->assertSame('1', $this->cell($matrix, 'content_ideas_created', '30d')['value']);
    }

    public function test_customer_problems_use_the_canonical_grouped_board_not_raw_rows(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        // Five raw analysed review rows for the SAME canonical problem
        // (location + problem identity) must be ONE customer problem.
        foreach (range(1, 5) as $i) {
            $review = $this->review($tenant, $location, 2, $now->subDays(2)->addMinutes($i));
            CustomerIssue::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'status' => CustomerIssueStatus::NEEDS_ATTENTION,
                'created_at' => $now->subDays(2)->addMinutes($i),
            ]);
        }

        // A second location contributes two more raw rows of another problem.
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second']);

        foreach (range(1, 2) as $i) {
            $review = $this->review($tenant, $locationB, 1, $now->subDays(3)->addMinutes($i));
            CustomerIssue::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $locationB->id,
                'review_id' => $review->id,
                'status' => CustomerIssueStatus::WATCHING,
                'created_at' => $now->subDays(3),
            ]);
        }

        $board = app(CustomerIssueProblemBoard::class);
        $expected = $board->counts($tenant);

        // 7 raw customer_issues rows, but only 2 canonical problems.
        $this->assertSame(7, CustomerIssue::query()->count());
        $this->assertSame(1, $expected['needs_attention']);
        $this->assertSame(1, $expected['watching']);

        $matrix = $this->matrix($tenant, [$location->id, $locationB->id]);
        $strip = collect($matrix['current_status'])->keyBy('key');

        $this->assertSame('1', $strip['problems_needing_attention']['value']);
        $this->assertSame('1', $strip['problems_watching']['value']);
        $this->assertSame('1', $this->metricRow($matrix, 'customer_problems_needing_attention')['current']);
        $this->assertSame('1', $this->metricRow($matrix, 'customer_problems_watching')['current']);

        // Raw review-level counters must not appear as business problems.
        $keys = collect($matrix['categories'])->flatMap(fn (array $c): array => array_column($c['metrics'], 'key'))->all();
        $this->assertNotContains('new_customer_problems', $keys);
        $this->assertNotContains('problems_resolved', $keys);
        $this->assertNotContains('open_customer_problems', $keys);

        // Location scope applies to the canonical grouping too.
        $single = collect($this->matrix($tenant, [$location->id])['current_status'])->keyBy('key');
        $this->assertSame('1', $single['problems_needing_attention']['value']);
        $this->assertSame('0', $single['problems_watching']['value']);
    }

    public function test_post_drafts_metric_is_named_for_what_it_counts(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggested_post_title' => 'Draft',
            'created_at' => $now->subDays(3),
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);
        $row = $this->metricRow($matrix, 'post_drafts_created');

        $this->assertSame('Post drafts created', $row['label']);
        $this->assertTrue($row['secondary']);
        $this->assertStringContainsString('drafts are not published posts', $row['tooltip']);
        $this->assertSame('1', $row['cells']['30d']['value']);

        $labels = collect($matrix['categories'])->flatMap(fn (array $c): array => array_column($c['metrics'], 'label'))->all();
        $this->assertNotContains('Google posts prepared', $labels);
    }

    public function test_unpublished_google_posts_are_never_counted_as_published(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        // A Greplio draft WITH a scheduled date is not a published post.
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'publish_status' => 'draft',
            'scheduled_for' => $now->subDays(2),
            'created_at' => $now->subDays(4),
        ]);

        // A ready-but-unpublished draft is not a published post either.
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'publish_status' => 'ready',
            'created_at' => $now->subDays(3),
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);
        $this->assertSame('0', $this->cell($matrix, 'posts_published', '30d')['value'], 'drafts and ready rows are not published posts');

        // A provider-observed post on the profile IS the published event.
        LocationBusinessPost::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'post_date' => $now->subDays(5),
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);
        $this->assertSame('1', $this->cell($matrix, 'posts_published', '30d')['value']);
        $this->assertSame('0', $this->cell($matrix, 'posts_published', '24h')['value'], 'the publication timestamp lands in the correct period');

        // A Greplio-published suggestion is a draft-pipeline row, never double
        // counted as a profile post by this metric.
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'publish_status' => 'published',
            'published_at' => $now->subDays(2),
            'provider_confirmed_at' => $now->subDays(2),
            'created_at' => $now->subDays(6),
        ]);

        $this->assertSame('1', $this->cell($this->matrix($tenant, [$location->id]), 'posts_published', '30d')['value'], 'one profile post, no double count');
    }

    public function test_content_ideas_are_labelled_as_created_not_prepared(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        // An idea that was never turned into prepared content.
        $idea = ContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'created_at' => $now->subDays(2),
        ]);
        $this->assertNull($idea->prepared_as_post_id);

        $matrix = $this->matrix($tenant, [$location->id]);
        $row = $this->metricRow($matrix, 'content_ideas_created');

        $this->assertSame('Content ideas created', $row['label']);
        $this->assertStringContainsString('identified', $row['tooltip']);
        $this->assertSame('1', $row['cells']['30d']['value']);

        $keys = collect($matrix['categories'])->flatMap(fn (array $c): array => array_column($c['metrics'], 'key'))->all();
        $labels = collect($matrix['categories'])->flatMap(fn (array $c): array => array_column($c['metrics'], 'label'))->all();

        $this->assertNotContains('content_ideas_prepared', $keys);
        $this->assertNotContains('Content ideas prepared', $labels);
    }

    public function test_reply_publication_requires_published_state_not_just_a_timestamp(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();
        $reviewA = $this->review($tenant, $location, 5, $now->subDays(6));
        $reviewB = $this->review($tenant, $location, 5, $now->subDays(6));
        $reviewC = $this->review($tenant, $location, 5, $now->subDays(6));

        // Prepared draft (created, never published).
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewA->id,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'created_at' => $now->subDays(3),
            'published_at' => null,
        ]);

        // Blocked attempt that wrongly carries a timestamp must NOT be published.
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewB->id,
            'publish_status' => ReviewReplyPublishStatus::PUBLISH_BLOCKED,
            'created_at' => $now->subDays(3),
            'published_at' => $now->subDays(2),
        ]);

        // Genuinely published reply.
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewC->id,
            'publish_status' => ReviewReplyPublishStatus::PUBLISHED,
            'created_at' => $now->subDays(4),
            'published_at' => $now->subDays(1),
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);

        $this->assertSame('3', $this->cell($matrix, 'replies_prepared', '30d')['value'], 'every created reply draft is prepared work');
        $this->assertSame('1', $this->cell($matrix, 'replies_published', '30d')['value'], 'only the published state counts');
    }

    public function test_review_invitation_sent_and_profile_fix_contracts(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);

        // Pending recipient: never sent.
        ReviewRequestCampaignRecipient::factory()->create([
            'campaign_id' => $campaign->id,
            'status' => 'pending',
            'sent_at' => null,
        ]);
        // Actually sent recipient.
        ReviewRequestCampaignRecipient::factory()->create([
            'campaign_id' => $campaign->id,
            'status' => 'sent',
            'sent_at' => $now->subDays(2),
        ]);

        // Detected but unverified fix.
        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'missing_phone',
            'first_detected_at' => $now->subDays(3),
            'verified_fixed_at' => null,
            'resolution_source' => null,
        ]);
        // Suggested "done" claim with a timestamp but no verification.
        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'missing_website',
            'first_detected_at' => $now->subDays(3),
            'verified_fixed_at' => $now->subDays(2),
            'resolution_source' => 'customer_marked_done',
        ]);
        // Verified fix.
        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'missing_hours',
            'first_detected_at' => $now->subDays(5),
            'verified_fixed_at' => $now->subDays(1),
            'resolution_source' => GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED,
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);

        $this->assertSame('1', $this->cell($matrix, 'review_invitations_sent', '30d')['value'], 'an unsent recipient is not a send');
        $this->assertSame('3', $this->cell($matrix, 'profile_problems_detected', '30d')['value']);
        $this->assertSame('1', $this->cell($matrix, 'profile_problems_verified_fixed', '30d')['value'], 'only verified fixes count');
    }

    public function test_review_activity_uses_the_canonical_observation_timestamp(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        // Observed (first recorded) 3 days ago, but the Google review itself is
        // older: the metric is the observation event, and it says so.
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'created_at' => $now->subDays(3),
            'reviewed_at' => $now->subDays(400),
        ]);

        // Observed 40 days ago: previous window only.
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 5,
            'created_at' => $now->subDays(40),
            'reviewed_at' => $now->subDays(40),
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);
        $row = $this->metricRow($matrix, 'new_reviews');

        $this->assertSame('1', $row['cells']['30d']['value']);
        $this->assertSame(1, $row['cells']['30d']['previous']);
        $this->assertStringContainsString('first recorded', $row['tooltip']);
    }

    public function test_profile_problem_metrics_use_their_own_timestamps(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'first_detected_at' => $now->subDays(4),
            'verified_fixed_at' => $now->subDays(2),
            'resolution_source' => GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED,
        ]);

        $matrix = $this->matrix($tenant, [$location->id]);

        $this->assertSame('1', $this->cell($matrix, 'profile_problems_detected', '30d')['value']);
        $this->assertSame('1', $this->cell($matrix, 'profile_problems_verified_fixed', '30d')['value']);
    }

    public function test_matrix_is_scoped_to_the_tenant_and_the_selected_locations(): void
    {
        [$tenant, $user, $locationA, $locationB] = $this->fixture();
        $now = $this->now();

        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);

        $this->review($tenant, $locationA, 5, $now->subDays(2));
        $this->review($tenant, $locationB, 5, $now->subDays(2));
        $this->review($otherTenant, $otherLocation, 1, $now->subDays(2));

        $all = $this->matrix($tenant, [$locationA->id, $locationB->id]);
        $this->assertSame('2', $this->cell($all, 'new_reviews', '30d')['value']);

        $single = $this->matrix($tenant, [$locationA->id]);
        $this->assertSame('1', $this->cell($single, 'new_reviews', '30d')['value']);
        $this->assertSame(1, $single['location_count']);
    }

    public function test_widget_renders_five_period_columns_six_categories_and_definitions(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        Http::fake();
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $html = Livewire::test(GreplioPerformanceMatrixWidget::class)
            ->assertOk()
            ->assertSee('Performance over time')
            ->assertSee('How are these calculated?')
            ->html();

        $this->assertSame(5, substr_count($html, 'data-greplio-matrix-column='), 'five period columns are rendered');
        $this->assertSame(6, substr_count($html, 'data-greplio-matrix-category='));
        $this->assertSame(19, substr_count($html, 'data-greplio-metric-row='));
        $this->assertStringContainsString('data-greplio-matrix-period-chips', $html);
        $this->assertStringContainsString('data-greplio-matrix-location', $html);
    }

    public function test_current_status_strip_replaces_the_current_column(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        Livewire::test(GreplioPerformanceMatrixWidget::class)
            ->assertOk()
            ->assertSee('Google rating')
            ->assertSee('Problems need attention')
            ->assertSee('Problems being watched')
            ->assertSee('Locations monitored')
            ->assertSee('Google reviews')
            ->assertSee('Unanswered reviews')
            ->assertDontSee('>Current<', false);

        $html = Livewire::test(GreplioPerformanceMatrixWidget::class)->html();

        $this->assertSame(1, substr_count($html, 'data-greplio-matrix-current-status'));
        $this->assertSame(6, substr_count($html, 'data-greplio-current-status-item='));
    }

    public function test_category_chips_filter_the_table_without_losing_the_result(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $component = Livewire::test(GreplioPerformanceMatrixWidget::class)
            ->assertOk()
            ->assertSee('data-greplio-matrix-category-chips', false);

        $html = $component->html();
        $this->assertSame(7, substr_count($html, 'data-greplio-matrix-category-chip='), 'All + 6 categories');

        $filtered = $component->call('selectCategory', 'content')->assertSet('matrixCategory', 'content')->html();

        $this->assertSame(1, substr_count($filtered, 'data-greplio-matrix-category="content"'));
        $this->assertSame(3, substr_count($filtered, 'data-greplio-metric-row='));
        $this->assertStringContainsString('data-greplio-metric-row="post_drafts_created"', $filtered);
        $this->assertStringNotContainsString('data-greplio-metric-row="new_reviews"', $filtered);

        // Back to All restores the complete table.
        $restored = $component->call('selectCategory', 'all')->html();
        $this->assertSame(19, substr_count($restored, 'data-greplio-metric-row='));
    }

    public function test_partial_cells_expose_a_readable_partial_history_state(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();
        $this->review($tenant, $location, 5, $now->subDays(5));
        $this->act($tenant, $user);

        $html = Livewire::test(GreplioPerformanceMatrixWidget::class)->assertOk()->html();

        $this->assertStringContainsString('Partial history', $html);
        $this->assertStringContainsString('Not enough history', $html);
        $this->assertStringContainsString('this period is incomplete', $html);
    }

    public function test_mobile_period_chip_switches_the_visible_column(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->act($tenant, $user);

        $component = Livewire::test(GreplioPerformanceMatrixWidget::class)
            ->assertOk()
            ->call('selectPeriod', '180d')
            ->assertSet('matrixPeriod', '180d');

        $html = $component->html();

        $activePos = strpos($html, 'data-greplio-matrix-column="180d"');
        $inactivePos = strpos($html, 'data-greplio-matrix-column="24h"');

        $this->assertNotFalse($activePos);
        $this->assertNotFalse($inactivePos);
        $this->assertStringNotContainsString('hidden', substr($html, max(0, $activePos - 300), 300), 'the selected period stays visible on mobile');
        $this->assertStringContainsString('hidden', substr($html, max(0, $inactivePos - 300), 300), 'other periods are hidden on mobile');
    }

    public function test_snapshot_values_live_in_the_metric_label_and_cells_carry_only_the_change(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $this->snapshot($tenant, $location, rating: 4.4, reviewCount: 90, syncedAt: $now->subDays(32));
        $this->snapshot($tenant, $location, rating: 4.5, reviewCount: 100, syncedAt: $now->subDays(1));

        $matrix = $this->matrix($tenant, [$location->id]);
        $rating = $this->metricRow($matrix, 'overall_rating');
        $reviews = $this->metricRow($matrix, 'total_reviews');

        // "Now 4.50" / "Now 100" are the metric labels; the period cells only
        // carry that period's change.
        $this->assertSame('4.50', $rating['current']);
        $this->assertSame('100', $reviews['current']);
        $this->assertNull($rating['cells']['30d']['value']);
        $this->assertSame('+0.10', $rating['cells']['30d']['change']);
        $this->assertNull($reviews['cells']['30d']['value']);
        $this->assertSame('+10 · +11.1%', $reviews['cells']['30d']['change']);

        // A flow metric keeps value + change, and a zero change is not a sentence.
        $this->review($tenant, $location, 5, $now->subDays(2));
        $flow = $this->metricRow($this->matrix($tenant, [$location->id]), 'new_reviews');
        $this->assertSame('1', $flow['cells']['30d']['value']);
        $this->assertSame('+1', $flow['cells']['30d']['change']);
    }

    public function test_zero_rating_change_is_a_numeric_zero_not_a_sentence(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        $this->snapshot($tenant, $location, rating: 4.5, reviewCount: 100, syncedAt: $now->subDays(32));
        $this->snapshot($tenant, $location, rating: 4.5, reviewCount: 100, syncedAt: $now->subDays(1));

        $cell = $this->cell($this->matrix($tenant, [$location->id]), 'overall_rating', '30d');

        $this->assertSame('0.00', $cell['change']);
        $this->assertSame('flat', $cell['direction']);
    }

    public function test_partial_periods_are_marked_partial(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();

        // Greplio only started recording this location 60 days ago.
        $this->review($tenant, $location, 5, $now->subDays(60));
        $this->review($tenant, $location, 5, $now->subDays(5));

        $matrix = $this->matrix($tenant, [$location->id]);

        $this->assertFalse($this->cell($matrix, 'new_reviews', '30d')['partial']);
        $this->assertTrue($this->cell($matrix, 'new_reviews', '90d')['partial']);
        $this->assertTrue($this->cell($matrix, 'new_reviews', '180d')['partial']);
        $this->assertSame('partial', $this->cell($matrix, 'new_reviews', '365d')['state']);

        $this->act($tenant, $user);
        $html = Livewire::test(GreplioPerformanceMatrixWidget::class)->assertOk()->html();
        $this->assertStringContainsString('Partial', $html);
        $this->assertStringContainsString('Now ', $html);
    }

    public function test_matrix_render_makes_no_provider_call_no_ai_call_and_no_write(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $now = $this->now();
        $this->review($tenant, $location, 5, $now->subDays(2));
        $this->act($tenant, $user);

        Http::preventStrayRequests();
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $before = [
            'reviews' => Review::query()->count(),
            'snapshots' => BusinessProfileSnapshot::query()->count(),
            'issues' => CustomerIssue::query()->count(),
        ];

        // Service budget: one batched read per canonical source, independent of
        // the number of metrics, periods and locations.
        $serviceQueries = 0;
        DB::listen(function () use (&$serviceQueries): void {
            $serviceQueries++;
        });
        app(PerformanceMatrixService::class)->forTenant($tenant, [$location->id], $now);
        $this->assertLessThanOrEqual(25, $serviceQueries, 'matrix service must stay inside its batched query budget');

        // Widget render budget (service + Livewire/Filament hydration).
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::test(GreplioPerformanceMatrixWidget::class)->assertOk();

        $this->assertLessThanOrEqual(90, $queries, 'widget render must stay inside its query budget');
        $this->assertSame($before['reviews'], Review::query()->count());
        $this->assertSame($before['snapshots'], BusinessProfileSnapshot::query()->count());
        $this->assertSame($before['issues'], CustomerIssue::query()->count());
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location, 3: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $locationA = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars']);
        $locationB = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Harbour Grill']);

        return [$tenant, $user, $locationA, $locationB];
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function matrix(Tenant $tenant, array $locationIds): array
    {
        return app(PerformanceMatrixService::class)->forTenant($tenant, $locationIds, $this->now());
    }

    /**
     * @param  array<string, mixed>  $matrix
     * @return array<string, mixed>
     */
    private function metricRow(array $matrix, string $key): array
    {
        foreach ($matrix['categories'] as $category) {
            foreach ($category['metrics'] as $row) {
                if ($row['key'] === $key) {
                    return $row;
                }
            }
        }

        $this->fail('Metric row not found: '.$key);
    }

    /**
     * @param  array<string, mixed>  $matrix
     * @return array<string, mixed>
     */
    private function cell(array $matrix, string $key, string $period): array
    {
        return $this->metricRow($matrix, $key)['cells'][$period];
    }

    private function review(Tenant $tenant, Location $location, int $rating, \DateTimeInterface $createdAt): Review
    {
        return Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'created_at' => $createdAt,
        ]);
    }

    private function snapshot(Tenant $tenant, Location $location, float $rating, int $reviewCount, \DateTimeInterface $syncedAt): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $rating,
            'review_count' => $reviewCount,
            'rating_distribution' => [1 => 0, 2 => 0, 3 => 10, 4 => 40, 5 => 50],
            'synced_at' => $syncedAt,
        ]);
    }
}
