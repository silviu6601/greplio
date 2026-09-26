<?php

namespace App\Services\Greplio\Manager;

use App\Constants\ManagerAttentionState;
use App\Constants\ManagerComponentKey;
use App\Constants\ReviewReplyDraftStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\CustomerIssueAnalysis;
use App\Models\GoogleContentManagerWorkItem;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewGrowthAnalysis;
use App\Models\ReviewTraining;
use App\Models\WeeklyReport;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPoolService;
use App\Services\Greplio\CustomerIssues\CustomerIssueMaterializer;
use App\Services\Greplio\GoogleContentManagerAutomationGate;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use App\Services\Greplio\ReviewGrowth\ReviewTrainingService;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Step 42 — the component contract registry.
 *
 * Every entry names the specialist manager that owns the domain truth, the
 * trigger that already exists in the product, and whether Step 42 is allowed to
 * do anything more than consume that manager's persisted result. Components
 * whose cadence is already registered in `routes/console.php` are
 * consume-only, so Step 42 adds no duplicate schedule and no duplicate manager
 * logic.
 */
class GreplioManagerComponentCatalog
{
    private const MAX_REPLY_DRAFTS = 20;

    private const MAX_TRAINING_PER_RUN = 5;

    public function __construct(
        private readonly ReviewReplyDraftService $replyDrafts,
        private readonly CustomerIssueMaterializer $customerIssues,
        private readonly ReportableReviewCaseService $reportableReviews,
        private readonly ReviewTrainingService $reviewTraining,
        private readonly ContentOpportunityPoolService $contentPool,
        private readonly GoogleContentManagerAutomationGate $postAutomation,
    ) {}

    /**
     * @return array<string, ManagerComponentDefinition>
     */
    public function components(): array
    {
        $components = [
            $this->reviews(),
            $this->reviewReplies(),
            $this->customerIssues(),
            $this->reportableReviews(),
            $this->reviewGrowth(),
            $this->reviewTraining(),
            $this->profileHealth(),
            $this->localSeoHealth(),
            $this->localVisibility(),
            $this->contentIdeas(),
            $this->googlePosts(),
            $this->reports(),
        ];

        $keyed = [];
        foreach ($components as $component) {
            $keyed[$component->key] = $component;
        }

        return $keyed;
    }

