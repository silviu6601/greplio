<?php

namespace App\Services\Greplio\Reporting;

use App\Constants\CustomerIssueStatus;
use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Step 36B.4 — the multi-period Performance matrix.
 *
 * PERIODS ARE COLUMNS, METRICS ARE ROWS. Five canonical windows (24h, 30d, 90d,
 * 180d, 365d), each compared with the immediately preceding equal-length
 * period. One batched read per canonical source — never one query per metric
 * per period per location.
 *
 * Truth rules:
 *  - Google rating / total reviews come from the latest Google profile data
 *    (business_profile_snapshots). Official totals are never reconstructed from
 *    synced review rows.
 *  - Period activity (new reviews, stars, drafts, posts, problems, QR scans)
 *    counts canonical event timestamps inside the window.
 *  - Missing history is never guessed: it is reported as "Not enough history",
 *    or as a partial window with the real observation start.
 *
 * Pure reads. No writes, no AI, no provider calls.
 */
class PerformanceMatrixService
{
    /**
     * A baseline profile snapshot must sit within this many days before the
     * period start (or the whole period, whichever is shorter) to be trusted.
     */
    public const SNAPSHOT_BASELINE_TOLERANCE_DAYS = 7;

    /** A profile snapshot is "current" while it is at most this old. */
    private const PROFILE_CURRENT_HOURS = 30;

    /**
     * Step 36B.4.3 — the customer-facing period metrics shown in the default
     * "Key metrics" view (same rows, same source, just a shorter default set).
     *
     * @var array<int, string>
     */
    public const KEY_METRIC_KEYS = [
        'overall_rating',
        'total_reviews',
        'new_reviews',
        'new_5_star_reviews',
        'new_1_star_reviews',
        'review_invitations_sent',
        'qr_scans',
        'replies_prepared',
        'replies_published',
        'posts_published',
        'profile_problems_verified_fixed',
    ];

    /**
     * One concise customer-language definition per metric.
     *
     * @var array<string, string>
     */
    private const DEFINITIONS = [
        'overall_rating' => 'Weighted average of the latest Google profile rating across the locations in scope.',
        'total_reviews' => 'Total Google reviews from the latest Google profile data.',
        'new_reviews' => 'Google reviews dated within this period.',
        'new_5_star_reviews' => '5-star Google reviews dated within this period.',
        'new_4_star_reviews' => '4-star Google reviews dated within this period.',
        'new_3_star_reviews' => '3-star Google reviews dated within this period.',
        'new_2_star_reviews' => '2-star Google reviews dated within this period.',
        'new_1_star_reviews' => '1-star Google reviews dated within this period.',
        'review_invitations_sent' => 'Review requests Greplio sent to customers during this period.',
        'qr_scans' => 'Customer scans of your review QR codes, counting measured locations only.',
        'replies_prepared' => 'Reply drafts Greplio prepared for your review during this period.',
        'replies_published' => 'Review replies confirmed in Greplio\'s published state during this period.',
        'post_drafts_created' => 'Drafts created by Greplio\'s content pipeline. Drafts are not published posts.',
        'posts_published' => 'Posts Greplio observed on the live Google profile during this period.',
        'content_ideas_created' => 'New content opportunities Greplio identified during this period.',
        'profile_problems_detected' => 'Google profile issues detected during this period.',
        'profile_problems_verified_fixed' => 'Profile issues Greplio verified were no longer present.',
    ];

    /**
     * @var array<int, array{key: string, label: string, long: string, hours?: int, days?: int}>
     */
    private const PERIODS = [
        ['key' => '24h', 'label' => '24h', 'long' => 'Last 24 hours', 'hours' => 24],
        ['key' => '30d', 'label' => '1 month', 'long' => 'Last 30 days', 'days' => 30],
        ['key' => '90d', 'label' => '3 months', 'long' => 'Last 90 days', 'days' => 90],
        ['key' => '180d', 'label' => '6 months', 'long' => 'Last 6 months', 'days' => 180],
        ['key' => '365d', 'label' => '1 year', 'long' => 'Last 1 year', 'days' => 365],
    ];

