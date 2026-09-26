<?php

namespace App\Services\Greplio\Dashboard;

use App\Constants\CustomerIssueStatus;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Constants\LocationSocialDestinationStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Filament\Dashboard\Pages\ContentIdeas;
use App\Filament\Dashboard\Pages\CustomerIssues;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Pages\LocalVisibility;
use App\Filament\Dashboard\Pages\ManagerActivity;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSocialDestination;
use App\Models\ReputationTask;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\ContentIdeas\ContentOpportunityPreparedStateResolver;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use App\Services\Greplio\Manager\GreplioManagerWorkLog;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use App\Services\Greplio\Reports\GreplioExecutiveBusinessReviewService;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthExecutionReadiness;
use App\Services\Greplio\ReviewGrowth\ReviewGrowthManagerService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 36A — the read-only Dashboard orchestration contract.
 *
 * Dashboard consumes persisted state from the existing managers and never
 * decides whether an underlying business condition exists. Each customer item
 * keeps its canonical owner, so the same job can only appear once.
 */
class DashboardOrchestrationService
{
    public const STATE_NEEDS_YOU = 'needs_you';

    public const STATE_READY_FOR_YOU = 'ready_for_you';

    public const STATE_WATCHING = 'watching';

    public const STATE_HANDLED = 'handled';

    public const OWNER_REVIEWS = 'Reviews';

    public const OWNER_CUSTOMER_ISSUES = 'Customer Issues';

    public const OWNER_PROFILE_HEALTH = 'Google Profile Health';

    public const OWNER_GOOGLE_POSTS = 'Google Posts';

    public const OWNER_REVIEW_GROWTH = 'Review Growth';

    public const OWNER_LOCAL_VISIBILITY = 'Local Visibility';

    public const OWNER_REPORTS = 'Reports';

    public const PRIORITY_CORRECTNESS = 1;

    public const PRIORITY_PREPARED = 2;

    public const PRIORITY_CUSTOMER_INPUT = 3;

    public const PRIORITY_WATCHING = 4;

    /**
     * Action type => canonical owner. The first manager listed owns the customer
     * job; every other manager's equivalent signal is collapsed into it.
     *
     * @var array<string, string>
     */
    public const CANONICAL_OWNER = [
        'reply_ready' => self::OWNER_REVIEWS,
        'reply_published' => self::OWNER_REVIEWS,
        'customer_issue' => self::OWNER_CUSTOMER_ISSUES,
        'profile_action' => self::OWNER_PROFILE_HEALTH,
        'profile_prepared' => self::OWNER_PROFILE_HEALTH,
        'google_post_ready' => self::OWNER_GOOGLE_POSTS,
        'review_growth' => self::OWNER_REVIEW_GROWTH,
        'review_campaign_ready' => self::OWNER_REVIEW_GROWTH,
        'local_visibility' => self::OWNER_LOCAL_VISIBILITY,
        'report' => self::OWNER_REPORTS,
        'google_connection' => 'Google connection',
    ];

    public function __construct(
        private readonly ProfileHealthCustomerContract $profileHealth,
        private readonly ReviewGrowthManagerService $reviewGrowth,
        private readonly ContentOpportunityPreparedStateResolver $preparedPosts,
        private readonly GreplioManagerWorkLog $managerWorkLog,
    ) {}