    private function reviews(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::REVIEWS,
            owner: 'Reviews',
            existingTrigger: 'greplio:monitor-daily + provider sync pingback + portfolio ingest_sync',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $newReviews = $context->newReviewCount();
                $identityCount = $context->locations
                    ->filter(fn (Location $location): bool => $this->hasGoogleIdentity($location))
                    ->count();

                if ($newReviews > 0) {
                    return ManagerDueDecision::due(
                        'new_review_evidence:'.$newReviews,
                        wouldPrepare: [__('Review newly persisted review evidence')],
                    );
                }

                if ($identityCount === 0) {
                    return ManagerDueDecision::skip('no_monitored_location');
                }

                return ManagerDueDecision::skip('no_new_review_evidence');
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $since = $context->lastSuccessfulAt(ManagerComponentKey::REVIEWS);
                $analysed = Review::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('created_at', '>', $since)
                    ->count();

                $workLog = [];
                if ($analysed > 0) {
                    $workLog[] = $this->workLog(
                        'reviews_analysed',
                        __('Analyzed :count new reviews', ['count' => $analysed]),
                        $context,
                        'reviews:'.$since->toIso8601String(),
                    );
                }

                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:monitor-daily',
                    $context->ownerState('Reviews') ?? ManagerAttentionState::MONITORING,
                    $workLog,
                );
            },
        );
    }

    private function reviewReplies(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::REVIEW_REPLIES,
            owner: 'Reviews',
            existingTrigger: 'sync-time draft creation + Reviews UI queue (gap-fill only)',
            existingScheduleOwns: false,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $pending = $this->unpreparedReplyQuery($context)->count();

                if ($pending === 0) {
                    return ManagerDueDecision::skip('no_unprepared_review_replies');
                }

                return ManagerDueDecision::due(
                    'reviews_without_prepared_reply:'.$pending,
                    wouldUseAi: true,
                    wouldPrepare: [
                        __('Prepare up to :count review reply drafts', [
                            'count' => min($pending, self::MAX_REPLY_DRAFTS),
                        ]),
                    ],
                );
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $reviews = $this->unpreparedReplyQuery($context)
                    ->orderBy('id')
                    ->limit(self::MAX_REPLY_DRAFTS)
                    ->get();

                $queued = 0;
                $workLog = [];
                foreach ($reviews as $review) {
                    if ($this->replyDrafts->queueDraftForReview($review, 'autonomous_manager')) {
                        $queued++;
                    }
                }

                if ($queued > 0) {
                    $workLog[] = $this->workLog(
                        'reply_drafts_prepared',
                        __('Prepared :count review reply drafts', ['count' => $queued]),
                        $context,
                        'reply-drafts:'.$context->now->toDateString(),
                    );
                }

                return ManagerComponentOutcome::completed(
                    dueReason: 'reviews_without_prepared_reply',
                    workItemsCreated: $queued,
                    aiCalls: $queued,
                    humanAttentionState: $context->ownerState('Reviews') ?? ($queued > 0 ? ManagerAttentionState::READY_FOR_YOU : ManagerAttentionState::MONITORING),
                    prepared: $queued > 0 ? [__(':count review reply drafts', ['count' => $queued])] : [],
                    workLog: $workLog,
                );
            },
        );
    }

    private function customerIssues(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::CUSTOMER_ISSUES,
            owner: 'Customer Issues',
            existingTrigger: 'AnalyzeCustomerIssueJob on sync + Customer Issues UI',
            existingScheduleOwns: false,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $since = $context->lastSuccessfulAt(ManagerComponentKey::CUSTOMER_ISSUES);
                $newAnalyses = CustomerIssueAnalysis::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('created_at', '>', $since)
                    ->count();

                if ($newAnalyses === 0) {
                    return ManagerDueDecision::skip('no_new_customer_issue_evidence');
                }

                return ManagerDueDecision::due(
                    'new_customer_issue_evidence:'.$newAnalyses,
                    wouldPrepare: [__('Group new customer-problem evidence into recurring issues')],
                );
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $result = $this->customerIssues->materializeTenant((int) $context->tenant->id);
                $created = (int) ($result['created'] ?? 0);
                $updated = (int) ($result['updated'] ?? 0);
                $workItems = $created + $updated;

                $workLog = [];
                if ($workItems > 0) {
                    $workLog[] = $this->workLog(
                        'customer_issues_updated',
                        trans_choice('Updated :count recurring customer problem|Updated :count recurring customer problems', $workItems, ['count' => $workItems]),
                        $context,
                        'customer-issues:'.$context->now->toDateString(),
                    );
                }

                return ManagerComponentOutcome::completed(
                    dueReason: 'new_customer_issue_evidence',
                    workItemsCreated: $workItems,
                    humanAttentionState: $context->ownerState('Customer Issues') ?? ManagerAttentionState::MONITORING,
                    workLog: $workLog,
                );
            },
        );
    }

    private function reportableReviews(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::REPORTABLE_REVIEWS,
            owner: 'Reportable Reviews',
            existingTrigger: 'sync-time reportability analysis + materialization',
            existingScheduleOwns: false,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $since = $context->lastSuccessfulAt(ManagerComponentKey::REPORTABLE_REVIEWS);
                $ready = ReportabilityIntelligenceAnalysis::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('contract_valid', true)
                    ->where('updated_at', '>', $since)
                    ->count();

                if ($ready === 0) {
                    return ManagerDueDecision::skip('no_new_reportability_evidence');
                }

                return ManagerDueDecision::due(
                    'new_reportability_evidence:'.$ready,
                    wouldPrepare: [__('Evaluate possible review-report candidates')],
                );
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $result = $this->reportableReviews->materializeTenant((int) $context->tenant->id);
                $workItems = (int) ($result['created'] ?? 0) + (int) ($result['updated'] ?? 0);
                $cases = $context->ownerCount('Reportable Reviews', ManagerAttentionState::NEEDS_YOU);

                $workLog = [];
                if ($cases > 0) {
                    $workLog[] = $this->workLog(
                        'possible_reportable_review',
                        trans_choice('Found :count possible reportable review|Found :count possible reportable reviews', $cases, ['count' => $cases]),
                        $context,
                        'reportable-reviews:'.$context->now->toDateString(),
                        humanAttention: true,
                    );
                }

                return ManagerComponentOutcome::completed(
                    dueReason: 'new_reportability_evidence',
                    workItemsCreated: $workItems,
                    humanAttentionState: $context->ownerState('Reportable Reviews') ?? ManagerAttentionState::MONITORING,
                    workLog: $workLog,
                );
            },
        );
    }

    private function reviewGrowth(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::REVIEW_GROWTH,
            owner: 'Review Growth',
            existingTrigger: 'greplio:review-growth-and-issues:refresh (gated) + portfolio decide_review_growth',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                if (! (bool) config('services.greplio.review_growth.enabled', false)) {
                    return ManagerDueDecision::skip('feature_gate_disabled');
                }

                $since = $context->lastSuccessfulAt(ManagerComponentKey::REVIEW_GROWTH, 30);
                $opportunities = ReviewGrowthAnalysis::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('updated_at', '>', $since)
                    ->count();

                if ($opportunities === 0) {
                    return ManagerDueDecision::skip('no_new_review_growth_evidence');
                }

                return ManagerDueDecision::due('new_review_growth_evidence:'.$opportunities);
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $windowStart = $context->windowStart(30);
                $opportunities = ReviewGrowthAnalysis::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('updated_at', '>', $windowStart)
                    ->count();

                $workLog = $opportunities > 0
                    ? [$this->workLog(
                        'review_growth_reviewed',
                        trans_choice('Reviewed :count review-growth opportunity|Reviewed :count review-growth opportunities', $opportunities, ['count' => $opportunities]),
                        $context,
                        'review-growth:'.$windowStart->toDateString(),
                    )]
                    : [];

                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:review-growth-and-issues:refresh',
                    $context->ownerState('Review Growth') ?? ManagerAttentionState::MONITORING,
                    $workLog,
                );
            },
        );
    }

    private function reviewTraining(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::REVIEW_TRAINING,
            owner: 'Review Training',
            existingTrigger: 'none (Review Training UI only) — Step 42 owns the offline refresh',
            existingScheduleOwns: false,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $stale = $this->staleTrainingLocationIds($context);

                if ($stale === []) {
                    return ManagerDueDecision::skip('review_training_fresh');
                }

                return ManagerDueDecision::due(
                    'review_training_stale:'.count($stale),
                    wouldUseAi: true,
                    wouldPrepare: [
                        __('Refresh review training for up to :count location(s)', [
                            'count' => min(count($stale), self::MAX_TRAINING_PER_RUN),
                        ]),
                    ],
                );
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $stale = array_slice($this->staleTrainingLocationIds($context), 0, self::MAX_TRAINING_PER_RUN);
                $generated = 0;
                $failed = 0;
                $workLog = [];

                foreach ($stale as $locationId) {
                    $location = $context->locations->firstWhere('id', $locationId);
                    if (! $location instanceof Location) {
                        continue;
                    }

                    $training = $this->reviewTraining->generate($location);
                    if ($training->compliance_status === 'failed') {
                        $failed++;

                        continue;
                    }

                    $generated++;
                    $workLog[] = $this->workLog(
                        'review_training_refreshed',
                        __('Refreshed review training for :location', ['location' => $location->name]),
                        $context,
                        'review-training:'.$location->id,
                        locationId: (int) $location->id,
                    );
                }

                if ($failed > 0 && $generated === 0) {
                    return ManagerComponentOutcome::warning(
                        'review_training_unavailable',
                        'review_training_stale',
                    );
                }

                return ManagerComponentOutcome::completed(
                    dueReason: 'review_training_stale',
                    workItemsCreated: $generated,
                    aiCalls: $generated,
                    humanAttentionState: ManagerAttentionState::MONITORING,
                    prepared: $generated > 0 ? [__(':count review training module(s) refreshed', ['count' => $generated])] : [],
                    workLog: $workLog,
                );
            },
        );
    }

    private function profileHealth(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::PROFILE_HEALTH,
            owner: 'Google Profile Health',
            existingTrigger: 'greplio:google-profile-health:queue-stale (daily 04:25)',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $since = $context->lastSuccessfulAt(ManagerComponentKey::PROFILE_HEALTH);
                $snapshots = BusinessProfileSnapshot::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('created_at', '>', $since)
                    ->count();
                $openIssues = GoogleProfileHealthIssue::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->whereNull('verified_fixed_at')
                    ->count();

                if ($snapshots === 0 && $openIssues === 0) {
                    return ManagerDueDecision::skip('profile_facts_current');
                }

                return ManagerDueDecision::due('profile_health_evidence:'.$snapshots.'/'.$openIssues);
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $locations = $context->locations->count();
                $openIssues = GoogleProfileHealthIssue::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->whereNull('verified_fixed_at')
                    ->count();

                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:google-profile-health:queue-stale',
                    $context->ownerState('Google Profile Health') ?? ManagerAttentionState::MONITORING,
                    [$this->workLog(
                        'profile_health_checked',
                        trans_choice('Checked profile health across :count location|Checked profile health across :count locations', max(1, $locations), ['count' => $locations]),
                        $context,
                        'profile-health:'.$context->now->toDateString(),
                    ), ...($openIssues > 0 ? [$this->workLog(
                        'profile_health_open_issues',
                        trans_choice('Found :count open Google profile problem|Found :count open Google profile problems', $openIssues, ['count' => $openIssues]),
                        $context,
                        'profile-issues:'.$context->now->toDateString(),
                        humanAttention: $context->ownerState('Google Profile Health') === ManagerAttentionState::NEEDS_YOU,
                    )] : [])],
                );
            },
        );
    }

    private function localSeoHealth(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::LOCAL_SEO_HEALTH,
            owner: 'Local SEO Health',
            existingTrigger: 'greplio:sync-location-seo-data + suggestions (daily 03:00)',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $since = $context->lastSuccessfulAt(ManagerComponentKey::LOCAL_SEO_HEALTH);
                $suggestions = LocationSeoSuggestion::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('updated_at', '>', $since)
                    ->count();

                if ($suggestions === 0) {
                    return ManagerDueDecision::skip('local_seo_fresh');
                }

                return ManagerDueDecision::due('local_seo_evidence:'.$suggestions);
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:sync-location-seo-data',
                    $context->ownerState('Local SEO Health') ?? ManagerAttentionState::MONITORING,
                    [$this->workLog(
                        'local_seo_checked',
                        trans_choice('Checked local SEO health across :count location|Checked local SEO health across :count locations', max(1, $context->locations->count()), ['count' => $context->locations->count()]),
                        $context,
                        'local-seo:'.$context->now->toDateString(),
                    )],
                );
            },
        );
    }

    private function localVisibility(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::LOCAL_VISIBILITY,
            owner: 'Local Visibility',
            existingTrigger: 'greplio:local-visibility:weekly (gated)',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                if (! (bool) config('services.greplio.local_visibility.enabled', false)) {
                    return ManagerDueDecision::skip('feature_gate_disabled');
                }

                $latest = LocalVisibilityManagerAnalysis::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->latest('created_at')
                    ->value('created_at');

                if ($latest !== null && Carbon::parse((string) $latest)->gt($context->now->copy()->subDays(7))) {
                    return ManagerDueDecision::skip('local_visibility_inside_freshness_window');
                }

                return ManagerDueDecision::due('local_visibility_measurement_stale', wouldUseProvider: true);
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:local-visibility:weekly',
                    $context->ownerState('Local Visibility') ?? ManagerAttentionState::MONITORING,
                    [$this->workLog(
                        'local_visibility_checked',
                        trans_choice('Checked local visibility for :count location|Checked local visibility for :count locations', max(1, $context->locations->count()), ['count' => $context->locations->count()]),
                        $context,
                        'local-visibility:'.$context->now->toDateString(),
                    )],
                );
            },
        );
    }

    private function contentIdeas(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::CONTENT_IDEAS,
            owner: 'Content Ideas',
            existingTrigger: 'greplio:content-ideas:queue-stale (daily 04:15)',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $stale = $this->contentPool->staleLocationIds($context->tenant);

                if ($stale === []) {
                    return ManagerDueDecision::skip('content_source_unchanged');
                }

                return ManagerDueDecision::due('content_context_changed:'.count($stale));
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $windowStart = $context->windowStart(7);
                $ideas = ContentIdea::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('created_at', '>', $windowStart)
                    ->count();

                $workLog = [$this->workLog(
                    'content_ideas_checked',
                    __('Checked content opportunities for :count location(s)', ['count' => $context->locations->count()]),
                    $context,
                    'content-ideas:'.$context->now->toDateString(),
                )];

                if ($ideas > 0) {
                    $workLog[] = $this->workLog(
                        'content_ideas_prepared',
                        __('Prepared :count content opportunities', ['count' => $ideas]),
                        $context,
                        'content-ideas-prepared:'.$windowStart->toDateString(),
                    );
                }

                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:content-ideas:queue-stale',
                    $context->ownerState('Content Ideas') ?? ManagerAttentionState::MONITORING,
                    $workLog,
                );
            },
        );
    }

    private function googlePosts(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::GOOGLE_POSTS,
            owner: 'Google Posts',
            existingTrigger: 'greplio:content-manager:automate (gated)',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                if (! $this->postAutomation->isEnabledForTenant($context->tenant)) {
                    return ManagerDueDecision::skip('feature_gate_disabled');
                }

                $since = $context->lastSuccessfulAt(ManagerComponentKey::GOOGLE_POSTS);
                $work = GoogleContentManagerWorkItem::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->where('updated_at', '>', $since)
                    ->count();

                if ($work === 0) {
                    return ManagerDueDecision::skip('no_post_work_due');
                }

                return ManagerDueDecision::due('post_work_due:'.$work);
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                $windowStart = $context->windowStart(7);
                $drafts = GoogleContentManagerWorkItem::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->whereNotNull('post_id')
                    ->where('created_at', '>', $windowStart)
                    ->count();

                $workLog = [$this->workLog(
                    'google_posts_checked',
                    __('Checked Google Posts preparation'),
                    $context,
                    'google-posts:'.$context->now->toDateString(),
                )];

                if ($drafts > 0) {
                    $workLog[] = $this->workLog(
                        'google_post_drafts_prepared',
                        __('Prepared :count Google Post drafts', ['count' => $drafts]),
                        $context,
                        'google-posts-prepared:'.$windowStart->toDateString(),
                    );
                }

                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:content-manager:automate',
                    $context->ownerState('Google Posts') ?? ManagerAttentionState::MONITORING,
                    $workLog,
                );
            },
        );
    }

    private function reports(): ManagerComponentDefinition
    {
        return new ManagerComponentDefinition(
            key: ManagerComponentKey::REPORTS,
            owner: 'Reports',
            existingTrigger: 'greplio:send-weekly-reports + greplio:customer-success:run',
            existingScheduleOwns: true,
            due: function (ManagerRunContext $context): ManagerDueDecision {
                $latest = WeeklyReport::query()
                    ->where('tenant_id', $context->tenant->id)
                    ->latest('generated_at')
                    ->value('generated_at');

                if ($latest === null) {
                    return ManagerDueDecision::skip('no_report_period_evidence');
                }

                $age = $context->now->diffInDays(Carbon::parse((string) $latest));

                return $age >= 7
                    ? ManagerDueDecision::due('report_period_due')
                    : ManagerDueDecision::skip('report_period_current');
            },
            run: function (ManagerRunContext $context): ManagerComponentOutcome {
                return ManagerComponentOutcome::skipped(
                    'existing_schedule_owns:greplio:send-weekly-reports',
                    $context->ownerState('Reports') ?? ManagerAttentionState::MONITORING,
                    [$this->workLog(
                        'reports_checked',
                        __('Checked reports and period summaries'),
                        $context,
                        'reports:'.$context->now->toDateString(),
                    )],
                );
            },
        );
    }

    /**
     * Reviews that still need a reply and have no usable prepared draft. This is
     * a gap-fill: the sync path and the Reviews UI already create drafts, so a
     * review only reaches this query when no canonical owner produced one.
     *
     * @return Builder<Review>
     */
    private function unpreparedReplyQuery(ManagerRunContext $context): Builder
    {
        return Review::query()
            ->where('tenant_id', $context->tenant->id)
            ->where('has_owner_answer', false)
            ->whereHas('latestAnalysisResult', fn (Builder $query): Builder => $query->where('reply_needed', true))
            ->whereDoesntHave('replyDrafts', function (Builder $query): void {
                $query->whereIn('status', [
                    ReviewReplyDraftStatus::DRAFT,
                    ReviewReplyDraftStatus::PENDING_REVIEW,
                    ReviewReplyDraftStatus::NEEDS_APPROVAL,
                    ReviewReplyDraftStatus::APPROVED,
                ]);
            });
    }

    /**
     * @return array<int, int>
     */
    private function staleTrainingLocationIds(ManagerRunContext $context): array
    {
        $freshThreshold = $context->now->copy()->subDays(ReviewTrainingService::FRESHNESS_DAYS);
        $rows = ReviewTraining::query()
            ->where('tenant_id', $context->tenant->id)
            ->get()
            ->keyBy('location_id');

        $stale = [];
        foreach ($context->locations as $location) {
            $training = $rows->get((int) $location->id);

            if (! $training instanceof ReviewTraining) {
                $stale[] = (int) $location->id;

                continue;
            }

            if ($training->generated_at === null
                || $training->compliance_status === 'failed'
                || Carbon::parse((string) $training->generated_at)->lt($freshThreshold)) {
                $stale[] = (int) $location->id;
            }
        }

        return $stale;
    }

    private function hasGoogleIdentity(Location $location): bool
    {
        return $location->externalLocationIdentities()
            ->where('provider_slug', 'google')
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function workLog(
        string $activityType,
        string $summary,
        ManagerRunContext $context,
        string $sourceReference,
        bool $humanAttention = false,
        ?int $locationId = null,
    ): array {
        return [
            'activity_type' => $activityType,
            'display_summary' => $summary,
            'source_reference' => $sourceReference,
            'human_attention_required' => $humanAttention,
            'location_id' => $locationId,
            'dedupe_suffix' => $activityType.':'.($locationId ?? 0).':'.$sourceReference,
        ];
    }
}
