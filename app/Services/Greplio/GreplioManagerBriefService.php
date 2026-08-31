<?php

namespace App\Services\Greplio;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Workspace-level Greplio Reputation & Growth Manager briefing.
 *
 * This is an ORCHESTRATION service only: it combines existing tenant-scoped
 * records and existing services into a short operational briefing. It is not
 * a new source of domain truth, it never calls providers, and it never calls
 * an LLM. Every number it returns is derived from real tenant data.
 */
class GreplioManagerBriefService
{
    public const MAX_NEEDS_YOU_ITEMS = 5;

    public const STATUS_HEALTHY = 'healthy';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_ACTION_REQUIRED = 'action_required';

    public const STATUS_ONBOARDING = 'onboarding';

    /**
     * Profile-health diagnostics that materially affect a Google profile
     * (missing core fields, low completeness). Stale posting cadence is a
     * growth opportunity surfaced separately (NEXT OPPORTUNITY), and
     * photo/logo/count signals are treated as growth opportunities, not as
     * a "location needs attention" state.
     */
    private const SIGNIFICANT_PROFILE_CODES = [
        'missing-website',
        'missing-phone',
        'missing-hours',
        'missing-address',
        'profile_completeness',
    ];

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly GoogleProfileHealthService $profileHealth,
        private readonly LocationSeoSuggestionQueueService $suggestionQueue,
        private readonly ManagerSignalResolver $signals,
        private readonly GoogleContentManagerDecisionService $contentDecision,
        private readonly LocalVisibilityManagerDecisionService $visibilityManager,
        private readonly GreplioNextBestActionService $nextBestAction,
        private readonly GreplioNextBestActionExplanationService $executiveExplanation,
        private readonly GreplioTrustSummaryService $trustSummary,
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

