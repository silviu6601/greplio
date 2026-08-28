<?php

namespace App\Services\Greplio;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Database\Eloquent\Builder;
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
     * (missing core fields, stale posting cadence, low completeness).
     * Photo/logo/count signals are treated as growth opportunities, not as
     * a "location needs attention" state.
     */
    private const SIGNIFICANT_PROFILE_CODES = [
        'missing-website',
        'missing-phone',
        'missing-hours',
        'missing-address',
        'no_recent_google_post',
        'profile_completeness',
    ];

    private const REPORTABLE_STATUSES = [
        ReviewReportabilityStatus::LIKELY_REPORTABLE,
        ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
    ];

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly GoogleProfileHealthService $profileHealth,
        private readonly LocationSeoSuggestionQueueService $suggestionQueue,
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

        $openRiskAlerts = $this->openRiskAlerts($tenant, $locationIds);
        $criticalAlerts = $this->openCriticalAlerts($tenant, $locationIds);
        $unanswered = $this->unansweredReviews($tenant, $locationIds);
        $pendingDrafts = $this->pendingReplyDrafts($tenant, $locationIds);
        $readyPosts = $this->readyGooglePosts($tenant, $locationIds);

        $metrics = $this->metrics($tenant, $user, $locationIds);
        $metrics['locations_total'] = $locations->count();
        $metrics['profile_health_issues'] = $healthIssues->count();
        $metrics['profile_health_locations'] = $issuesByLocation->count();
        $metrics['profile_health_significant_locations'] = $significantIssuesByLocation->count();

        $healthyLocationIds = $this->healthyLocationIds(
            $locations,
            $snapshots,
            $openRiskAlerts,
            $criticalAlerts,
            $significantIssuesByLocation,
        );
        $metrics['locations_healthy'] = count($healthyLocationIds);
        $metrics['locations_needing_attention'] = $locations->count() - count($healthyLocationIds);

        $topRiskLocation = $this->locationWithMost($locations, $openRiskAlerts->filter(fn (array $alert): bool => in_array($alert['severity'], ['high', 'critical'], true)));
        $topUnansweredLocation = $this->locationWithMost($locations, $unanswered);
        $topSignificantIssueLocation = $this->locationWithMost($locations, $significantIssues);
        $stalePostLocation = $this->stalePostLocation($locations);
        $topRiskHighCriticalCount = $openRiskAlerts
            ->filter(fn (array $alert): bool => in_array($alert['severity'], ['high', 'critical'], true))
            ->where('location_id', $topRiskLocation?->id)
            ->count();

        $status = $this->overallStatus($metrics);

        return [
            'status' => $status,
            'summary_line' => $this->summaryLine($locations->count(), count($healthyLocationIds), $status),
            'found' => $this->foundItems(
                $metrics,
                $topRiskLocation,
                $topRiskHighCriticalCount,
                $stalePostLocation,
                $topUnansweredLocation,
                $topSignificantIssueLocation,
            ),
            'handled' => $this->handledItems($metrics),
            'needs_you' => $this->needsYouItems(
                $metrics,
                $topRiskLocation,
                $topSignificantIssueLocation,
            ),
            'next_opportunity' => $this->nextOpportunity($metrics, $stalePostLocation, $topUnansweredLocation),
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
            'locations' => [],
            'metrics' => $this->emptyMetrics(),
            'empty' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, int>
     */
    private function metrics(Tenant $tenant, User $user, array $locationIds): array
    {
        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);

        $openRiskAlerts = $this->openRiskAlerts($tenant, $locationIds);
        $openRiskHighCritical = $openRiskAlerts
            ->filter(fn (array $alert): bool => in_array($alert['severity'], ['high', 'critical'], true))
            ->count();

        return [
            'reviews_monitored_7d' => (clone $reviews)->where('created_at', '>=', now()->subDays(7))->count(),
            'reviews_analyzed' => ReviewAnalysisResult::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->distinct('review_id')
                ->count('review_id'),
            'reviews_last_7d' => (clone $reviews)->where('created_at', '>=', now()->subDays(7))->count(),
            'reviews_need_action' => $this->reviewsNeedActionCount($tenant, $locationIds),
            'risky_reviews_open' => $openRiskAlerts->count(),
            'risky_reviews_open_high_critical' => $openRiskHighCritical,
            'risky_reviews_detected_30d' => ReviewRiskAlert::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->where('created_at', '>=', now()->subDays(30))
                ->count(),
            'reportability_needs_review' => ReviewReportabilityAnalysis::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', self::REPORTABLE_STATUSES)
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
     * @return array<string, int>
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
            'risky_reviews_open' => 0,
            'risky_reviews_open_high_critical' => 0,
            'risky_reviews_detected_30d' => 0,
            'reportability_needs_review' => 0,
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
     * @return Collection<int, array{location_id: int, severity: string}>
     */
    private function openRiskAlerts(Tenant $tenant, array $locationIds): Collection
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->get(['id', 'location_id', 'severity'])
            ->map(fn (ReviewRiskAlert $alert): array => [
                'location_id' => (int) $alert->location_id,
                'severity' => (string) $alert->severity,
            ]);
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location_id: int}>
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
     * @return Collection<int, array{location_id: int}>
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

    /**
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{location_id: int}>
     */
    private function readyGooglePosts(Tenant $tenant, array $locationIds): Collection
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('publish_status', 'ready')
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
     * @param  Collection<int, array{location_id: int, severity: string}>  $openRiskAlerts
     * @param  Collection<int, array{location_id: int}>  $criticalAlerts
     * @param  Collection<int, Collection<int, array{code: string}>>  $significantIssues
     * @return array<int, int>
     */
    private function healthyLocationIds(
        Collection $locations,
        Collection $snapshots,
        Collection $openRiskAlerts,
        Collection $criticalAlerts,
        Collection $significantIssues,
    ): array {
        $openRiskByLocation = $openRiskAlerts
            ->filter(fn (array $alert): bool => in_array($alert['severity'], ['high', 'critical'], true))
            ->groupBy('location_id');

        return $locations
            ->filter(function (Location $location) use ($snapshots, $openRiskByLocation, $criticalAlerts, $significantIssues): bool {
                $snapshot = $snapshots->get($location->id);

                if ($snapshot === null) {
                    return false;
                }

                if ($snapshot->synced_at !== null && $snapshot->synced_at->lt(now()->subDays(7))) {
                    return false;
                }

                if (($openRiskByLocation[$location->id] ?? collect())->isNotEmpty()) {
                    return false;
                }

                if ($criticalAlerts->where('location_id', $location->id)->isNotEmpty()) {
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
        if ($metrics['risky_reviews_open_high_critical'] > 0 || $metrics['critical_alerts'] > 0) {
            return self::STATUS_ACTION_REQUIRED;
        }

        if ($metrics['reviews_need_action'] > 0
            || $metrics['reportability_needs_review'] > 0
            || $metrics['replies_ready_for_review'] > 0
            || $metrics['profile_health_significant_locations'] > 0
            || $metrics['open_high_priority_tasks'] > 0) {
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
        ?Location $topRiskLocation,
        int $topRiskHighCriticalCount,
        ?Location $stalePostLocation,
        ?Location $topUnansweredLocation,
        ?Location $topSignificantIssueLocation,
    ): array {
        $items = [];

        if ($topRiskHighCriticalCount > 0 && $topRiskLocation !== null) {
            $items[] = [
                'key' => 'risky_reviews',
                'text' => __(':name has :count risky reviews needing attention.', [
                    'name' => $topRiskLocation->name,
                    'count' => $topRiskHighCriticalCount,
                ]),
                'tone' => 'danger',
            ];
        }

        if ($stalePostLocation !== null) {
            $items[] = [
                'key' => 'stale_post',
                'text' => __(':name has no recent Google post.', ['name' => $stalePostLocation->name]),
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

        if (count($items) < 3 && $topUnansweredLocation !== null && $metrics['reviews_need_action'] > 0) {
            $items[] = [
                'key' => 'unanswered_reviews',
                'text' => __(':name has reviews that still need replies.', ['name' => $topUnansweredLocation->name]),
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
    private function needsYouItems(array $metrics, ?Location $topRiskLocation, ?Location $topSignificantIssueLocation): array
    {
        $items = [];

        if ($metrics['risky_reviews_open_high_critical'] > 0) {
            $items[] = [
                'key' => 'risky_reviews',
                'title' => __('Risky reviews need your attention'),
                'count' => $metrics['risky_reviews_open_high_critical'],
                'detail' => $topRiskLocation !== null
                    ? __('Most affected: :name', ['name' => $topRiskLocation->name])
                    : '',
                'link' => 'risk_alerts',
                'tone' => 'danger',
            ];
        }

        if ($metrics['reportability_needs_review'] > 0) {
            $items[] = [
                'key' => 'reportability',
                'title' => __('Reviews may need a Google policy review'),
                'count' => $metrics['reportability_needs_review'],
                'detail' => __('Greplio found potential policy issues.'),
                'link' => 'reportable',
                'tone' => 'warning',
            ];
        }

        if ($metrics['replies_ready_for_review'] > 0) {
            $items[] = [
                'key' => 'replies_ready',
                'title' => __('Replies are ready for your review'),
                'count' => $metrics['replies_ready_for_review'],
                'detail' => __('Prepared replies that have not been published yet.'),
                'link' => 'reviews',
                'tone' => 'warning',
            ];
        }

        if ($metrics['google_posts_draft_ready'] > 0) {
            $items[] = [
                'key' => 'posts_ready',
                'title' => __('Google posts ready to review'),
                'count' => $metrics['google_posts_draft_ready'],
                'detail' => __('Approval required before anything is published.'),
                'link' => 'google_posts',
                'tone' => 'warning',
            ];
        }

        if ($metrics['profile_health_significant_locations'] > 0) {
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

        if (count($items) < self::MAX_NEEDS_YOU_ITEMS && $metrics['open_high_priority_tasks'] > 0) {
            $items[] = [
                'key' => 'staff_tasks',
                'title' => __('High-priority staff tasks are open'),
                'count' => $metrics['open_high_priority_tasks'],
                'detail' => __('Operational follow-ups assigned to your team.'),
                'link' => 'staff_tasks',
                'tone' => 'warning',
            ];
        }

        return array_slice($items, 0, self::MAX_NEEDS_YOU_ITEMS);
    }

    /**
     * @param  array<string, int>  $metrics
     * @return array{title: string, text: string, link: string, tone: string}|null
     */
    private function nextOpportunity(array $metrics, ?Location $stalePostLocation, ?Location $topUnansweredLocation): ?array
    {
        if ($stalePostLocation !== null) {
            return [
                'title' => __('Publish a fresh Google update'),
                'text' => $metrics['content_suggestions_ready_now'] > 0
                    ? __(':name has no recent Google post. A content idea is available.', ['name' => $stalePostLocation->name])
                    : __(':name has no recent Google post.', ['name' => $stalePostLocation->name]),
                'link' => $metrics['content_suggestions_ready_now'] > 0 ? 'suggestions' : 'google_posts',
                'tone' => 'info',
            ];
        }

        if ($topUnansweredLocation !== null && $metrics['reviews_need_action'] > 0) {
            return [
                'title' => __('Answer more reviews'),
                'text' => __(':name has reviews that still need replies.', ['name' => $topUnansweredLocation->name]),
                'link' => 'reviews',
                'tone' => 'info',
            ];
        }

        if ($metrics['google_posts_draft_ready'] > 0) {
            return [
                'title' => __('Publish a prepared Google post'),
                'text' => __('A Google post is ready for your review.'),
                'link' => 'google_posts',
                'tone' => 'info',
            ];
        }

        return null;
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
     * @param  Collection<int, Location>  $locations
     */
    private function stalePostLocation(Collection $locations): ?Location
    {
        $candidates = $locations->map(function (Location $location): array {
            $snapshot = LocationSeoSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first(['id', 'location_id', 'latest_post_at', 'posts_count']);

            if ($snapshot === null) {
                return ['location_id' => $location->id, 'days' => null];
            }

            $days = $snapshot->effectiveDaysSinceLatestPost();

            if ($days !== null && $days >= 45) {
                return ['location_id' => $location->id, 'days' => $days];
            }

            return ['location_id' => $location->id, 'days' => null];
        })->filter(fn (array $row): bool => $row['days'] !== null);

        $top = $candidates->sortByDesc('days')->first();

        if ($top === null) {
            return null;
        }

        return $locations->firstWhere('id', $top['location_id']);
    }
}