    public function __construct(
        private readonly QrScanMetricsService $qrScans,
        private readonly CustomerIssueProblemBoard $problemBoard,
    ) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function forTenant(Tenant $tenant, array $locationIds, ?CarbonImmutable $now = null, bool $withLocationBreakdown = false): array
    {
        $now = $now ?? CarbonImmutable::now();
        $periods = $this->periods($now);
        $scopeIds = collect($locationIds)->map(static fn (mixed $id): int => (int) $id)->unique()->values()->all();

        if ($scopeIds === []) {
            return [
                'has_locations' => false,
                'location_count' => 0,
                'periods' => $this->periodMeta($periods),
                'categories' => [],
                'definitions' => $this->definitions(),
            ];
        }

        $windows = $this->windows($periods);
        $fetchFrom = collect($windows)->map(static fn (array $window): CarbonImmutable => $window[0])->min();
        $tenantId = (int) $tenant->id;

        // ---- Canonical batched reads (one per source, never per period) ----
        $snapshots = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->where('synced_at', '>=', $fetchFrom->subDays(self::SNAPSHOT_BASELINE_TOLERANCE_DAYS))
            ->where('synced_at', '<=', $now)
            ->orderBy('synced_at')
            ->get(['location_id', 'rating', 'review_count', 'synced_at']);

        /*
         * Step 36B.4.3 — customer period activity uses the Google review date
         * (reviewed_at), never the import/observation timestamp. Rows without a
         * review date are excluded, never silently backdated.
         */
        $reviews = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->whereNotNull('reviewed_at')
            ->where('reviewed_at', '>=', $fetchFrom)
            ->get(['location_id', 'rating', 'reviewed_at']);

        $drafts = ReviewReplyDraft::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->where(fn ($query) => $query->where('created_at', '>=', $fetchFrom)->orWhere('published_at', '>=', $fetchFrom))
            ->get(['location_id', 'created_at', 'published_at', 'publish_status']);

        $invitations = ReviewRequestCampaignRecipient::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', $fetchFrom)
            ->get(['location_id', 'sent_at']);

        $posts = LocationBusinessPost::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->whereNotNull('post_date')
            ->where('post_date', '>=', $fetchFrom)
            ->get(['location_id', 'post_date']);

        $preparedPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->whereNotNull('suggested_post_title')
            ->where('created_at', '>=', $fetchFrom)
            ->get(['location_id', 'created_at']);

        $contentIdeas = ContentIdea::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->where('created_at', '>=', $fetchFrom)
            ->get(['location_id', 'created_at']);

        $healthIssues = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->where(fn ($query) => $query->where('first_detected_at', '>=', $fetchFrom)->orWhere('verified_fixed_at', '>=', $fetchFrom))
            ->get(['location_id', 'first_detected_at', 'verified_fixed_at', 'resolution_source']);

        $qrWindows = [];
        foreach ($windows as $key => [$start, $end]) {
            $qrWindows[$key] = [$start, $end];
        }
        $qrTotals = $this->qrScans->scanTotalsForWindows($tenantId, $scopeIds, $qrWindows);
        $qrAssets = $this->qrScans->batchLocationMetrics($tenant, $scopeIds)->keyBy('location_id');

        // ---- Snapshot (current-state) reads ----
        $unansweredReviews = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->where('is_answered', false)
            ->count();

        /*
         * Step 38A.1 truth: a customer problem is a canonical business problem
         * (location + problem identity) from the Customer Issues board — never a
         * raw analysed review row. Only current grouped state is truthful here;
         * there is no persisted group-level transition history, so no historical
         * problem flow is invented.
         */
        $scopedProblemGroups = collect($this->problemBoard->groups($tenant))
            ->whereIn('location_id', $scopeIds);
        $problemsNeedingAttention = $scopedProblemGroups->where('state', CustomerIssueStatus::NEEDS_ATTENTION)->count();
        $problemsWatching = $scopedProblemGroups->where('state', CustomerIssueStatus::WATCHING)->count();

        // ---- Bucketing ----
        /*
         * Review history coverage is about when Greplio STARTED RECORDING
         * (created_at), while the value uses the review date. A period that
         * reaches back before Greplio's first observation is partial even when
         * the review dates themselves are older.
         */
        $reviewObservationStart = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('location_id', $scopeIds)
            ->min('created_at');
        $reviewObservationStart = $reviewObservationStart === null ? null : CarbonImmutable::parse((string) $reviewObservationStart);

        $reviewBuckets = $this->bucket($reviews, 'reviewed_at', $windows);
        $starBuckets = [];
        foreach ([1, 2, 3, 4, 5] as $star) {
            $starBuckets[$star] = $this->bucket($reviews, 'reviewed_at', $windows, fn (Review $review): bool => (int) $review->rating === $star);
        }

        $draftPreparedBuckets = $this->bucket($drafts, 'created_at', $windows);
        /*
         * "Published" needs publication proof, not just a timestamp: a reply is
         * only published when the canonical publish state says so (queued,
         * blocked or failed attempts are excluded).
         */
        $draftPublishedBuckets = $this->bucket(
            $drafts,
            'published_at',
            $windows,
            fn (ReviewReplyDraft $draft): bool => (string) $draft->publish_status === ReviewReplyPublishStatus::PUBLISHED,
        );
        $invitationBuckets = $this->bucket($invitations, 'sent_at', $windows);
        $postBuckets = $this->bucket($posts, 'post_date', $windows);
        $preparedPostBuckets = $this->bucket($preparedPosts, 'created_at', $windows);
        $contentIdeaBuckets = $this->bucket($contentIdeas, 'created_at', $windows);
        $healthDetectedBuckets = $this->bucket($healthIssues, 'first_detected_at', $windows);
        /*
         * A verified fix needs verified-fix truth: the canonical writer only
         * stamps verified_fixed_at when the live Google profile facts show the
         * issue is gone, and clears it when the issue reopens. A suggested fix or
         * a customer "done" claim is never counted.
         */
        $healthFixedBuckets = $this->bucket(
            $healthIssues,
            'verified_fixed_at',
            $windows,
            fn (GoogleProfileHealthIssue $issue): bool => (string) $issue->resolution_source === GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED,
        );

        $profile = $this->profileSeries($snapshots, $scopeIds, $periods, $now);
        $qrRow = $this->qrRow($qrTotals, $qrAssets, $periods, $scopeIds, $withLocationBreakdown);

        $measuredQrLocations = collect($scopeIds)
            ->filter(fn (int $id): bool => (int) ($qrAssets->get($id)['qr_total_assets_count'] ?? 0) > 0)
            ->values()
            ->all();

        $categories = [
            [
                'key' => 'reputation',
                'label' => __('Reputation'),
                'metrics' => [
                    $this->snapshotDeltaRow(
                        'overall_rating',
                        __('Overall Google rating'),
                        'reputation',
                        PeriodComparison::HIGHER_IS_BETTER,
                        $profile['rating_cells'],
                        $profile['current_rating_display'],
                        __('Weighted average from the latest Google profile data. Not affected by review sync timing.'),
                        $withLocationBreakdown ? $profile['rating_by_location'] : [],
                    ),
                    $this->snapshotDeltaRow(
                        'total_reviews',
                        __('Total Google reviews'),
                        'reputation',
                        PeriodComparison::NEUTRAL,
                        $profile['review_cells'],
                        $profile['current_total_display'],
                        __('Official review total from the latest Google profile data.'),
                        $withLocationBreakdown ? $profile['reviews_by_location'] : [],
                    ),
                    $this->flowRow('new_reviews', __('New reviews received'), 'reputation', PeriodComparison::NEUTRAL, $reviewBuckets, $periods, $scopeIds, $reviewObservationStart, $this->reviewDateTooltip(), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('new_5_star_reviews', __('New 5-star reviews'), 'reputation', PeriodComparison::HIGHER_IS_BETTER, $starBuckets[5], $periods, $scopeIds, $reviewObservationStart, $this->reviewDateTooltip(), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('new_4_star_reviews', __('New 4-star reviews'), 'reputation', PeriodComparison::HIGHER_IS_BETTER, $starBuckets[4], $periods, $scopeIds, $reviewObservationStart, $this->reviewDateTooltip(), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('new_3_star_reviews', __('New 3-star reviews'), 'reputation', PeriodComparison::NEUTRAL, $starBuckets[3], $periods, $scopeIds, $reviewObservationStart, $this->reviewDateTooltip(), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('new_2_star_reviews', __('New 2-star reviews'), 'reputation', PeriodComparison::LOWER_IS_BETTER, $starBuckets[2], $periods, $scopeIds, $reviewObservationStart, $this->reviewDateTooltip(), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('new_1_star_reviews', __('New 1-star reviews'), 'reputation', PeriodComparison::LOWER_IS_BETTER, $starBuckets[1], $periods, $scopeIds, $reviewObservationStart, $this->reviewDateTooltip(), withLocationBreakdown: $withLocationBreakdown),
                ],
            ],
            [
                'key' => 'review_growth',
                'label' => __('Review growth'),
                'metrics' => [
                    $this->flowRow('review_invitations_sent', __('Review invitations sent'), 'review_growth', PeriodComparison::NEUTRAL, $invitationBuckets, $periods, $scopeIds, $this->earliest($invitations, 'sent_at'), __('Review requests Greplio sent to customers. This is a sent count, not proof that a review was written.'), withLocationBreakdown: $withLocationBreakdown),
                    $qrRow,
                ],
            ],
            [
                'key' => 'engagement',
                'label' => __('Engagement'),
                'metrics' => [
                    $this->flowRow('replies_prepared', __('Replies prepared'), 'engagement', PeriodComparison::NEUTRAL, $draftPreparedBuckets, $periods, $scopeIds, $this->earliest($drafts, 'created_at'), __('Reply drafts Greplio prepared for your review.'), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('replies_published', __('Replies published'), 'engagement', PeriodComparison::NEUTRAL, $draftPublishedBuckets, $periods, $scopeIds, $this->earliest($drafts, 'published_at'), __('Replies you approved and published to Google, by actual publish time.'), withLocationBreakdown: $withLocationBreakdown),
                ],
            ],
            [
                'key' => 'content',
                'label' => __('Content'),
                'metrics' => [
                    /*
                     * No canonical "ready for review / approved draft" history
                     * exists (publish_status is empty for 2,416 of 2,453 rows and
                     * only 2 rows are 'ready'), so the metric is named for what
                     * it actually counts.
                     */
                    $this->flowRow(
                        'post_drafts_created',
                        __('Post drafts created'),
                        'content',
                        PeriodComparison::NEUTRAL,
                        $preparedPostBuckets,
                        $periods,
                        $scopeIds,
                        $this->earliest($preparedPosts, 'created_at'),
                        __('Includes drafts created by Greplio\'s content generation pipeline; drafts are not published posts.'),
                        withLocationBreakdown: $withLocationBreakdown,
                        secondary: true,
                    ),
                    $this->flowRow('posts_published', __('Google posts published'), 'content', PeriodComparison::NEUTRAL, $postBuckets, $periods, $scopeIds, null, __('Posts observed on your Google profile with this posting date. Draft and scheduled drafts are not counted.'), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('content_ideas_created', __('Content ideas created'), 'content', PeriodComparison::NEUTRAL, $contentIdeaBuckets, $periods, $scopeIds, $this->earliest($contentIdeas, 'created_at'), __('New content opportunities Greplio identified during this period.'), withLocationBreakdown: $withLocationBreakdown),
                ],
            ],
            [
                'key' => 'google_presence',
                'label' => __('Google presence'),
                'metrics' => [
                    $this->flowRow('profile_problems_detected', __('Profile problems detected'), 'google_presence', PeriodComparison::LOWER_IS_BETTER, $healthDetectedBuckets, $periods, $scopeIds, $this->earliest($healthIssues, 'first_detected_at'), __('Google profile problems detected in this period.'), withLocationBreakdown: $withLocationBreakdown),
                    $this->flowRow('profile_problems_verified_fixed', __('Profile problems verified fixed'), 'google_presence', PeriodComparison::HIGHER_IS_BETTER, $healthFixedBuckets, $periods, $scopeIds, $this->earliest($healthIssues, 'verified_fixed_at'), __('Profile problems where the fix was verified against Google.'), withLocationBreakdown: $withLocationBreakdown),
                ],
            ],
        ];

        return [
            'has_locations' => true,
            'location_count' => count($scopeIds),
            'periods' => $this->periodMeta($periods),
            'categories' => $categories,
            'definitions' => $this->definitions(),
            'current_status' => [
                ['key' => 'google_rating', 'label' => __('Google rating'), 'value' => $profile['current_rating_display']],
                ['key' => 'google_reviews', 'label' => __('Google reviews'), 'value' => $profile['current_total_display']],
                ['key' => 'unanswered_reviews', 'label' => __('Unanswered reviews'), 'value' => number_format($unansweredReviews)],
                ['key' => 'problems_needing_attention', 'label' => __('Problems need attention'), 'value' => number_format($problemsNeedingAttention)],
                ['key' => 'problems_watching', 'label' => __('Problems being watched'), 'value' => number_format($problemsWatching)],
                ['key' => 'locations_monitored', 'label' => __('Locations monitored'), 'value' => $profile['monitored_display']],
            ],
            'qr_measured_locations' => count($measuredQrLocations),
            'profile_synced_at' => $profile['last_sync_at'],
        ];
    }

    /**
     * @return array<int, array{key: string, label: string, long: string, start: CarbonImmutable, end: CarbonImmutable, comparison_start: CarbonImmutable, comparison_end: CarbonImmutable, tolerance_days: int}>
     */
    private function periods(CarbonImmutable $now): array
    {
        $periods = [];

        foreach (self::PERIODS as $period) {
            $length = isset($period['hours'])
                ? ['hours' => $period['hours'], 'days' => 1]
                : ['days' => $period['days']];

            $start = isset($period['hours'])
                ? $now->subHours($period['hours'])
                : $now->subDays($period['days']);
            $comparisonStart = isset($period['hours'])
                ? $start->subHours($period['hours'])
                : $start->subDays($period['days']);

            $periods[] = [
                'key' => $period['key'],
                'label' => $period['label'],
                'long' => $period['long'],
                'start' => $start,
                'end' => $now,
                'comparison_start' => $comparisonStart,
                'comparison_end' => $start,
                'tolerance_days' => min($length['days'], self::SNAPSHOT_BASELINE_TOLERANCE_DAYS),
            ];
        }

        return $periods;
    }

    /**
     * @param  array<int, array<string, mixed>>  $periods
     * @return array<int, array<string, mixed>>
     */
    private function periodMeta(array $periods): array
    {
        return array_map(fn (array $period): array => [
            'key' => $period['key'],
            'label' => $period['label'],
            'long' => $period['long'],
            'start' => $period['start']->toIso8601String(),
            'end' => $period['end']->toIso8601String(),
            'comparison_start' => $period['comparison_start']->toIso8601String(),
            'comparison_end' => $period['comparison_end']->toIso8601String(),
            'range' => $period['start']->format('j M Y').' – '.$period['end']->format('j M Y'),
            'range_short' => $period['start']->year === $period['end']->year
                ? $period['start']->format('M j').'–'.$period['end']->format('M j')
                : $period['start']->format('M j, Y').'–'.$period['end']->format('M j, Y'),
            'comparison' => $period['comparison_start']->format('j M Y').' – '.$period['comparison_end']->format('j M Y'),
        ], $periods);
    }

    /**
     * @param  array<int, array<string, mixed>>  $periods
     * @return array<string, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function windows(array $periods): array
    {
        $windows = [];

        foreach ($periods as $period) {
            $windows[$period['key'].'|current'] = [$period['start'], $period['end']];
            $windows[$period['key'].'|previous'] = [$period['comparison_start'], $period['comparison_end']];
        }

        return $windows;
    }

    /**
     * Count canonical rows into every window they fall inside.
     *
     * @param  Collection<int, mixed>  $rows
     * @param  array<string, array{0: CarbonImmutable, 1: CarbonImmutable}>  $windows
     * @return array<string, array<int, int>>
     */
    private function bucket(Collection $rows, string $dateColumn, array $windows, ?callable $filter = null): array
    {
        $counts = array_fill_keys(array_keys($windows), []);

        foreach ($rows as $row) {
            if ($filter !== null && ! $filter($row)) {
                continue;
            }

            $at = $row->{$dateColumn} ?? null;

            if ($at === null) {
                continue;
            }

            $at = CarbonImmutable::instance($at);
            $locationId = (int) $row->location_id;

            foreach ($windows as $key => [$start, $end]) {
                if ($at->gte($start) && $at->lt($end)) {
                    $counts[$key][$locationId] = ($counts[$key][$locationId] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * Earliest observed timestamp in an already-fetched window, used to mark a
     * period as partially observed instead of silently under-reporting.
     *
     * @param  Collection<int, mixed>  $rows
     */
    private function earliest(Collection $rows, string $dateColumn): ?CarbonImmutable
    {
        $min = $rows->map(fn (mixed $row): ?CarbonImmutable => $row->{$dateColumn} === null ? null : CarbonImmutable::instance($row->{$dateColumn}))
            ->filter()
            ->min();

        return $min instanceof CarbonImmutable ? $min : null;
    }

    /**
     * @param  array<string, array<int, int>>  $buckets
     * @param  array<int, array<string, mixed>>  $periods
     * @param  array<int, int>  $scopeIds
     * @return array<string, mixed>
     */
    private function flowRow(
        string $key,
        string $label,
        string $category,
        string $direction,
        array $buckets,
        array $periods,
        array $scopeIds,
        ?CarbonImmutable $observationStart = null,
        string $tooltip = '',
        float $materialAt = 0.5,
        ?array $measuredIds = null,
        bool $secondary = false,
        bool $withLocationBreakdown = false,
    ): array {
        $countedIds = $measuredIds ?? $scopeIds;
        $cells = [];

        foreach ($periods as $period) {
            if ($measuredIds !== null && $measuredIds === []) {
                $cells[$period['key']] = [
                    'state' => 'not_measured',
                    'value' => null,
                    'change' => null,
                    'semantic' => 'neutral',
                    'tooltip' => __('No measurable source for this period in the selected scope.'),
                ];

                continue;
            }

            $current = $this->sumWindows($buckets[$period['key'].'|current'] ?? [], $countedIds);
            $previous = $this->sumWindows($buckets[$period['key'].'|previous'] ?? [], $countedIds);
            $delta = $current - $previous;
            $partial = $observationStart !== null && $observationStart->gt($period['start']);

            $cells[$period['key']] = [
                'state' => $partial ? 'partial' : 'ok',
                'value' => number_format($current),
                // A zero change is the absence of news in a numeric table: show
                // only the value instead of a "No change" sentence.
                'change' => abs($delta) < $materialAt ? null : PeriodComparison::compactChange($current, $previous, $materialAt),
                'semantic' => PeriodComparison::semantic($direction, $delta, $materialAt),
                'direction' => PeriodComparison::direction($delta, $materialAt),
                'previous' => $previous,
                'delta' => $delta,
                'percent' => PeriodComparison::percentChange($current, $previous),
                'partial' => $partial,
                'tooltip' => $partial
                    ? __('Greplio started recording this metric on :date, so this period is incomplete (:days of :total days covered).', [
                        'date' => $observationStart?->format('j M Y'),
                        'days' => max(1, (int) $observationStart?->diffInDays($period['end'])),
                        'total' => max(1, (int) $period['start']->diffInDays($period['end'])),
                    ])
                    : __('Compared with :from – :to.', [
                        'from' => $period['comparison_start']->format('j M Y'),
                        'to' => $period['comparison_end']->format('j M Y'),
                    ]),
            ];
        }

        $row = [
            'key' => $key,
            'label' => $label,
            'category' => $category,
            'kind' => 'flow',
            'value_type' => 'count',
            'direction_semantics' => $direction,
            'key_metric' => in_array($key, self::KEY_METRIC_KEYS, true),
            'definition' => self::DEFINITIONS[$key] ?? null,
            'secondary' => $secondary,
            'current' => null,
            'tooltip' => $tooltip,
            'cells' => $cells,
        ];

        if ($withLocationBreakdown) {
            $row['by_location'] = $this->locationBreakdown($countedIds, $periods, function (int $locationId, array $period) use ($buckets): array {
                $current = (int) ($buckets[$period['key'].'|current'][$locationId] ?? 0);
                $previous = (int) ($buckets[$period['key'].'|previous'][$locationId] ?? 0);

                return [
                    'value' => $current,
                    'previous' => $previous,
                    'delta' => $current - $previous,
                    'percent' => PeriodComparison::percentChange($current, $previous),
                    'state' => 'ok',
                ];
            });
        }

        return $row;
    }

    /**
     * @param  array<string, array<string, mixed>>  $cells
     */
    private function snapshotDeltaRow(string $key, string $label, string $category, string $direction, array $cells, string $currentDisplay, string $tooltip, array $byLocation = []): array
    {
        $row = [
            'key' => $key,
            'label' => $label,
            'category' => $category,
            'kind' => 'snapshot_delta',
            'value_type' => $key === 'overall_rating' ? 'rating' : 'count',
            'direction_semantics' => $direction,
            'key_metric' => in_array($key, self::KEY_METRIC_KEYS, true),
            'definition' => self::DEFINITIONS[$key] ?? null,
            'secondary' => false,
            'current' => $currentDisplay,
            'tooltip' => $tooltip,
            'cells' => $cells,
        ];

        if ($byLocation !== []) {
            $row['by_location'] = $byLocation;
        }

        return $row;
    }

    private function snapshotRow(string $key, string $label, string $category, string $direction, string $currentDisplay, string $tooltip): array
    {
        $cells = [];

        foreach (self::PERIODS as $period) {
            $cells[$period['key']] = [
                'state' => 'snapshot',
                'value' => null,
                'change' => null,
                'semantic' => 'neutral',
                'tooltip' => __('Current state — not a count of something that happened in this period.'),
            ];
        }

        return [
            'key' => $key,
            'label' => $label,
            'category' => $category,
            'kind' => 'snapshot',
            'value_type' => 'count',
            'direction_semantics' => $direction,
            'key_metric' => in_array($key, self::KEY_METRIC_KEYS, true),
            'definition' => self::DEFINITIONS[$key] ?? null,
            'secondary' => false,
            'current' => $currentDisplay,
            'tooltip' => $tooltip,
            'cells' => $cells,
        ];
    }

    /**
     * @param  array<int, int>  $counts
     * @param  array<int, int>  $locationIds
     */
    private function sumWindows(array $counts, array $locationIds): int
    {
        return array_sum(array_map(static fn (int $id): int => (int) ($counts[$id] ?? 0), $locationIds));
    }

    /**
     * Per-location cells for one metric, built from the SAME buckets the
     * portfolio number is summed from (no second calculation path).
     *
     * @param  array<int, int>  $locationIds
     * @param  array<int, array<string, mixed>>  $periods
     * @param  callable(int, array<string, mixed>): array<string, mixed>  $cell
     * @return array<int, array<string, mixed>>
     */
    private function locationBreakdown(array $locationIds, array $periods, callable $cell): array
    {
        $breakdown = [];

        foreach ($locationIds as $locationId) {
            $cells = [];

            foreach ($periods as $period) {
                $cells[$period['key']] = $cell((int) $locationId, $period);
            }

            $breakdown[(int) $locationId] = ['location_id' => (int) $locationId, 'cells' => $cells];
        }

        return $breakdown;
    }

    /**
     * Official review-total growth for one period: absolute delta always, plus
     * a percentage when the baseline is non-zero (never an invented %).
     */
    private function reviewGrowthCell(int $current, int $baseline): string
    {
        $delta = $current - $baseline;
        $deltaText = $delta === 0
            ? '0'
            : ($delta > 0 ? '+' : '−').number_format(abs($delta));

        $percent = PeriodComparison::percentChange($current, $baseline);

        if ($percent === null || abs($percent) < PeriodComparison::MATERIAL_ATTRITION) {
            return $deltaText;
        }

        return $deltaText.' · '.(string) PeriodComparison::signedPercent($percent);
    }

    /**
     * Current official rating / review totals plus each period's baseline delta.
     *
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     * @param  array<int, int>  $scopeIds
     * @param  array<int, array<string, mixed>>  $periods
     * @return array<string, mixed>
     */
    private function profileSeries(Collection $snapshots, array $scopeIds, array $periods, CarbonImmutable $now): array
    {
        $byLocation = $snapshots->groupBy('location_id');
        $current = [];

        foreach ($scopeIds as $locationId) {
            $latest = $byLocation->get($locationId)?->last();

            if ($latest !== null) {
                $current[$locationId] = $latest;
            }
        }

        $currentRating = $this->weightedRating($current);
        $currentTotal = array_sum(array_map(static fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count, $current));
        $monitored = collect($current)
            ->filter(fn (BusinessProfileSnapshot $snapshot): bool => $snapshot->synced_at !== null && CarbonImmutable::instance($snapshot->synced_at)->gte($now->subHours(self::PROFILE_CURRENT_HOURS)))
            ->count();

        $ratingCells = [];
        $reviewCells = [];
        $ratingByLocation = [];
        $reviewsByLocation = [];

        foreach ($periods as $period) {
            $baseline = [];

            foreach ($scopeIds as $locationId) {
                $candidate = $byLocation->get($locationId, collect())
                    ->filter(function (BusinessProfileSnapshot $snapshot) use ($period): bool {
                        $syncedAt = CarbonImmutable::instance($snapshot->synced_at);

                        return $syncedAt->lte($period['start'])
                            && $syncedAt->gte($period['start']->subDays($period['tolerance_days']));
                    })
                    ->last();

                if ($candidate !== null && isset($current[$locationId])) {
                    $baseline[$locationId] = $candidate;
                }
            }

            if ($baseline === []) {
                $ratingCells[$period['key']] = $this->insufficientHistoryCell();
                $reviewCells[$period['key']] = $this->insufficientHistoryCell();

                foreach ($scopeIds as $locationId) {
                    $currentSnapshot = $current[$locationId] ?? null;

                    $ratingByLocation[$locationId]['location_id'] = $locationId;
                    $ratingByLocation[$locationId]['cells'][$period['key']] = [
                        'value' => $currentSnapshot?->rating === null ? null : (float) $currentSnapshot->rating,
                        'previous' => null,
                        'delta' => null,
                        'percent' => null,
                        'state' => 'not_enough_history',
                    ];

                    $reviewsByLocation[$locationId]['location_id'] = $locationId;
                    $reviewsByLocation[$locationId]['cells'][$period['key']] = [
                        'value' => $currentSnapshot?->review_count === null ? null : (int) $currentSnapshot->review_count,
                        'previous' => null,
                        'delta' => null,
                        'percent' => null,
                        'state' => 'not_enough_history',
                    ];
                }

                continue;
            }

            $currentSubset = array_intersect_key($current, $baseline);
            $coverage = count($baseline) < count($scopeIds)
                ? __('Change based on :have of :all locations with profile history.', ['have' => count($baseline), 'all' => count($scopeIds)])
                : __('Compared with the closest Google profile reading before :date.', ['date' => $period['start']->format('j M Y')]);

            $baseRating = $this->weightedRating($baseline);
            $currentSubsetRating = $this->weightedRating($currentSubset);
            $ratingDelta = ($currentSubsetRating === null || $baseRating === null) ? null : round($currentSubsetRating - $baseRating, 2);
            $hasRatingDelta = $ratingDelta !== null && abs($ratingDelta) >= 0.005;

            $ratingCells[$period['key']] = [
                'state' => 'ok',
                // The current official rating lives in the metric label ("Now
                // 4.29"); the period cell carries only that period's change.
                'value' => null,
                'change' => $ratingDelta === null
                    ? null
                    : ($ratingDelta === 0.0 || ! $hasRatingDelta
                        ? '0.00'
                        : ($ratingDelta > 0 ? '+' : '−').number_format(abs($ratingDelta), 2, '.', '')),
                'semantic' => PeriodComparison::semantic(PeriodComparison::HIGHER_IS_BETTER, $ratingDelta === null ? null : (int) round($ratingDelta * 100), materialAt: 0.5),
                'direction' => $ratingDelta === null || ! $hasRatingDelta ? 'flat' : ($ratingDelta > 0 ? 'up' : 'down'),
                'tooltip' => $coverage,
            ];

            $baseTotal = array_sum(array_map(static fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count, $baseline));
            $currentSubsetTotal = array_sum(array_map(static fn (BusinessProfileSnapshot $snapshot): int => (int) $snapshot->review_count, $currentSubset));
            $reviewDelta = $currentSubsetTotal - $baseTotal;

            foreach ($scopeIds as $locationId) {
                $currentSnapshot = $current[$locationId] ?? null;
                $baselineSnapshot = $baseline[$locationId] ?? null;

                $ratingByLocation[$locationId]['location_id'] = $locationId;
                $ratingByLocation[$locationId]['cells'][$period['key']] = [
                    'value' => $currentSnapshot?->rating === null ? null : (float) $currentSnapshot->rating,
                    'previous' => $baselineSnapshot?->rating === null ? null : (float) $baselineSnapshot->rating,
                    'delta' => ($currentSnapshot?->rating === null || $baselineSnapshot?->rating === null)
                        ? null
                        : round((float) $currentSnapshot->rating - (float) $baselineSnapshot->rating, 2),
                    'percent' => null,
                    'state' => $baselineSnapshot === null ? 'not_enough_history' : 'ok',
                ];

                $reviewsByLocation[$locationId]['location_id'] = $locationId;
                $reviewsByLocation[$locationId]['cells'][$period['key']] = [
                    'value' => $currentSnapshot?->review_count === null ? null : (int) $currentSnapshot->review_count,
                    'previous' => $baselineSnapshot?->review_count === null ? null : (int) $baselineSnapshot->review_count,
                    'delta' => ($currentSnapshot?->review_count === null || $baselineSnapshot?->review_count === null)
                        ? null
                        : (int) $currentSnapshot->review_count - (int) $baselineSnapshot->review_count,
                    'percent' => ($currentSnapshot?->review_count === null || $baselineSnapshot?->review_count === null)
                        ? null
                        : PeriodComparison::percentChange((int) $currentSnapshot->review_count, (int) $baselineSnapshot->review_count),
                    'state' => $baselineSnapshot === null ? 'not_enough_history' : 'ok',
                ];
            }

            $reviewCells[$period['key']] = [
                'state' => 'ok',
                'value' => null,
                'change' => $this->reviewGrowthCell($currentSubsetTotal, $baseTotal),
                'semantic' => PeriodComparison::semantic(PeriodComparison::NEUTRAL, $reviewDelta),
                'direction' => PeriodComparison::direction($reviewDelta),
                'previous' => $baseTotal,
                'delta' => $reviewDelta,
                'percent' => PeriodComparison::percentChange($currentSubsetTotal, $baseTotal),
                'tooltip' => $coverage,
            ];
        }

        return [
            'rating_cells' => $ratingCells,
            'review_cells' => $reviewCells,
            'current_rating_display' => $currentRating === null ? '—' : number_format($currentRating, 2, '.', ''),
            'current_total_display' => $current === [] ? '—' : number_format($currentTotal),
            'monitored_display' => $monitored.' / '.count($scopeIds),
            'rating_by_location' => $ratingByLocation,
            'reviews_by_location' => $reviewsByLocation,
            'last_sync_at' => $current === [] ? null : max(array_map(static fn (BusinessProfileSnapshot $snapshot) => $snapshot->synced_at, $current)),
        ];
    }

    /**
     * @param  array<int, BusinessProfileSnapshot>  $snapshots
     */
    private function weightedRating(array $snapshots): ?float
    {
        $count = 0;
        $weighted = 0.0;

        foreach ($snapshots as $snapshot) {
            $reviews = (int) $snapshot->review_count;

            if ($snapshot->rating === null || $reviews === 0) {
                continue;
            }

            $count += $reviews;
            $weighted += (float) $snapshot->rating * $reviews;
        }

        return $count === 0 ? null : round($weighted / $count, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function insufficientHistoryCell(): array
    {
        return [
            'state' => 'not_enough_history',
            'value' => null,
            'change' => null,
            'semantic' => 'neutral',
            'tooltip' => __('Not enough history: no trustworthy Google profile reading this far back yet.'),
        ];
    }

    /**
     * @param  array<string, array{total: int, by_location: array<int, int>}>  $totals
     */
    private function qrRow(array $totals, Collection $assets, array $periods, array $scopeIds, bool $withLocationBreakdown = false): array
    {
        $measuredIds = collect($scopeIds)
            ->filter(fn (int $id): bool => (int) ($assets->get($id)['qr_total_assets_count'] ?? 0) > 0)
            ->values()
            ->all();

        $buckets = [];
        foreach ($totals as $key => $window) {
            $buckets[$key] = $window['by_location'];
        }

        $row = $this->flowRow(
            'qr_scans',
            __('QR scans'),
            'review_growth',
            PeriodComparison::NEUTRAL,
            $buckets,
            $periods,
            $scopeIds,
            null,
            __('Measured review QR scans only. Locations without a review QR code are not counted and are reported separately.'),
            measuredIds: $measuredIds,
            withLocationBreakdown: $withLocationBreakdown,
        );

        $coverage = $measuredIds === []
            ? __('No review QR codes in this scope yet.')
            : __('Measured on :have of :all locations in scope.', ['have' => count($measuredIds), 'all' => count($scopeIds)]);

        foreach ($row['cells'] as $key => $cell) {
            if (($cell['state'] ?? null) === 'ok' || ($cell['state'] ?? null) === 'partial') {
                $row['cells'][$key]['tooltip'] = trim(($cell['tooltip'] ?? '').' '.$coverage);
            }
        }

        return $row;
    }

    /**
     * The canonical review-activity timestamp is reviews.created_at: the moment
     * Greplio's sync first recorded the review row (the observation event).
     * reviews.reviewed_at is the Google review date (kept for context),
     * first_seen_at is not populated, and synced_at is the last sync and must
     * never be used as the period event.
     */
    private function reviewDateTooltip(): string
    {
        return __('Google reviews dated within this period (the Google review date).');
    }

    /**
     * @return array<int, string>
     */
    private function definitions(): array
    {
        return [
            __('Google rating and total reviews come from the observed Google Business Profile totals, not from synced review rows.'),
            __('Review activity reflects the reviews Greplio first recorded during the period (observation time), not the review\'s original Google date.'),
            __('Each period is compared with the immediately preceding period of the same length.'),
            __('Where Greplio has not been recording long enough, the cell says how much of the period is covered, or shows Not enough history.'),
            __('QR results only count locations that have a review QR code, and are never double counted.'),
            __('Replies and Google posts are counted by the moment they happened, not by their current state.'),
            __('Customer problems are canonical business problems (location + problem), shown as current board state — Greplio does not invent historical problem transitions.'),
            __('Post drafts created counts drafts from Greplio\'s content generation pipeline; drafts are not published posts.'),
            __('Google posts published counts posts observed on your Google profile with a posting date; drafts and scheduled posts are never counted.'),
            __('Content ideas created counts new opportunities Greplio identified; it does not claim they were prepared or published.'),
        ];
    }
}