        return $this->operationalBrief($tenant, $user, $locationIds);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    private function operationalBrief(Tenant $tenant, User $user, array $locationIds): array
    {
        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get(['id', 'name', 'status', 'tenant_id']);

        $snapshots = $this->latestProfileSnapshots($tenant, $locationIds);
        $healthIssues = $this->profileHealth->issuesForTenant($tenant->id, $user, $tenant);
        $issuesByLocation = $healthIssues->groupBy('location_id');
        $significantIssues = $healthIssues
            ->filter(fn (array $issue): bool => in_array($issue['code'], self::SIGNIFICANT_PROFILE_CODES, true))
            ->values();
        $significantIssuesByLocation = $significantIssues->groupBy('location_id');

        $openRiskAlerts = $this->signals->openRiskAlertRows($tenant, $locationIds);
        $decisionReviewIds = $this->signals->needsHumanDecisionReviewIds($tenant, $locationIds);
        $decisionsByLocation = $this->signals->countByLocation($decisionReviewIds, $tenant, $locationIds);
        $unanswered = $this->unansweredReviews($tenant, $locationIds);
        $pendingDrafts = $this->pendingReplyDrafts($tenant, $locationIds);
        $readyPosts = $this->readyGooglePosts($tenant, $locationIds);

        $metrics = $this->metrics($tenant, $user, $locationIds, $openRiskAlerts, $decisionReviewIds);
        $metrics['locations_total'] = $locations->count();
        $metrics['profile_health_issues'] = $healthIssues->count();
        $metrics['profile_health_locations'] = $issuesByLocation->count();
        $metrics['profile_health_significant_locations'] = $significantIssuesByLocation->count();
        $visibilitySignal = $this->visibilityManager->dashboardSignal($tenant, $user, $locationIds);
        $metrics['visibility_signal_present'] = $visibilitySignal !== null;
        $metrics['visibility_priority_query'] = $visibilitySignal['priority_query'] ?? null;
        $nba = $this->nextBestAction->determineFor($tenant, $user);
        $metrics['next_best_action_total_candidates'] = $nba['total_candidates'];
        $metrics['next_best_action_priority_class'] = $nba['winner']['priority_class'] ?? null;
        $metrics['next_best_action_winner_action_type'] = $nba['winner']['action_type'] ?? null;
        $metrics['next_best_action_winner_location_name'] = $nba['winner']['target_location_name'] ?? null;
        $metrics['next_best_action_explanation_present'] = $this->executiveExplanation->explanationForBrief($tenant, $nba) !== null;
        $metrics['next_best_action_winner_action_type'] = $nba['winner']['action_type'] ?? null;

        $healthyLocationIds = $this->healthyLocationIds(
            $locations,
            $snapshots,
            $decisionsByLocation,
            $significantIssuesByLocation,
        );
        $metrics['locations_healthy'] = count($healthyLocationIds);
        $metrics['locations_needing_attention'] = $locations->count() - count($healthyLocationIds);

        $topDecisionLocation = $this->locationWithMostIds($locations, $decisionReviewIds);
        $topUnansweredLocation = $this->locationWithMost($locations, $unanswered);
        $topSignificantIssueLocation = $this->locationWithMost($locations, $significantIssues);
        $contentGapLocation = $this->contentGapLocation($locations);
        $contentGapCandidate = $contentGapLocation !== null
            ? $this->contentDecision->bestCandidate($contentGapLocation)
            : null;
        $contentConnectionRequired = $this->contentConnectionRequired($locations);

        $status = $this->overallStatus($metrics);

        return [
            'status' => $status,
            'summary_line' => $this->summaryLine($locations->count(), count($healthyLocationIds), $status),
            'found' => $this->foundItems(
                $metrics,
                $topDecisionLocation,
                $decisionsByLocation,
                $contentGapLocation,
                $topUnansweredLocation,
                $topSignificantIssueLocation,
            ),
            'handled' => $this->handledItems($metrics),
            'needs_you' => $this->needsYouItems(
                $metrics,
                $topDecisionLocation,
                $topSignificantIssueLocation,
                $contentGapLocation,
                $contentConnectionRequired,
            ),
            'next_opportunity' => $this->opportunityFromWinner($nba['winner']),
            'executive_explanation' => $this->executiveExplanation->explanationForBrief($tenant, $nba),
            'trust_summary' => $this->trustSummary->summaryFor($tenant),
            'proof_summary' => app(GreplioProofOfValueService::class)->summaryFor($tenant),
            'locations' => $locations
                ->map(fn (Location $location): array => [
                    'id' => $location->id,
                    'name' => $location->name,
                    'healthy' => in_array($location->id, $healthyLocationIds, true),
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
                ? __('Greplio is ready, but you have no locations assigned yet.')
                : __('Greplio is ready to start monitoring your business on Google.'),
            'found' => [[
                'key' => 'no_locations',
                'text' => $emptyReason,
                'tone' => 'info',
            ]],
            'handled' => [],
            'needs_you' => $hasTenantLocations
                ? []
                : [[
                    'key' => 'add_location',
                    'title' => __('Add your first location'),
                    'detail' => __('Connect a Google Business Profile and Greplio starts monitoring.'),
                    'link' => 'add_location',
                    'tone' => 'primary',
                ]],
            'next_opportunity' => null,
            'executive_explanation' => null,
            'trust_summary' => null,
            'locations' => [],
            'metrics' => $this->emptyMetrics(),
            'empty' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, int>
     */
    /**
     * @param  array<int, int>  $locationIds
     * @param  Collection<int, array{id: int, review_id: int, location_id: int, severity: string}>  $openRiskAlerts
     * @param  Collection<int, int>  $decisionReviewIds
     * @return array<string, mixed>
     */
    private function metrics(Tenant $tenant, User $user, array $locationIds, Collection $openRiskAlerts, Collection $decisionReviewIds): array
    {
        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);

        $riskSeverityByReview = $this->signals->effectiveSeverityByReview($openRiskAlerts);

        return [
            'reviews_monitored_7d' => (clone $reviews)->where('created_at', '>=', now()->subDays(7))->count(),
            'reviews_analyzed' => ReviewAnalysisResult::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->distinct('review_id')
                ->count('review_id'),
            'reviews_last_7d' => (clone $reviews)->where('created_at', '>=', now()->subDays(7))->count(),
            'reviews_need_action' => $this->reviewsNeedActionCount($tenant, $locationIds),
            'risky_alert_rows_open' => $openRiskAlerts->count(),
            'risky_reviews_open' => $riskSeverityByReview->count(),
            'risky_reviews_open_high_critical' => $riskSeverityByReview
                ->filter(fn (string $severity): bool => in_array($severity, ['high', 'critical'], true))
                ->count(),
            'risky_reviews_needing_decision' => $this->signals->highCriticalUnansweredReviewIds($tenant, $locationIds)->count(),
            'reviews_needing_human_decision' => $decisionReviewIds->count(),
            'risky_reviews_detected_30d' => ReviewRiskAlert::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', now()->subDays(30))
                ->distinct('review_id')
                ->count('review_id'),
            'reportability_needs_review' => $this->signals->reportableReviewIds($tenant, $locationIds)->count(),
            'reviews_unanswered_30d' => (clone $reviews)
                ->where('is_answered', false)
                ->where('has_owner_answer', false)
                ->whereNull('owner_answer')
                ->whereNull('owner_reply_text')
                ->where('reviewed_at', '>=', now()->subDays(30))
                ->count(),
            'replies_prepared_30d' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
            'replies_ready_for_review' => $this->pendingReplyDrafts($tenant, $locationIds)->count(),
            'google_posts_draft_ready' => $this->readyGooglePosts($tenant, $locationIds)->count(),
            'google_posts_published_30d' => LocationSeoSuggestion::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('publish_status', 'published')
                ->where(function (Builder $query): Builder {
                    return $query
                        ->where('published_at', '>=', now()->subDays(30))
                        ->orWhere('provider_confirmed_at', '>=', now()->subDays(30));
                })
                ->count(),
            'content_suggestions_best' => $this->suggestionQueue->contentCounts($tenant->id, $user, $tenant)['best'],
            'content_suggestions_ready_now' => $this->suggestionQueue->contentCounts($tenant->id, $user, $tenant)['ready_now'],
            'review_requests_sent_30d' => ReviewRequestCampaignRecipient::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereNotNull('sent_at')
                ->where('sent_at', '>=', now()->subDays(30))
                ->count(),
            'open_high_priority_tasks' => ReputationTask::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
                ->where(function (Builder $query): Builder {
                    return $query
                        ->where('metadata->priority', 'high')
                        ->orWhere('metadata->priority', 'critical');
                })
                ->count(),
            'critical_alerts' => $this->openCriticalAlerts($tenant, $locationIds)->count(),
            'qr_scans_30d' => ReviewRequestAssetScanEvent::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('scanned_at', '>=', now()->subDays(30))
                ->count(),
            'weekly_reports_30d' => WeeklyReport::query()
                ->where('tenant_id', $tenant->id)
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
        ];
    }

    /**
     * @return array<string, int|bool|string|null>
     */
    private function emptyMetrics(): array
    {
        return [
            'locations_total' => 0,
            'locations_healthy' => 0,
            'locations_needing_attention' => 0,
            'reviews_monitored_7d' => 0,
            'reviews_analyzed' => 0,
            'reviews_last_7d' => 0,
            'reviews_need_action' => 0,
            'risky_alert_rows_open' => 0,
            'risky_reviews_open' => 0,
            'risky_reviews_open_high_critical' => 0,
            'risky_reviews_needing_decision' => 0,
            'reviews_needing_human_decision' => 0,
            'risky_reviews_detected_30d' => 0,
            'reportability_needs_review' => 0,
            'reviews_unanswered_30d' => 0,
            'replies_prepared_30d' => 0,
            'replies_ready_for_review' => 0,
            'google_posts_draft_ready' => 0,
            'google_posts_published_30d' => 0,
            'content_suggestions_best' => 0,
            'content_suggestions_ready_now' => 0,
            'review_requests_sent_30d' => 0,
            'open_high_priority_tasks' => 0,
            'critical_alerts' => 0,
            'qr_scans_30d' => 0,
            'weekly_reports_30d' => 0,
            'profile_health_issues' => 0,
            'profile_health_locations' => 0,
            'profile_health_significant_locations' => 0,
            'visibility_signal_present' => false,
            'visibility_priority_query' => null,
            'next_best_action_explanation_present' => false,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     */
    private function reviewsNeedActionCount(Tenant $tenant, array $locationIds): int
    {
        // Mirrors the Reviews page default "Needs action" view so the manager
        // count always matches the workflow the customer can open.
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
        // Mirrors the Reviews page "blocked" filter exactly (draft-level
        // block only). Reviews with an open risk/reportability flag but no
        // draft are surfaced separately by the manager's risky/reportable
        // items, keeping this count consistent with the page's default view.
        return $query->whereHas('replyDrafts', fn (Builder $query): Builder => $query
            ->where('publish_status', ReviewReplyPublishStatus::PUBLISH_BLOCKED)
            ->orWhereIn('status', [ReviewReplyDraftStatus::REJECTED, ReviewReplyDraftStatus::ARCHIVED]));
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location_id: int<0, max>}>
     */
    private function openCriticalAlerts(Tenant $tenant, array $locationIds): Collection
    {
        return GreplioAlert::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('status', [GreplioAlertStatus::PENDING, GreplioAlertStatus::ACKNOWLEDGED])
            ->where('severity', GreplioAlertSeverity::CRITICAL)
            ->get(['id', 'location_id'])
            ->map(fn (GreplioAlert $alert): array => ['location_id' => (int) $alert->location_id]);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location_id: int<0, max>}>
     */
    private function unansweredReviews(Tenant $tenant, array $locationIds): Collection
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('is_answered', false)
            ->get(['id', 'location_id'])
            ->map(fn (Review $review): array => ['location_id' => (int) $review->location_id]);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location_id: int<0, max>}>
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

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location_id: int}>
     */
    private function readyGooglePosts(Tenant $tenant, array $locationIds): Collection
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where(function (Builder $query): void {
                $query->where('publish_status', 'ready')
                    ->orWhere(function (Builder $query): void {
                        $query->where('publish_status', 'draft')
                            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY);
                    });
            })
            ->get(['id', 'location_id'])
            ->map(fn ($post): array => ['location_id' => (int) $post->location_id]);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, BusinessProfileSnapshot>
     */
    private function latestProfileSnapshots(Tenant $tenant, array $locationIds): Collection
    {
        return BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->get()
            ->unique('location_id')
            ->keyBy('location_id');
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, BusinessProfileSnapshot>  $snapshots
     * @param  array<int, int>  $decisionsByLocation
     * @param  Collection<int, Collection<int, array{code: string}>>  $significantIssues
     * @return array<int, int>
     */
    private function healthyLocationIds(
        Collection $locations,
        Collection $snapshots,
        array $decisionsByLocation,
        Collection $significantIssues,
    ): array {
        return $locations
            ->filter(function (Location $location) use ($snapshots, $decisionsByLocation, $significantIssues): bool {
                $snapshot = $snapshots->get($location->id);

                if ($snapshot === null) {
                    return false;
                }

                if ($snapshot->synced_at !== null && Carbon::parse($snapshot->synced_at)->lt(now()->subDays(7))) {
                    return false;
                }

                if (($decisionsByLocation[$location->id] ?? 0) > 0) {
                    return false;
                }

                return ($significantIssues[$location->id] ?? collect())->isEmpty();
            })
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, int>  $metrics
     */
    private function overallStatus(array $metrics): string
    {
        if (($metrics['reviews_needing_human_decision'] ?? 0) > 0) {
            return self::STATUS_ACTION_REQUIRED;
        }

        if (($metrics['profile_health_significant_locations'] ?? 0) > 0
            || ($metrics['google_posts_draft_ready'] ?? 0) > 0
            || ($metrics['reviews_unanswered_30d'] ?? 0) > 0) {
            return self::STATUS_NEEDS_ATTENTION;
        }

        return self::STATUS_HEALTHY;
    }

    private function summaryLine(int $total, int $healthy, string $status): string
    {
        if ($status === self::STATUS_HEALTHY) {
            return __('All :count locations are healthy', ['count' => $total]);
        }

        return __(':healthy of :total locations are healthy', [
            'healthy' => $healthy,
            'total' => $total,
        ]);
    }

    /**
     * @param  array<string, int>  $metrics
     * @return array<int, array{key: string, text: string, tone: string}>
     */
    private function foundItems(
        array $metrics,
        ?Location $topDecisionLocation,
        array $decisionsByLocation,
        ?Location $contentGapLocation,
        ?Location $topUnansweredLocation,
        ?Location $topSignificantIssueLocation,
    ): array {
        $items = [];

        if ($topDecisionLocation !== null && ($metrics['reviews_needing_human_decision'] ?? 0) > 0) {
            $items[] = [
                'key' => 'reviews_decision',
                'text' => __(':name has :count reviews needing your decision.', [
                    'name' => $topDecisionLocation->name,
                    'count' => $decisionsByLocation[$topDecisionLocation->id] ?? 0,
                ]),
                'tone' => 'danger',
            ];
        }

        if ($contentGapLocation !== null) {
            $items[] = [
                'key' => 'content_gap',
                'text' => __(':name needs fresh Google content.', ['name' => $contentGapLocation->name]),
                'tone' => 'warning',
            ];
        }

        if (count($items) < 3 && $topSignificantIssueLocation !== null && $metrics['profile_health_significant_locations'] > 0) {
            $items[] = [
                'key' => 'profile_health',
                'text' => __(':name needs Google profile attention.', ['name' => $topSignificantIssueLocation->name]),
                'tone' => 'warning',
            ];
        }

        if (count($items) < 3 && $topUnansweredLocation !== null && ($metrics['reviews_unanswered_30d'] ?? 0) > 0) {
            $items[] = [
                'key' => 'recent_unanswered',
                'text' => __(':name has recent reviews that still need replies.', ['name' => $topUnansweredLocation->name]),
                'tone' => 'warning',
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, int>  $metrics
     * @return array<int, array{label: string, value: int, period: string}>
     */
    private function handledItems(array $metrics): array
    {
        $items = [];

        if ($metrics['reviews_monitored_7d'] > 0) {
            $items[] = [
                'label' => __('reviews monitored'),
                'value' => $metrics['reviews_monitored_7d'],
                'period' => __('last 7 days'),
            ];
        }

        if ($metrics['replies_prepared_30d'] > 0) {
            $items[] = [
                'label' => __('replies prepared'),
                'value' => $metrics['replies_prepared_30d'],
                'period' => __('last 30 days'),
            ];
        }

        if ($metrics['risky_reviews_detected_30d'] > 0) {
            $items[] = [
                'label' => __('risky reviews detected'),
                'value' => $metrics['risky_reviews_detected_30d'],
                'period' => __('last 30 days'),
            ];
        }

        if ($metrics['content_suggestions_best'] > 0) {
            $items[] = [
                'label' => __('content ideas ready'),
                'value' => $metrics['content_suggestions_best'],
                'period' => __('curated'),
            ];
        }

        if ($metrics['google_posts_published_30d'] > 0) {
            $items[] = [
                'label' => __('Google posts published'),
                'value' => $metrics['google_posts_published_30d'],
                'period' => __('confirmed by Google'),
            ];
        }

        if ($metrics['review_requests_sent_30d'] > 0) {
            $items[] = [
                'label' => __('review requests sent'),
                'value' => $metrics['review_requests_sent_30d'],
                'period' => __('last 30 days'),
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, int>  $metrics
     * @return array<int, array{key: string, title: string, count: int, detail: string, link: string, tone: string}>
     */
    private function needsYouItems(
        array $metrics,
        ?Location $topDecisionLocation,
        ?Location $topSignificantIssueLocation,
        ?Location $contentGapLocation,
        bool $contentConnectionRequired,
    ): array {
        $items = [];

        if (($metrics['reviews_needing_human_decision'] ?? 0) > 0) {
            $items[] = [
                'key' => 'reviews_decision',
                'title' => trans_choice('{1} :count review needs your decision|[2,*] :count reviews need your decision',
                    $metrics['reviews_needing_human_decision'],
                    ['count' => $metrics['reviews_needing_human_decision']],
                ),
                'count' => $metrics['reviews_needing_human_decision'],
                'detail' => $topDecisionLocation !== null
                    ? __('Sensitive reviews and policy checks; most at :name', ['name' => $topDecisionLocation->name])
                    : '',
                'link' => 'reviews',
                'tone' => 'danger',
            ];
        }

        if (($metrics['google_posts_draft_ready'] ?? 0) > 0) {
            $items[] = [
                'key' => 'posts_ready',
                'title' => __('Google posts ready to review'),
                'count' => $metrics['google_posts_draft_ready'],
                'detail' => __('Approval required before anything is published.'),
                'link' => 'google_posts',
                'tone' => 'warning',
            ];
        }

        if (($metrics['profile_health_significant_locations'] ?? 0) > 0) {
            $items[] = [
                'key' => 'profile_health',
                'title' => __('Google profile needs attention'),
                'count' => $metrics['profile_health_significant_locations'],
                'detail' => $topSignificantIssueLocation !== null
                    ? __('Most affected: :name', ['name' => $topSignificantIssueLocation->name])
                    : '',
                'link' => 'profile_health',
                'tone' => 'warning',
            ];
        }

        if ($contentConnectionRequired && $contentGapLocation !== null) {
            $items[] = [
                'key' => 'google_connection',
                'title' => __('Google connection required before publication'),
                'count' => 1,
                'detail' => __(':name can be prepared locally, but Google must be connected to publish.', ['name' => $contentGapLocation->name]),
                'link' => 'locations',
                'tone' => 'info',
            ];
        }

        return array_slice($items, 0, self::MAX_NEEDS_YOU_ITEMS);
    }

    /**
     * @param  array<string, mixed>|null  $winner
     * @return array{title: string, text: string, link: string, tone: string, why_now: string}|null
     */
    private function opportunityFromWinner(?array $winner): ?array
    {
        if ($winner === null) {
            return null;
        }

        $actionType = (string) ($winner['action_type'] ?? '');
        $title = (string) ($winner['title'] ?? '');
        $text = (string) ($winner['summary'] ?? '');
        $whyNow = (string) ($winner['why_now'] ?? '');

        $link = match ($actionType) {
            'review_human_decision', 'answer_review', 'review_reply_approval' => 'reviews',
            'connect_google_for_prepared_post' => 'locations',
            'connect_google_for_content' => 'suggestions',
            'review_prepared_post' => 'google_posts',
            'content_opportunity' => 'suggestions',
            'profile_foundational_gap' => 'profile_health',
            'visibility_opportunity' => 'local_visibility',
            'recurring_issue', 'review_growth_approval' => 'growth_and_issues',
            default => null,
        };

        if ($link === null) {
            return null;
        }

        $tone = match ($actionType) {
            'review_human_decision' => 'danger',
            'recurring_issue' => 'warning',
            'connect_google_for_prepared_post', 'connect_google_for_content', 'profile_foundational_gap' => 'warning',
            default => 'info',
        };

        return [
            'title' => $title,
            'text' => $text,
            'link' => $link,
            'tone' => $tone,
            'why_now' => $whyNow,
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, array{location_id: int}>|Collection<int, Collection<int, mixed>>  $rows
     */
    private function locationWithMost(Collection $locations, Collection $rows): ?Location
    {
        if ($rows->isEmpty() || $locations->isEmpty()) {
            return null;
        }

        $counts = $rows->groupBy('location_id')->map->count();
        $topId = (int) $counts->sortDesc()->keys()->first();

        return $locations->firstWhere('id', $topId);
    }

    /**
     * Location holding the most distinct reviews from a set of review ids.
     *
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, int>  $reviewIds
     */
    private function locationWithMostIds(Collection $locations, Collection $reviewIds): ?Location
    {
        if ($reviewIds->isEmpty() || $locations->isEmpty()) {
            return null;
        }

        $counts = Review::query()
            ->where('tenant_id', $locations->first()->tenant_id)
            ->whereIn('location_id', $locations->pluck('id'))
            ->whereIn('id', $reviewIds)
            ->selectRaw('location_id, count(*) as total')
            ->groupBy('location_id')
            ->pluck('total', 'location_id')
            ->map(fn (mixed $count): int => (int) $count);

        if ($counts->isEmpty()) {
            return null;
        }

        $topId = (int) $counts->sortDesc()->keys()->first();

        return $locations->firstWhere('id', $topId);
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function contentGapLocation(Collection $locations): ?Location
    {
        if ($locations->isEmpty()) {
            return null;
        }

        $tenant = Tenant::query()->find($locations->first()->tenant_id);

        if ($tenant === null) {
            return null;
        }

        $rows = $this->contentDecision->decisionsForLocations(
            $tenant,
            $locations->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        );

        $first = $rows->first(fn (array $row): bool => $row['decision']['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES);

        return $first === null ? null : ($first['location'] ?? null);
    }

    /**
     * Whether the first content gap location can be prepared locally but
     * cannot be published yet because Google is not connected.
     *
     * @param  Collection<int, Location>  $locations
     */
    private function contentConnectionRequired(Collection $locations): bool
    {
        if ($locations->isEmpty()) {
            return false;
        }

        $tenant = Tenant::query()->find($locations->first()->tenant_id);

        if ($tenant === null) {
            return false;
        }

        $rows = $this->contentDecision->decisionsForLocations(
            $tenant,
            $locations->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        );

        $gapNeedsConnection = $rows->contains(
            fn (array $row): bool => $row['decision']['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES
                && $row['decision']['can_prepare_post'] === true
                && $row['decision']['can_publish_now'] === false,
        );

        if ($gapNeedsConnection) {
            return true;
        }

        $preparedLocationIds = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locations->pluck('id'))
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
            ])
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->pluck('location_id');

        foreach ($preparedLocationIds as $locationId) {
            $location = $locations->firstWhere('id', (int) $locationId);
            if ($location !== null && ! $this->contentDecision->hasVerifiedDestinationFor($location)) {
                return true;
            }
        }

        return false;
    }
}