    /**
     * The whole brief. $locationId = null means the portfolio view.
     *
     * @return array<string, mixed>
     */
    public function brief(Tenant $tenant, ?User $user = null, ?int $locationId = null, int $days = 7): array
    {
        $locations = $this->locations($tenant, $locationId);
        $since = now()->subDays(max(1, $days));

        $items = array_merge(
            $this->profileHealthItems($tenant, $user, $locations),
            $this->replyItems($tenant, $locations),
            $this->customerIssueItems($tenant, $locations),
            $this->googlePostItems($tenant, $locations),
            $this->localVisibilityItems($tenant, $locations),
            $this->reviewGrowthItems($locations),
            $this->setupItems($tenant, $locations),
        );

        [$items, $duplicates] = $this->deduplicate($items);

        $needsYou = $this->sorted(array_values(array_filter($items, fn (array $item): bool => $item['customer_state'] === self::STATE_NEEDS_YOU)));
        $readyForYou = $this->sorted(array_values(array_filter($items, fn (array $item): bool => $item['customer_state'] === self::STATE_READY_FOR_YOU)));
        $watching = array_slice($this->sorted(array_values(array_filter($items, fn (array $item): bool => $item['customer_state'] === self::STATE_WATCHING))), 0, 3);

        /*
         * Step 36B.2 — portfolio diversity: the visible head of each list shows
         * different locations before it repeats one, so one busy location cannot
         * fill the card. The full list stays available behind "View all".
         */
        $needsYouPreview = $this->diversified($needsYou, 3);
        $readyPreview = $this->diversified($readyForYou, 3);

        return [
            'header' => [
                'locations' => $this->locations($tenant)->count(),
                'needs_you' => count($needsYou),
                'ready_for_you' => count($readyForYou),
                'watching' => count($watching),
                'scope' => $locationId === null
                    ? __('All locations')
                    : (string) ($locations->first()?->name ?? __('All locations')),
            ],
            'needs_you' => $needsYou,
            'ready_for_you' => $readyForYou,
            'needs_you_preview' => $needsYouPreview,
            'ready_for_you_preview' => $readyPreview,
            'represented_actions' => $this->representedActionKeys(array_merge($needsYou, $readyForYou)),
            'watching' => $watching,
            'handled' => $this->handled($tenant, $locations, $since),
            'manager_activity' => $this->managerActivity($tenant, $since),
            'what_changed' => $this->whatChanged($tenant),
            'latest_report' => $this->latestReport($tenant),
            'duplicates' => $duplicates,
        ];
    }

