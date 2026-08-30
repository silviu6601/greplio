<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reviews-page Greplio Review Manager briefing.
 *
 * ORCHESTRATION ONLY: combines existing tenant-scoped review records into a
 * short "what I found / what I prepared / needs you / what happens next"
 * briefing. It never calls providers, never calls an LLM, and never publishes
 * anything. Every number is derived from real stored review data.
 */
class ReviewManagerBriefService
{
    public const MAX_NEEDS_YOU_ITEMS = 5;

    public const MAX_FINDINGS = 4;

    public const STATUS_HEALTHY = 'healthy';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_ACTION_REQUIRED = 'action_required';

    public const STATUS_ONBOARDING = 'onboarding';

    /**
     * Complaint categories that are not real customer themes.
     */
    private const NON_THEME_CATEGORIES = ['general', 'low_rating'];

    /**
     * @var array<string, string>
     */
    private const THEME_LABELS = [
        'wait_time' => 'wait time',
        'cleanliness' => 'cleanliness',
        'billing' => 'billing',
        'staff' => 'staff',
        'service' => 'service',
        'food_quality' => 'food quality',
        'atmosphere' => 'atmosphere',
        'price' => 'pricing',
        'booking' => 'booking',
        'communication' => 'communication',
        'fraud_theft' => 'fraud or theft',
        'discrimination' => 'discrimination',
        'industry' => 'the business itself',
        'avoidance' => 'customers avoiding the business',
    ];

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly AiReplySettingsResolver $aiReplySettingsResolver,
        private readonly ManagerSignalResolver $signals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function briefFor(Tenant $tenant, User $user): array
    {
        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        $hasTenantLocations = Location::query()->where('tenant_id', $tenant->id)->exists();

        if ($locationIds === []) {
            return $this->onboardingBrief($hasTenantLocations);
        }

        return $this->operationalBrief($tenant, $locationIds);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function operationalBrief(Tenant $tenant, array $locationIds): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get(['id', 'name', 'tenant_id']);

        $metrics = $this->metrics($tenant, $locationIds);
        $theme = $this->recurringTheme($tenant, $locationIds);
        $status = $this->overallStatus($metrics);
        $autoDraftEnabled = $this->aiReplySettingsResolver->resolve($tenant)->enabled;
        $decisionIds = $this->signals->needsHumanDecisionReviewIds($tenant, $locationIds);

        return [
            'status' => $status,
            'summary_line' => $this->summaryLine($metrics, $status, $locations),
            'found' => $this->foundItems($metrics, $theme, $locations),
            'prepared' => $this->preparedItems($metrics),
            'needs_you' => $this->needsYouItems($metrics, $locations),
            'next' => $this->nextItems($autoDraftEnabled),
            'theme' => $theme,
            'locations' => $locations
                ->map(fn (Location $location): array => [
                    'id' => $location->id,
                    'name' => $location->name,
                ])
                ->values()
                ->all(),
            'metrics' => $metrics,
            'empty' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function onboardingBrief(bool $hasTenantLocations): array
    {
        $emptyReason = $hasTenantLocations
            ? __('No locations are assigned to your account yet.')
            : __('No locations are being monitored yet.');

        return [
            'status' => self::STATUS_ONBOARDING,
            'summary_line' => $hasTenantLocations
                ? __('Greplio Review Manager is ready, but you have no locations assigned yet.')
                : __('Greplio Review Manager is ready to watch your reviews.'),
            'found' => [[
                'key' => 'no_locations',
                'text' => $emptyReason,
                'tone' => 'info',
            ]],
            'prepared' => [],
            'needs_you' => [],
            'next' => $hasTenantLocations
                ? [__('Ask your workspace owner to assign you locations.')]
                : [__('Add a location and connect a Google Business Profile to start review monitoring.')],
            'theme' => null,
            'locations' => [],
            'metrics' => $this->emptyMetrics(),
            'empty' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function metrics(Tenant $tenant, array $locationIds): array
    {
        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);

        $unanswered = (clone $reviews)
            ->where('is_answered', false)
            ->where('has_owner_answer', false)
            ->whereNull('owner_answer')
            ->whereNull('owner_reply_text');

        $openRiskAlerts = $this->signals->openRiskAlertRows($tenant, $locationIds);
        $riskSeverityByReview = $this->signals->effectiveSeverityByReview($openRiskAlerts);
        $openRiskReviewIds = $riskSeverityByReview->keys();
        $decisionReviewIds = $this->signals->needsHumanDecisionReviewIds($tenant, $locationIds);
        $highCriticalUnansweredIds = $this->signals->highCriticalUnansweredReviewIds($tenant, $locationIds);
        $reportableIds = $this->signals->reportableReviewIds($tenant, $locationIds);
        $escalatedIds = $this->signals->escalatedDraftReviewIds($tenant, $locationIds)
            ->diff($highCriticalUnansweredIds)
            ->diff($reportableIds)
            ->values();
        $highCriticalUnansweredByLocation = $this->signals->countByLocation($highCriticalUnansweredIds, $tenant, $locationIds);
        $topDecisionLocationId = $this->locationWithMostNeedsAttention($tenant, $locationIds, $unanswered, $decisionReviewIds);

        $oldestUnanswered = (clone $unanswered)
            ->orderBy('reviewed_at', 'asc')
            ->first(['reviewed_at', 'location_id']);

        $metrics = [
            'locations_total' => Location::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('id', $locationIds)
                ->count(),
            'reviews_total' => (clone $reviews)->count(),
            'reviews_last_7d' => (clone $reviews)->where('reviewed_at', '>=', now()->subDays(7))->count(),
            'reviews_last_30d' => (clone $reviews)->where('reviewed_at', '>=', now()->subDays(30))->count(),
            'unanswered_total' => (clone $unanswered)->count(),
            'unanswered_last_7d' => (clone $unanswered)->where('reviewed_at', '>=', now()->subDays(7))->count(),
            'unanswered_last_30d' => (clone $unanswered)->where('reviewed_at', '>=', now()->subDays(30))->count(),
            'replies_prepared_total' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->count(),
            'replies_prepared_7d' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', now()->subDays(7))
                ->count(),
            'replies_prepared_30d' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
            'reviews_without_draft' => (clone $reviews)
                ->whereDoesntHave('replyDrafts')
                ->count(),
            'eligible_without_draft' => (clone $unanswered)
                ->whereDoesntHave('replyDrafts')
                ->count(),
            'replies_ready_for_review' => $this->pendingReplyDrafts($tenant, $locationIds)->count(),
            'reviews_need_action' => $this->reviewsNeedActionCount($tenant, $locationIds),
            'risky_alert_rows_open' => $openRiskAlerts->count(),
            'open_risk_reviews' => $openRiskReviewIds->count(),
            'open_risk_critical' => $openRiskAlerts
                ->filter(fn (array $alert): bool => $alert['severity'] === 'critical')
                ->pluck('review_id')
                ->unique()
                ->count(),
            'open_risk_high' => $openRiskAlerts
                ->filter(fn (array $alert): bool => $alert['severity'] === 'high')
                ->pluck('review_id')
                ->unique()
                ->count(),
            'open_risk_high_critical' => $riskSeverityByReview
                ->filter(fn (string $severity): bool => in_array($severity, ['high', 'critical'], true))
                ->count(),
            'risky_reviews_needing_decision' => $highCriticalUnansweredIds->count(),
            'reviews_needing_human_decision' => $decisionReviewIds->count(),
            'escalated_reviews_needing_decision' => $escalatedIds->count(),
            'risky_reviews_detected_30d' => ReviewRiskAlert::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', now()->subDays(30))
                ->distinct('review_id')
                ->count('review_id'),
            'reportability_needs_human' => $reportableIds->count(),
            'reportability_checked_30d' => ReviewReportabilityAnalysis::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('updated_at', '>=', now()->subDays(30))
                ->distinct('review_id')
                ->count('review_id'),
            'published_owner_replies' => (clone $reviews)
                ->where(fn (Builder $query): Builder => $query
                    ->where('is_answered', true)
                    ->orWhere('has_owner_answer', true)
                    ->orWhereNotNull('owner_answer')
                    ->orWhereNotNull('owner_reply_text'))
                ->count(),
            'reviews_analyzed_30d' => ReviewAnalysisResult::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('analyzed_at', '>=', now()->subDays(30))
                ->distinct('review_id')
                ->count('review_id'),
            'oldest_unanswered_age_days' => $oldestUnanswered?->reviewed_at === null
                ? null
                : (int) round($oldestUnanswered->reviewed_at->diffInDays(now())),
            'oldest_unanswered_location_id' => $oldestUnanswered?->location_id,
            'unanswered_location_id' => $this->unansweredLocationId($tenant, $locationIds, $unanswered),
            'unanswered_location_count' => 0,
            'unanswered_7d_location_id' => $this->recentUnansweredLocationId($tenant, $locationIds, $unanswered, 7),
            'unanswered_7d_location_count' => 0,
            'unanswered_age_0_7d' => (clone $unanswered)->where('reviewed_at', '>=', now()->subDays(7))->count(),
            'unanswered_age_8_30d' => (clone $unanswered)->where('reviewed_at', '>=', now()->subDays(30))->where('reviewed_at', '<', now()->subDays(7))->count(),
            'unanswered_age_31_90d' => (clone $unanswered)->where('reviewed_at', '>=', now()->subDays(90))->where('reviewed_at', '<', now()->subDays(30))->count(),
            'unanswered_age_91_365d' => (clone $unanswered)->where('reviewed_at', '>=', now()->subDays(365))->where('reviewed_at', '<', now()->subDays(90))->count(),
            'unanswered_age_over_365d' => (clone $unanswered)->where('reviewed_at', '<', now()->subDays(365))->count(),
            'risky_decision_top_count' => $topDecisionLocationId !== null
                ? ($highCriticalUnansweredByLocation[$topDecisionLocationId] ?? 0)
                : 0,
            'location_with_most_needs_attention' => $topDecisionLocationId,
        ];

        $metrics['unanswered_location_count'] = $this->locationCount($tenant, $locationIds, (int) ($metrics['unanswered_location_id'] ?? 0), $unanswered);
        $metrics['unanswered_7d_location_count'] = $this->locationCount($tenant, $locationIds, (int) ($metrics['unanswered_7d_location_id'] ?? 0), $unanswered, 7);

        return $metrics;
    }

    /**
     * @return array<string, int>
     */
    private function emptyMetrics(): array
    {
        return [
            'locations_total' => 0,
            'reviews_total' => 0,
            'reviews_last_7d' => 0,
            'reviews_last_30d' => 0,
            'unanswered_total' => 0,
            'unanswered_last_7d' => 0,
            'unanswered_last_30d' => 0,
            'replies_prepared_total' => 0,
            'replies_prepared_7d' => 0,
            'replies_prepared_30d' => 0,
            'reviews_without_draft' => 0,
            'eligible_without_draft' => 0,
            'replies_ready_for_review' => 0,
            'reviews_need_action' => 0,
            'risky_alert_rows_open' => 0,
            'open_risk_reviews' => 0,
            'open_risk_critical' => 0,
            'open_risk_high' => 0,
            'open_risk_high_critical' => 0,
            'risky_reviews_needing_decision' => 0,
            'reviews_needing_human_decision' => 0,
            'escalated_reviews_needing_decision' => 0,
            'risky_reviews_detected_30d' => 0,
            'reportability_needs_human' => 0,
            'reportability_checked_30d' => 0,
            'published_owner_replies' => 0,
            'reviews_analyzed_30d' => 0,
            'oldest_unanswered_age_days' => null,
            'oldest_unanswered_location_id' => null,
            'unanswered_location_id' => null,
            'unanswered_location_count' => 0,
            'unanswered_7d_location_id' => null,
            'unanswered_7d_location_count' => 0,
            'unanswered_age_0_7d' => 0,
            'unanswered_age_8_30d' => 0,
            'unanswered_age_31_90d' => 0,
            'unanswered_age_91_365d' => 0,
            'unanswered_age_over_365d' => 0,
            'location_with_most_needs_attention' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function overallStatus(array $metrics): string
    {
        if (($metrics['reviews_needing_human_decision'] ?? 0) > 0) {
            return self::STATUS_ACTION_REQUIRED;
        }

        if (($metrics['unanswered_last_30d'] ?? 0) > 0 || ($metrics['replies_ready_for_review'] ?? 0) > 0) {
            return self::STATUS_NEEDS_ATTENTION;
        }

        return self::STATUS_HEALTHY;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  Collection<int, Location>  $locations
     */
    private function summaryLine(array $metrics, string $status, Collection $locations): string
    {
        if ($status === self::STATUS_HEALTHY) {
            return __('Your reputation looks healthy overall.');
        }

        $topRiskLocation = $this->locationById($locations, $metrics['location_with_most_needs_attention']);

        if (($metrics['risky_reviews_needing_decision'] ?? 0) > 0) {
            return $topRiskLocation !== null
                ? __(':name has risky reviews that need your decision.', ['name' => $topRiskLocation->name])
                : __('Risky reviews need your decision.');
        }

        if (($metrics['reportability_needs_human'] ?? 0) > 0) {
            return __('Some reviews may violate Google policy and need your decision.');
        }

        if (($metrics['unanswered_last_30d'] ?? 0) > 0) {
            $unansweredLocation = $this->locationById($locations, $metrics['unanswered_7d_location_id']);

            return $unansweredLocation !== null
                ? __(':name has recent reviews still waiting for replies.', ['name' => $unansweredLocation->name])
                : __('Recent reviews are still waiting for replies.');
        }

        return __('Your reputation looks healthy overall.');
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>|null  $theme
     * @param  Collection<int, Location>  $locations
     * @return array<int, array{key: string, text: string, tone: string}>
     */
    private function foundItems(array $metrics, ?array $theme, Collection $locations): array
    {
        $items = [];

        $topRiskLocation = $this->locationById($locations, $metrics['location_with_most_needs_attention']);

        if (($metrics['risky_reviews_needing_decision'] ?? 0) > 0) {
            $items[] = [
                'key' => 'risky_reviews',
                'text' => $topRiskLocation !== null && ($metrics['risky_decision_top_count'] ?? 0) > 0
                    ? __(':name has :count risky reviews needing your decision.', [
                        'name' => $topRiskLocation->name,
                        'count' => $metrics['risky_decision_top_count'],
                    ])
                    : __(':count risky reviews need your decision.', ['count' => $metrics['risky_reviews_needing_decision']]),
                'tone' => 'danger',
            ];
        }

        if (($metrics['reportability_needs_human'] ?? 0) > 0 && count($items) < self::MAX_FINDINGS) {
            $items[] = [
                'key' => 'reportability',
                'text' => __(':count reviews may violate Google policy and need your decision.', [
                    'count' => $metrics['reportability_needs_human'],
                ]),
                'tone' => 'warning',
            ];
        }

        if (($metrics['unanswered_7d_location_count'] ?? 0) > 0 && count($items) < self::MAX_FINDINGS) {
            $unansweredLocation = $this->locationById($locations, $metrics['unanswered_7d_location_id']);

            if ($unansweredLocation !== null && ($metrics['unanswered_7d_location_count'] ?? 0) >= 3) {
                $items[] = [
                    'key' => 'recent_unanswered',
                    'text' => __(':name has :count reviews from this week still needing replies.', [
                        'name' => $unansweredLocation->name,
                        'count' => $metrics['unanswered_7d_location_count'],
                    ]),
                    'tone' => 'warning',
                ];
            } elseif (count($items) < self::MAX_FINDINGS) {
                $items[] = [
                    'key' => 'recent_unanswered',
                    'text' => __(':count reviews from this week still need replies.', ['count' => $metrics['unanswered_7d_location_count']]),
                    'tone' => 'warning',
                ];
            }
        }

        if ($theme !== null && count($items) < self::MAX_FINDINGS) {
            $items[] = [
                'key' => 'recurring_theme',
                'text' => $this->themeSentence($theme),
                'tone' => 'warning',
            ];
        }

        if ($metrics['reviews_last_7d'] > 0 && count($items) < self::MAX_FINDINGS) {
            $items[] = [
                'key' => 'review_momentum',
                'text' => __(':count new reviews in the last 7 days.', ['count' => $metrics['reviews_last_7d']]),
                'tone' => 'positive',
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return array<int, array{label: string, value: int, period: string}>
     */
    private function preparedItems(array $metrics): array
    {
        $items = [];

        if ($metrics['reviews_analyzed_30d'] > 0) {
            $items[] = [
                'label' => __('reviews analyzed'),
                'value' => $metrics['reviews_analyzed_30d'],
                'period' => __('last 30 days'),
            ];
        }

        if ($metrics['replies_prepared_30d'] > 0) {
            $items[] = [
                'label' => __('suggested replies prepared'),
                'value' => $metrics['replies_prepared_30d'],
                'period' => __('last 30 days'),
            ];
        }

        if ($metrics['risky_reviews_detected_30d'] > 0) {
            $items[] = [
                'label' => __('risky reviews identified'),
                'value' => $metrics['risky_reviews_detected_30d'],
                'period' => __('last 30 days'),
            ];
        }

        if ($metrics['reportability_checked_30d'] > 0) {
            $items[] = [
                'label' => __('reviews checked for policy issues'),
                'value' => $metrics['reportability_checked_30d'],
                'period' => __('last 30 days'),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  Collection<int, Location>  $locations
     * @return array<int, array{key: string, title: string, count: int, detail: string, link: string, tone: string}>
     */
    private function needsYouItems(array $metrics, Collection $locations): array
    {
        $items = [];
        $topRiskLocation = $this->locationById($locations, $metrics['location_with_most_needs_attention']);

        if (($metrics['risky_reviews_needing_decision'] ?? 0) > 0) {
            $items[] = [
                'key' => 'risky_reviews',
                'title' => trans_choice('{1} :count risky review needs your decision|[2,*] :count risky reviews need your decision',
                    $metrics['risky_reviews_needing_decision'],
                    ['count' => $metrics['risky_reviews_needing_decision']],
                ),
                'count' => $metrics['risky_reviews_needing_decision'],
                'detail' => $topRiskLocation !== null
                    ? __('Most at :name', ['name' => $topRiskLocation->name])
                    : __('Review before replying.'),
                'link' => 'risk_alerts',
                'tone' => 'danger',
            ];
        }

        if (($metrics['reportability_needs_human'] ?? 0) > 0 && count($items) < self::MAX_NEEDS_YOU_ITEMS) {
            $items[] = [
                'key' => 'reportability',
                'title' => trans_choice('{1} :count review may need a Google policy review|[2,*] :count reviews may need a Google policy review',
                    $metrics['reportability_needs_human'],
                    ['count' => $metrics['reportability_needs_human']],
                ),
                'count' => $metrics['reportability_needs_human'],
                'detail' => __('Your decision is required before any report could be considered.'),
                'link' => 'reportable',
                'tone' => 'warning',
            ];
        }

        if (($metrics['escalated_reviews_needing_decision'] ?? 0) > 0 && count($items) < self::MAX_NEEDS_YOU_ITEMS) {
            $items[] = [
                'key' => 'escalated_replies',
                'title' => trans_choice('{1} :count review needs a human-written reply|[2,*] :count reviews need a human-written reply',
                    $metrics['escalated_reviews_needing_decision'],
                    ['count' => $metrics['escalated_reviews_needing_decision']],
                ),
                'count' => $metrics['escalated_reviews_needing_decision'],
                'detail' => __('Greplio could not prepare a safe reply.'),
                'link' => 'reviews',
                'tone' => 'warning',
            ];
        }

        return array_slice($items, 0, self::MAX_NEEDS_YOU_ITEMS);
    }

    /**
     * @return array<int, string>
     */
    private function nextItems(bool $autoDraftEnabled): array
    {
        $items = [__("I'll continue monitoring incoming reviews.")];

        if ($autoDraftEnabled) {
            $items[] = __('New routine reviews will receive suggested replies automatically.');
        }

        $items[] = __("I'll escalate sensitive reviews instead of treating them as routine.");

        return $items;
    }

    /**
     * Deterministic recurring-theme detector built on stored analysis data.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>|null
     */
    private function recurringTheme(Tenant $tenant, array $locationIds): ?array
    {
        $current = $this->complaintCategoryCounts($tenant, $locationIds, now()->subDays(30), now());
        $previous = $this->complaintCategoryCounts($tenant, $locationIds, now()->subDays(60), now()->subDays(30));

        $candidates = [];

        foreach ($current as $category => $count) {
            if (in_array($category, self::NON_THEME_CATEGORIES, true) || $count < 3) {
                continue;
            }

            $previousCount = $previous[$category] ?? 0;
            $candidates[] = [
                'key' => $category,
                'count' => $count,
                'previous_count' => $previousCount,
                'increased' => $count > $previousCount + 1,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (array $a, array $b): int => [$b['increased'], $b['count']] <=> [$a['increased'], $a['count']]);

        $top = $candidates[0];
        $top['label'] = self::THEME_LABELS[$top['key']] ?? str($top['key'])->replace('_', ' ')->toString();
        $top['location'] = $this->themeLocation($tenant, $locationIds, $top['key'], now()->subDays(30), now());

        return $top;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, int>
     */
    private function complaintCategoryCounts(Tenant $tenant, array $locationIds, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $counts = [];

        ReviewAnalysisResult::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('analyzed_at', '>=', $from)
            ->where('analyzed_at', '<', $to)
            ->pluck('complaint_categories')
            ->each(function (mixed $categories) use (&$counts): void {
                foreach ((array) $categories as $category) {
                    $key = strtolower(trim((string) $category));

                    if ($key === '') {
                        continue;
                    }

                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            });

        arsort($counts);

        return $counts;
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array{location_id: int, count: int}|null
     */
    private function themeLocation(Tenant $tenant, array $locationIds, string $category, \DateTimeInterface $from, \DateTimeInterface $to): ?array
    {
        $rows = ReviewAnalysisResult::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('analyzed_at', '>=', $from)
            ->where('analyzed_at', '<', $to)
            ->get(['location_id', 'complaint_categories']);

        $counts = [];

        foreach ($rows as $row) {
            foreach ((array) $row->complaint_categories as $rowCategory) {
                if (strtolower(trim((string) $rowCategory)) === $category) {
                    $counts[(int) $row->location_id] = ($counts[(int) $row->location_id] ?? 0) + 1;
                }
            }
        }

        if ($counts === []) {
            return null;
        }

        arsort($counts);
        $topLocationId = (int) array_key_first($counts);
        $topCount = $counts[$topLocationId];
        $total = array_sum($counts);

        if ($topCount < 3 || $total === 0 || ($topCount / $total) < 0.5) {
            return null;
        }

        return [
            'location_id' => $topLocationId,
            'count' => $topCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $theme
     */
    private function themeSentence(array $theme): string
    {
        $label = $theme['label'];
        $count = $theme['count'];
        $location = $theme['location'] ?? null;
        $locationName = $location !== null
            ? Location::query()->whereKey($location['location_id'])->value('name')
            : null;

        if (($theme['increased'] ?? false) === true) {
            $sentence = __('Customers are mentioning :label more — :count reviews this month vs :previous last month.', [
                'label' => $label,
                'count' => $count,
                'previous' => $theme['previous_count'],
            ]);

            return $locationName !== null
                ? $sentence.' '.__('Most at :name.', ['name' => $locationName])
                : $sentence;
        }

        return $locationName !== null
            ? __('Customers mentioned :label in :count reviews this month at :name.', [
                'label' => $label,
                'count' => $count,
                'name' => $locationName,
            ])
            : __('Customers mentioned :label in :count reviews this month.', [
                'label' => $label,
                'count' => $count,
            ]);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @param  Collection<int, int>  $decisionReviewIds
     */
    private function locationWithMostNeedsAttention(
        Tenant $tenant,
        array $locationIds,
        Builder $unanswered,
        Collection $decisionReviewIds,
    ): ?int {
        $decisionsByLocation = $this->signals->countByLocation($decisionReviewIds, $tenant, $locationIds);

        if ($decisionsByLocation !== []) {
            arsort($decisionsByLocation);

            return (int) array_key_first($decisionsByLocation);
        }

        // No current human decisions: point at the location with the most
        // recent (30-day) unanswered workload so the briefing stays useful.
        $recentUnanswered = (clone $unanswered)
            ->where('reviewed_at', '>=', now()->subDays(30))
            ->pluck('location_id')
            ->countBy()
            ->all();

        if ($recentUnanswered === []) {
            return null;
        }

        arsort($recentUnanswered);

        return (int) array_key_first($recentUnanswered);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function unansweredLocationId(Tenant $tenant, array $locationIds, Builder $unanswered): ?int
    {
        $counts = (clone $unanswered)
            ->whereIn('location_id', $locationIds)
            ->selectRaw('location_id, count(*) as total')
            ->groupBy('location_id')
            ->orderByDesc('total')
            ->pluck('total', 'location_id');

        if ($counts->isEmpty()) {
            return null;
        }

        return (int) $counts->keys()->first();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function recentUnansweredLocationId(Tenant $tenant, array $locationIds, Builder $unanswered, int $days): ?int
    {
        $counts = (clone $unanswered)
            ->whereIn('location_id', $locationIds)
            ->where('reviewed_at', '>=', now()->subDays($days))
            ->selectRaw('location_id, count(*) as total')
            ->groupBy('location_id')
            ->orderByDesc('total')
            ->pluck('total', 'location_id');

        if ($counts->isEmpty()) {
            return null;
        }

        return (int) $counts->keys()->first();
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function locationCount(Tenant $tenant, array $locationIds, int $locationId, Builder $unanswered, ?int $days = null): int
    {
        if ($locationId === 0) {
            return 0;
        }

        $query = (clone $unanswered)
            ->whereIn('location_id', $locationIds)
            ->where('location_id', $locationId);

        if ($days !== null) {
            $query->where('reviewed_at', '>=', now()->subDays($days));
        }

        return $query->count();
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function locationById(Collection $locations, int|string|null $locationId): ?Location
    {
        if ($locationId === null) {
            return null;
        }

        return $locations->firstWhere('id', (int) $locationId);
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function reviewsNeedActionCount(Tenant $tenant, array $locationIds): int
    {
        // Mirrors the Reviews page default "Needs action" view.
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where(function (Builder $query): Builder {
                return $query
                    ->where(fn (Builder $query): Builder => $this->scopeNeedsReply($query))
                    ->orWhere(fn (Builder $query): Builder => $this->scopeReadyReply($query))
                    ->orWhere(fn (Builder $query): Builder => $this->scopeBlockedReview($query));
            })
            ->count();
    }

    private function scopeNeedsReply(Builder $query): Builder
    {
        return $query
            ->where('is_answered', false)
            ->where('has_owner_answer', false)
            ->whereNull('owner_answer')
            ->whereNull('owner_reply_text')
            ->whereDoesntHave('replyDrafts')
            ->where(function (Builder $query): Builder {
                return $query
                    ->whereDoesntHave('latestAnalysisResult')
                    ->orWhereHas('latestAnalysisResult', fn (Builder $query): Builder => $query->where('reply_needed', true));
            });
    }

    private function scopeReadyReply(Builder $query): Builder
    {
        return $query
            ->where('is_answered', false)
            ->where('has_owner_answer', false)
            ->whereNull('owner_answer')
            ->whereNull('owner_reply_text')
            ->whereHas('replyDrafts', fn (Builder $query): Builder => $query
                ->whereNotIn('status', [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED])
                ->where(function (Builder $query): Builder {
                    return $query
                        ->whereNull('publish_status')
                        ->orWhereNotIn('publish_status', [
                            ReviewReplyPublishStatus::PUBLISHED,
                            ReviewReplyPublishStatus::PUBLISH_BLOCKED,
                            ReviewReplyPublishStatus::FAILED,
                        ]);
                }));
    }

    private function scopeBlockedReview(Builder $query): Builder
    {
        return $query->whereHas('replyDrafts', fn (Builder $query): Builder => $query
            ->where('publish_status', ReviewReplyPublishStatus::PUBLISH_BLOCKED)
            ->orWhereIn('status', [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED]));
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location_id: int}>
     */
    private function pendingReplyDrafts(Tenant $tenant, array $locationIds): Collection
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
            ->whereDoesntHave('review', fn (Builder $query): Builder => $query
                ->where('has_owner_answer', true)
                ->orWhere('is_answered', true)
                ->orWhereNotNull('owner_answer')
                ->orWhereNotNull('owner_reply_text'))
            ->get(['id', 'location_id'])
            ->map(fn (ReviewReplyDraft $draft): array => ['location_id' => (int) $draft->location_id]);
    }
}