    /**
     * @return Collection<int, Location>
     */
    public function locations(Tenant $tenant, ?int $locationId = null): Collection
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->when($locationId !== null, fn ($query) => $query->whereKey($locationId))
            ->orderBy('name')
            ->get();
    }

    /**
     * Google Profile Health keeps owning profile truth; Dashboard reuses the
     * frozen customer contract instead of re-deriving anything.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function profileHealthItems(Tenant $tenant, ?User $user, Collection $locations): array
    {
        $items = [];

        foreach ($locations as $location) {
            $detail = $this->profileHealth->detail($location);
            $primary = $detail['primary'] ?? null;

            if ($primary === null) {
                continue;
            }

            $state = match ($primary['state']) {
                ProfileHealthCustomerContract::STATE_READY_FOR_YOU => self::STATE_READY_FOR_YOU,
                ProfileHealthCustomerContract::STATE_NEEDS_YOU => self::STATE_NEEDS_YOU,
                default => self::STATE_WATCHING,
            };

            $items[] = $this->item([
                'source_manager' => self::OWNER_PROFILE_HEALTH,
                'source_id' => 'profile-health:'.$location->id,
                'action_type' => $state === self::STATE_READY_FOR_YOU ? 'profile_prepared' : 'profile_action',
                'location' => $location,
                'customer_state' => $state,
                'title' => (string) ($primary['action'] ?? __('Google profile')),
                'reason' => (string) ($primary['why'] ?? ''),
                'cta_label' => (string) ($primary['action_label'] ?? __('View profile')),
                'cta_url' => $this->url(GoogleProfileHealth::class, null, $tenant),
                'prepared_work_exists' => $state === self::STATE_READY_FOR_YOU,
                'priority' => $state === self::STATE_NEEDS_YOU ? self::PRIORITY_CORRECTNESS : self::PRIORITY_PREPARED,
                'last_verified' => $detail['last_checked'] ?? null,
            ]);
        }

        return $items;
    }

    /**
     * Reviews owns reply readiness. One row per location; the individual drafts
     * stay inside the Reviews manager.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function replyItems(Tenant $tenant, Collection $locations): array
    {
        $items = [];

        foreach ($locations as $location) {
            $drafts = ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->whereIn('status', [ReviewReplyDraftStatus::NEEDS_APPROVAL, ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::DRAFT]);

            $draftCount = (int) $drafts->count();

            if ($draftCount === 0) {
                continue;
            }

            $lastUpdated = $drafts->max('updated_at');

            $items[] = $this->item([
                'source_manager' => self::OWNER_REVIEWS,
                'source_id' => 'review-replies:'.$location->id,
                'action_type' => 'reply_ready',
                'location' => $location,
                'customer_state' => self::STATE_READY_FOR_YOU,
                'title' => trans_choice(':count reply is ready to review|:count replies are ready to review', $draftCount, ['count' => $draftCount]),
                'reason' => __('Greplio drafted these replies. Nothing is published until you approve it.'),
                'cta_label' => __('Review replies'),
                'cta_url' => $this->url(ReviewResource::class, 'index', $tenant),
                'prepared_work_exists' => true,
                'priority' => self::PRIORITY_PREPARED,
                'item_count' => $draftCount,
                'assignee' => $this->replyAssignee($tenant, (int) $location->id),
                'last_verified' => $lastUpdated !== null ? Carbon::parse((string) $lastUpdated)->toIso8601String() : null,
            ]);
        }

        return $items;
    }

    /**
     * Step 38A.1 — the dashboard briefing consumes the canonical grouped
     * business-problem truth instead of raw review-level rows, so a location is
     * only "needs you" while the board actually has a problem that needs
     * attention. Non-problems never reach this list because they never reach the
     * board.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function customerIssueItems(Tenant $tenant, Collection $locations): array
    {
        $problems = collect(app(CustomerIssueProblemBoard::class)->groups($tenant))
            ->whereIn('location_id', $locations->pluck('id')->all())
            ->groupBy('location_id');

        $items = [];

        foreach ($locations as $location) {
            /** @var Collection<int, array<string, mixed>>|null $group */
            $group = $problems->get($location->id);

            if ($group === null || $group->isEmpty()) {
                continue;
            }

            $needsAttention = $group->contains(
                fn (array $problem): bool => $problem['state'] === CustomerIssueStatus::NEEDS_ATTENTION,
            );

            /*
             * The row counts the problems that actually put it in this state, so
             * "3 customer problems" under Watching never silently includes
             * problems that need attention today.
             */
            $relevant = $group
                ->filter(fn (array $problem): bool => $problem['state'] === ($needsAttention ? CustomerIssueStatus::NEEDS_ATTENTION : CustomerIssueStatus::WATCHING))
                ->values();

            if ($relevant->isEmpty()) {
                $relevant = $group->values();
            }

            /** @var array<string, mixed> $first */
            $first = $relevant->sortByDesc('recent_count')->first();

            $items[] = $this->item([
                'source_manager' => self::OWNER_CUSTOMER_ISSUES,
                'source_id' => 'customer-issues:'.$location->id,
                'action_type' => 'customer_issue',
                'location' => $location,
                'customer_state' => $needsAttention ? self::STATE_NEEDS_YOU : self::STATE_WATCHING,
                'title' => $relevant->count() === 1
                    ? (string) $first['problem']
                    : trans_choice(':count customer problem|:count customer problems', $relevant->count(), ['count' => $relevant->count()]),
                'reason' => (string) $first['what_greplio_found'],
                'cta_label' => $needsAttention ? __('Open issue') : __('View monitoring'),
                'cta_url' => CustomerIssues::getUrl([], true, 'dashboard', tenant: $tenant),
                'prepared_work_exists' => false,
                'priority' => $needsAttention ? self::PRIORITY_CORRECTNESS : self::PRIORITY_WATCHING,
                'item_count' => $relevant->count(),
                'last_verified' => $first['last_observed_at'],
            ]);
        }

        return $items;
    }

    /**
     * Google Posts owns prepared posts. Content Ideas only ever feeds it.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function googlePostItems(Tenant $tenant, Collection $locations): array
    {
        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locations->pluck('id'))
            ->whereIn('publish_status', ['ready', 'scheduled'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn (LocationSeoSuggestion $post): bool => $this->preparedPosts->hasUsableCopy($post))
            ->groupBy('location_id');

        $items = [];

        foreach ($locations as $location) {
            $group = $posts->get($location->id);

            if ($group === null || $group->isEmpty()) {
                continue;
            }

            $items[] = $this->item([
                'source_manager' => self::OWNER_GOOGLE_POSTS,
                'source_id' => 'google-post:'.$location->id,
                'action_type' => 'google_post_ready',
                'location' => $location,
                'customer_state' => self::STATE_READY_FOR_YOU,
                'title' => trans_choice(':count Google Post is ready|:count Google Posts are ready', $group->count(), ['count' => $group->count()]),
                'reason' => __('Greplio prepared this content. You decide whether it goes live.'),
                'cta_label' => __('Review post'),
                'cta_url' => $this->url(GooglePostResource::class, 'index', $tenant),
                'prepared_work_exists' => true,
                'priority' => self::PRIORITY_PREPARED,
                'item_count' => $group->count(),
                'last_verified' => null,
            ]);
        }

        return $items;
    }

    /**
     * Local Visibility only contributes when it owns the customer job. Anything
     * another manager owns (profile fixes, review growth) is dropped here.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function localVisibilityItems(Tenant $tenant, Collection $locations): array
    {
        $decisions = LocalVisibilityActionDecision::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locations->pluck('id'))
            ->whereNull('superseded_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('location_id')
            ->map(fn (Collection $rows) => $rows->first());

        $items = [];

        foreach ($locations as $location) {
            /** @var LocalVisibilityActionDecision|null $decision */
            $decision = $decisions->get($location->id);

            if ($decision === null) {
                continue;
            }

            /* Other managers own these jobs; Local Visibility must not duplicate them. */
            if (in_array($decision->decision, [
                GreplioLocalVisibilityDecision::FIX_PROFILE,
                GreplioLocalVisibilityDecision::START_REVIEW_GROWTH,
            ], true)) {
                continue;
            }

            $state = match ($decision->decision) {
                GreplioLocalVisibilityDecision::CUSTOMER_INFO_REQUIRED => self::STATE_NEEDS_YOU,
                GreplioLocalVisibilityDecision::PREPARE_CONTENT => self::STATE_READY_FOR_YOU,
                default => self::STATE_WATCHING,
            };

            $items[] = $this->item([
                'source_manager' => self::OWNER_LOCAL_VISIBILITY,
                'source_id' => 'local-visibility:'.$decision->getKey(),
                'action_type' => 'local_visibility',
                'location' => $location,
                'customer_state' => $state,
                'title' => (string) ($decision->customer_title ?? __('Local visibility')),
                'reason' => (string) ($decision->customer_reason ?? ''),
                'cta_label' => $state === self::STATE_NEEDS_YOU ? __('Open visibility') : __('View monitoring'),
                'cta_url' => $decision->cta_url ?: $this->url(LocalVisibility::class, null, $tenant),
                'prepared_work_exists' => $decision->decision === GreplioLocalVisibilityDecision::PREPARE_CONTENT,
                'priority' => $state === self::STATE_NEEDS_YOU ? self::PRIORITY_CUSTOMER_INPUT : self::PRIORITY_WATCHING,
                'last_verified' => $decision->verified_at !== null ? Carbon::parse((string) $decision->verified_at)->toIso8601String() : null,
            ]);
        }

        return $items;
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function reviewGrowthItems(Collection $locations): array
    {
        $items = [];

        foreach ($locations as $location) {
            $decision = $this->reviewGrowth->currentDecision($location);

            if ($decision === null) {
                continue;
            }

            $execution = (string) ($decision['execution']['state'] ?? '');

            [$state, $title, $reason, $priority] = match ($execution) {
                ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED => [
                    self::STATE_READY_FOR_YOU,
                    __('A review campaign is ready to review'),
                    __('Greplio prepared the campaign. Nothing is sent until you approve it.'),
                    self::PRIORITY_PREPARED,
                ],
                ReviewGrowthExecutionReadiness::NEED_CUSTOMERS => [
                    self::STATE_NEEDS_YOU,
                    __('More customer contacts are needed'),
                    __('Greplio can grow reviews for this location once you add eligible customers.'),
                    self::PRIORITY_CUSTOMER_INPUT,
                ],
                ReviewGrowthExecutionReadiness::SENDER_NEEDS_SETUP => [
                    self::STATE_NEEDS_YOU,
                    __('Review request sending needs setup'),
                    __('Greplio cannot send review requests until the sending identity is configured.'),
                    self::PRIORITY_CUSTOMER_INPUT,
                ],
                ReviewGrowthExecutionReadiness::DESTINATION_NEEDS_SETUP => [
                    self::STATE_NEEDS_YOU,
                    __('Review request destination needs setup'),
                    __('Choose where review requests should be sent before Greplio can run a campaign.'),
                    self::PRIORITY_CUSTOMER_INPUT,
                ],
                default => [self::STATE_WATCHING, __('Review growth monitoring'), (string) ($decision['reason'] ?? ''), self::PRIORITY_WATCHING],
            };

            $items[] = $this->item([
                'source_manager' => self::OWNER_REVIEW_GROWTH,
                'source_id' => 'review-growth:'.$location->id,
                'action_type' => $execution === ReviewGrowthExecutionReadiness::CAMPAIGN_ALREADY_PREPARED
                    ? 'review_campaign_ready'
                    : 'review_growth',
                'location' => $location,
                'customer_state' => $state,
                'title' => $title,
                'reason' => $reason,
                'cta_label' => $state === self::STATE_READY_FOR_YOU ? __('Review campaign') : __('Open review growth'),
                'cta_url' => $this->url(ContentIdeas::class, null, $location->tenant),
                'prepared_work_exists' => $state === self::STATE_READY_FOR_YOU,
                'priority' => $priority,
                'last_verified' => null,
            ]);
        }

        return $items;
    }

    /**
     * Step 36B.1 — a missing owner Google connection is only a customer action
     * when it genuinely blocks prepared work. Public monitoring and owner write
     * access are different truths and are never conflated.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function setupItems(Tenant $tenant, Collection $locations): array
    {
        if ($locations->isEmpty()) {
            return [];
        }

        $locationIds = $locations->pluck('id')->all();

        $connectedIds = LocationSocialDestination::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('provider', 'bundlesocial')
            ->where('status', LocationSocialDestinationStatus::VERIFIED)
            ->pluck('location_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $items = [];

        foreach ($locations as $location) {
            if (in_array((int) $location->id, $connectedIds, true)) {
                continue;
            }

            /* Only surface the blocker when it prevents something the customer wants. */
            $blocked = $this->blockedByOwnerConnection($tenant, (int) $location->id);

            if ($blocked === 0) {
                continue;
            }

            $items[] = $this->item([
                'source_manager' => 'Google connection',
                'source_id' => 'google-connection:'.$location->id,
                'action_type' => 'google_connection',
                'location' => $location,
                'customer_state' => self::STATE_NEEDS_YOU,
                'title' => trans_choice(
                    'Connect Google to publish :count prepared item|Connect Google to publish :count prepared items',
                    $blocked,
                    ['count' => $blocked],
                ),
                'reason' => __('Greplio monitors this profile, but publishing replies or posts needs your Google connection.'),
                'cta_label' => __('Connect Google'),
                'cta_url' => $this->url(LocationResource::class, 'index', $tenant),
                'prepared_work_exists' => true,
                'priority' => self::PRIORITY_PREPARED,
                'item_count' => $blocked,
                'last_verified' => null,
            ]);
        }

        return $items;
    }

    /**
     * Prepared work that cannot go live without the owner Google connection.
     */
    private function blockedByOwnerConnection(Tenant $tenant, int $locationId): int
    {
        $preparedReplies = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->whereIn('status', [ReviewReplyDraftStatus::NEEDS_APPROVAL, ReviewReplyDraftStatus::PENDING_REVIEW])
            ->count();

        $preparedPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->whereIn('publish_status', ['ready', 'scheduled'])
            ->count();

        return (int) $preparedReplies + (int) $preparedPosts;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private function deduplicate(array $items): array
    {
        $ownerFor = [];
        $duplicates = [];

        foreach ($items as $item) {
            $key = $item['location_id'].'|'.($item['action_type'] === 'profile_action' || $item['action_type'] === 'profile_prepared' ? 'profile' : $item['action_type']);
            $ownerFor[$key][] = $item['source_manager'];
        }

        /* A location can only surface one profile item and one growth item. */
        $seen = [];
        $kept = [];

        foreach ($items as $item) {
            $groupKey = $item['location_id'].'|'.match ($item['action_type']) {
                'profile_action', 'profile_prepared' => 'google-profile',
                'local_visibility' => 'local-visibility',
                default => $item['action_type'],
            };

            if (isset($seen[$groupKey])) {
                $duplicates[] = [
                    'location_id' => $item['location_id'],
                    'group' => $groupKey,
                    'dropped_source' => $item['source_manager'],
                    'kept_source' => $seen[$groupKey],
                ];

                continue;
            }

            $seen[$groupKey] = $item['source_manager'];
            $kept[] = $item;
        }

        return [$kept, $duplicates];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function sorted(array $items): array
    {
        usort($items, fn (array $a, array $b): int => [$a['priority_class'], $a['location_name']]
            <=> [$b['priority_class'], $b['location_name']]);

        return $items;
    }

    /**
     * Keep the deterministic order but prefer one row per location in the head.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function diversified(array $items, int $limit): array
    {
        $head = [];
        $seenLocations = [];

        foreach ($items as $item) {
            $locationId = (int) ($item['location_id'] ?? 0);

            if (isset($seenLocations[$locationId])) {
                continue;
            }

            $seenLocations[$locationId] = true;
            $head[] = $item;

            if (count($head) >= $limit) {
                return $head;
            }
        }

        /* Fewer distinct locations than slots: fill from the remaining rows. */
        foreach ($items as $item) {
            if (count($head) >= $limit) {
                break;
            }

            if (! in_array($item, $head, true)) {
                $head[] = $item;
            }
        }

        return $head;
    }

    /**
     * Step 36B.2 — the canonical identity of every customer action already shown
     * above, so Local SEO health never repeats a CTA for the same job.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, string>
     */
    private function representedActionKeys(array $items): array
    {
        return array_values(array_unique(array_map(
            fn (array $item): string => $item['location_id'].'|'.$item['canonical_owner'],
            $items,
        )));
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function handled(Tenant $tenant, Collection $locations, Carbon $since): array
    {
        $locationIds = $locations->pluck('id')->all();
        $report = $this->latestReportModel($tenant);
        $metrics = is_array($report?->metrics) ? $report->metrics : [];
        $prepared = is_array($metrics['prepared'] ?? null) ? $metrics['prepared'] : [];

        $rows = [];

        /* COMPLETED work — published or resolved, as reported by the report itself. */
        $this->pushHandled($rows, $prepared['replies_completed'] ?? null, __('Replies published'), __('Approved replies went live on Google during this period.'));
        $this->pushHandled($rows, $prepared['issues_resolved'] ?? null, __('Customer issues resolved'), __('These issues no longer appear in your active work.'));
        $this->pushHandled($rows, $prepared['tasks_completed'] ?? null, __('Staff assignments completed'), __('Your team closed these assignments.'));
        $this->pushHandled($rows, $prepared['google_posts_published'] ?? null, __('Google Posts published'), __('Published content during this period.'));

        /* PREPARED work — useful work created for the customer, never called completed. */
        $this->pushHandled($rows, $prepared['reply_drafts'] ?? null, __('Replies prepared'), __('Greplio drafted replies for you to review.'));
        $this->pushHandled($rows, $prepared['google_post_drafts'] ?? null, __('Content prepared'), __('Greplio drafted content for you to review.'));

        /* Verified profile corrections are facts, not guesses. */
        $verifiedProfileFixes = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereNotNull('verified_fixed_at')
            ->where('verified_fixed_at', '>=', $since)
            ->count();

        $this->pushHandled($rows, $verifiedProfileFixes, __('Google profile problems verified fixed'), __('Greplio re-read the profile and confirmed the fix.'));

        $rows[] = $this->handledRow(__('Locations monitored'), $locations->count(), __('Greplio checked reviews and profiles for these locations during this period.'));

        return array_slice(array_values(array_filter($rows)), 0, 6);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function pushHandled(array &$rows, mixed $count, string $label, string $reason): void
    {
        if (! is_numeric($count) || (int) $count <= 0) {
            return;
        }

        $rows[] = $this->handledRow($label, (int) $count, $reason);
    }

    /**
     * @return array<string, mixed>
     */
    private function handledRow(string $label, int $count, string $reason): array
    {
        return ['label' => $label, 'count' => $count, 'reason' => $reason];
    }

    /**
     * Step 42 — the factual work log the autonomous manager persisted. Read-only:
     * rendering it never calls AI or a provider.
     *
     * @return array<string, mixed>
     */
    private function managerActivity(Tenant $tenant, Carbon $since): array
    {
        $entries = $this->managerWorkLog->recentForTenant($tenant, $since, null, 40);

        $material = [];
        $routine = [];
        $seen = [];
        foreach ($entries as $entry) {
            $summary = (string) $entry->display_summary;
            if (isset($seen[$summary])) {
                continue;
            }
            $seen[$summary] = true;

            $occurredAt = $entry->occurred_at;
            $locationName = $entry->location?->name;

            $row = [
                'time' => $occurredAt !== null ? Carbon::parse((string) $occurredAt)->toIso8601String() : null,
                'location' => $locationName,
                'manager' => $entry->canonical_manager,
                'summary' => $summary,
                'state' => $entry->human_attention_required
                    ? self::STATE_NEEDS_YOU
                    : self::STATE_HANDLED,
            ];

            // Routine "checked ..." observations never crowd out the factual
            // work Greplio actually prepared for the customer.
            if (str_ends_with((string) $entry->activity_type, '_checked')) {
                $routine[] = $row;
            } else {
                $material[] = $row;
            }
        }

        $rows = array_slice(array_merge($material, $routine), 0, 8);

        return [
            'window_label' => __('Last 7 days'),
            'rows' => $rows,
            'url' => $this->url(ManagerActivity::class, null, $tenant),
        ];
    }

    /**
     * Persisted report truth only. No regeneration, no AI.
     *
     * @return array<int, array<string, string>>
     */
    private function whatChanged(Tenant $tenant): array
    {
        $report = $this->latestReportModel($tenant);
        $metrics = is_array($report?->metrics) ? $report->metrics : [];

        if ($metrics === []) {
            return [];
        }

        $changes = [];

        /* Newest persisted report taxonomy first, legacy keys second. */
        $changesBlock = is_array($metrics['changes'] ?? null) ? $metrics['changes'] : [];

        $this->pushChange($changes, $changesBlock['new_reviews'] ?? null, fn (int $count): string => trans_choice(':count new review|:count new reviews', $count, ['count' => $count]));
        $this->pushChange($changes, $changesBlock['important_new_reviews'] ?? null, fn (int $count): string => trans_choice(':count review needs a closer look|:count reviews need a closer look', $count, ['count' => $count]));
        $this->pushChange($changes, $changesBlock['unanswered_new_reviews'] ?? null, fn (int $count): string => trans_choice(':count new review is unanswered|:count new reviews are unanswered', $count, ['count' => $count]));

        if ($changes === []) {
            $this->pushChange($changes, $metrics['total_new_reviews'] ?? null, fn (int $count): string => trans_choice(':count new review|:count new reviews', $count, ['count' => $count]));
            $this->pushChange($changes, $metrics['unanswered_reviews'] ?? null, fn (int $count): string => trans_choice(':count review is unanswered|:count reviews are unanswered', $count, ['count' => $count]));
        }

        if (isset($metrics['current_public_rating'])) {
            $changes[] = [
                'label' => __('Official Google rating: :rating', ['rating' => number_format((float) $metrics['current_public_rating'], 1)]),
                'source' => __('Weekly report'),
            ];
        }

        return array_slice($changes, 0, 3);
    }

    /**
     * @param  array<int, array<string, mixed>>  $changes
     * @param  callable(int): string  $label
     */
    private function pushChange(array &$changes, mixed $count, callable $label): void
    {
        if (! is_numeric($count) || (int) $count <= 0) {
            return;
        }

        $changes[] = ['label' => $label((int) $count), 'source' => __('Weekly report')];
    }

    private function latestReportModel(Tenant $tenant): ?WeeklyReport
    {
        return WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'current')
            ->latest('period_end')
            ->latest('id')
            ->first();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestReport(Tenant $tenant): ?array
    {
        /*
         * Step 43 — when an Executive Business Review exists it is the report a
         * business owner should see first; every other workspace keeps the
         * frozen weekly/monthly behaviour.
         */
        $reviews = app(GreplioExecutiveBusinessReviewService::class);
        $executive = $reviews->currentReview($tenant, GreplioExecutiveBusinessReviewService::WINDOW_MONTH)
            ?? $reviews->currentReview($tenant);

        if ($executive instanceof WeeklyReport) {
            $facts = $reviews->factsOf($executive);
            $windowLabel = (string) ($facts['window_label'] ?? '');
            $periodLabel = (string) ($facts['period']['label'] ?? Carbon::parse((string) $executive->period_start)->format('F Y'));
            $locations = (int) ($facts['location_count'] ?? 0);

            return [
                'kind' => 'executive_business_review',
                'label' => __('Latest business review'),
                'period' => trim(implode(' · ', array_filter([
                    $periodLabel,
                    $locations > 0 ? trans_choice(':count location|:count locations', $locations, ['count' => $locations]) : null,
                    $windowLabel !== '' ? $windowLabel : null,
                ]))),
                'url' => $this->reportUrl($tenant, (int) $executive->id),
                'generated_at' => $executive->generated_at !== null
                    ? Carbon::parse((string) $executive->generated_at)->toIso8601String()
                    : null,
            ];
        }

        $report = $this->latestReportModel($tenant);

        if ($report === null) {
            return null;
        }

        return [
            'label' => __('Weekly report'),
            'period' => Carbon::parse((string) $report->period_start)->format('M j').'–'.Carbon::parse((string) $report->period_end)->format('M j'),
            'url' => $this->url(WeeklyReportResource::class, 'index', $tenant),
            'generated_at' => $report->generated_at !== null ? Carbon::parse((string) $report->generated_at)->toIso8601String() : null,
        ];
    }

    private function reportUrl(Tenant $tenant, int $reportId): ?string
    {
        try {
            return WeeklyReportResource::getUrl('view', ['record' => $reportId], true, 'dashboard', tenant: $tenant);
        } catch (\Throwable) {
            return $this->url(WeeklyReportResource::class, 'index', $tenant);
        }
    }

    private function replyAssignee(Tenant $tenant, int $locationId): ?string
    {
        $task = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('source', 'review_reply_draft')
            ->whereNotNull('assigned_to_user_id')
            ->whereNotIn('status', ['completed', 'skipped'])
            ->with('assignedToUser')
            ->first();

        return $task?->assignedToUser?->getAttribute('name');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function item(array $data): array
    {
        $location = $data['location'] ?? null;

        return [
            'source_manager' => $data['source_manager'],
            'source_id' => $data['source_id'],
            'action_type' => $data['action_type'],
            'location_id' => $location?->getKey(),
            'location_name' => $location?->name,
            'customer_state' => $data['customer_state'],
            'priority_class' => $data['priority'],
            'title' => $data['title'],
            'reason' => $data['reason'],
            'cta_label' => $data['cta_label'],
            'cta_url' => $data['cta_url'],
            'prepared_work_exists' => (bool) $data['prepared_work_exists'],
            'customer_action_required' => $data['customer_state'] === self::STATE_NEEDS_YOU,
            'assignee' => $data['assignee'] ?? null,
            'canonical_owner' => self::CANONICAL_OWNER[$data['action_type']] ?? $data['source_manager'],
            'item_count' => $data['item_count'] ?? null,
            'last_verified' => $data['last_verified'] ?? null,
            'duplicates_with' => [],
        ];
    }

    /**
     * @param  class-string  $class
     */
    private function url(string $class, ?string $name, ?Tenant $tenant): ?string
    {
        if ($tenant === null) {
            return null;
        }

        try {
            return $name === null
                ? $class::getUrl([], true, 'dashboard', tenant: $tenant)
                : $class::getUrl($name, [], true, 'dashboard', tenant: $tenant);
        } catch (\Throwable) {
            return null;
        }
    }
}
