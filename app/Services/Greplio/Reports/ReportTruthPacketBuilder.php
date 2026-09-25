<?php

namespace App\Services\Greplio\Reports;

use App\Constants\CustomerIssueStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Step 33A — one deterministic report truth packet.
 *
 * Every value is a persisted fact with provenance. The packet is the only
 * thing the executive summarizer may see: no invented metrics, no raw
 * customer PII, no causal claims.
 *
 * Sections map to the customer contract:
 *   facts          → A executive summary / C what changed
 *   greplio_work   → D what Greplio did
 *   outcomes       → E observed movement (conservative)
 *   needs_you      → B needs your attention
 *   locations      → F location priorities
 *   next_steps     → G what happens next
 */
class ReportTruthPacketBuilder
{
    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $problemGroupsCache = [];

    public function __construct(private readonly CustomerIssueProblemBoard $problemBoard) {}

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function build(
        Tenant $tenant,
        CarbonInterface $periodStart,
        CarbonInterface $periodEnd,
        array $locationIds,
        string $periodType = 'weekly',
    ): array {
        $start = CarbonImmutable::instance($periodStart)->startOfDay();
        $end = CarbonImmutable::instance($periodEnd)->endOfDay();
        $previous = $this->previousWindow($start, $end);

        $locations = Location::query()
            ->where('tenant_id', $tenant->getKey())
            ->when($locationIds !== [], fn ($query) => $query->whereIn('id', $locationIds))
            ->orderBy('id')
            ->get();

        /*
         * Step 38A.2 — ONE canonical customer-problem read for the whole packet
         * (board grouping, current state) shared by needs-you, repeated
         * problems, the customer_problems block and per-location facts.
         */
        $problemGroups = $this->canonicalProblems($tenant, $locations->pluck('id')->all());
        $problemCounts = $problemGroups
            ->groupBy('location_id')
            ->map(static fn (Collection $rows): array => [
                'needs_attention' => $rows->where('state', CustomerIssueStatus::NEEDS_ATTENTION)->count(),
                'watching' => $rows->where('state', CustomerIssueStatus::WATCHING)->count(),
            ])
            ->all();

        $locationReports = $locations
            ->map(fn (Location $location): array => $this->locationFacts($location, $start, $end, $previous, $problemCounts))
            ->values();

        $issues = $this->repeatedIssues($tenant, $locations, $start, $end);

        /*
         * Step 33B.2 — ONE canonical location-status contract.
         *
         * A location needs the customer only when a current customer-facing
         * action in THIS report applies to it (issue review, reply approval,
         * campaign approval). Greplio's own maintenance never counts.
         * Watching means no customer action but a grounded monitored condition.
         */
        $needsYou = $this->needsYou($tenant, $locations);
        $canonicalLocations = $this->canonicalLocations($locations, $locationReports, $needsYou);

        $packet = [
            'contract' => 'greplio-report-truth-packet:v1',
            'tenant_id' => (int) $tenant->getKey(),
            'tenant_name' => (string) $tenant->name,
            'period' => [
                'type' => $periodType,
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'previous_start' => $previous['start']->toDateString(),
                'previous_end' => $previous['end']->toDateString(),
                'timezone' => (string) config('app.timezone'),
            ],
            'scope' => [
                'location_count' => $locations->count(),
                'location_ids' => $locations->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'location_names' => $locations->pluck('name')->map(fn ($name): string => (string) $name)->all(),
            ],
            'reviews' => $this->reviewFacts($tenant, $locations, $start, $end, $previous),
            'profile' => $this->profileFacts($locations),
            'greplio_work' => $this->greplioWork($tenant, $locations, $start, $end),
            'outcomes' => $this->outcomes($tenant, $locations, $start, $end, $previous),
            'needs_you' => $needsYou,
            'locations' => $canonicalLocations,
            /*
             * Step 38A.2 — current customer-problem truth comes from the SAME
             * canonical board the Customer Issues page and Dashboard use. There
             * is no persisted group-level transition history, so this is
             * reported as current state, never as a period movement claim.
             */
            'customer_problems' => $this->customerProblems($tenant, $locations),
            'repeated_issues' => $issues,
            'next_steps' => $this->nextSteps($locations, $issues),
            'generated_at' => now()->toIso8601String(),
        ];

        $packet['facts'] = $this->flatFacts($packet);
        $packet['provenance'] = $this->provenance();

        return $packet;
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function reviewFacts(Tenant $tenant, Collection $locations, CarbonImmutable $start, CarbonImmutable $end, array $previous): array
    {
        $ids = $locations->pluck('id')->all();

        $count = fn (CarbonImmutable $from, CarbonImmutable $to): int => Review::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereNotNull('reviewed_at')
            ->whereBetween('reviewed_at', [$from, $to])
            ->count();

        $ratingQuery = fn (CarbonImmutable $from, CarbonImmutable $to) => Review::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereNotNull('reviewed_at')
            ->whereNotNull('rating')
            ->whereBetween('reviewed_at', [$from, $to]);

        return [
            'new_reviews_period' => $count($start, $end),
            'new_reviews_previous_period' => $count($previous['start'], $previous['end']),
            'average_new_review_rating_period' => $this->round($ratingQuery($start, $end)->avg('rating')),
            'average_new_review_rating_previous_period' => $this->round($ratingQuery($previous['start'], $previous['end'])->avg('rating')),
            'low_rating_reviews_period' => $ratingQuery($start, $end)->where('rating', '<=', 3)->count(),
            'answered_reviews_period' => $ratingQuery($start, $end)->where('is_answered', true)->count(),
            'provenance' => 'reviews table (recent activity only; owner rating/review count is never derived here)',
        ];
    }

    /**
     * Verified profile facts are snapshots, never sampled review rows.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function profileFacts(Collection $locations): array
    {
        $rows = $locations->map(function (Location $location): array {
            $snapshots = BusinessProfileSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->orderByDesc('synced_at')
                ->limit(2)
                ->get();

            $latest = $snapshots->first();
            $previous = $snapshots->skip(1)->first();

            return [
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'rating' => $latest?->rating !== null ? round((float) $latest->rating, 2) : null,
                'rating_previous' => $previous?->rating !== null ? round((float) $previous->rating, 2) : null,
                'total_reviews' => $latest?->review_count !== null ? (int) $latest->review_count : null,
                'total_reviews_previous' => $previous?->review_count !== null ? (int) $previous->review_count : null,
                'snapshot_synced_at' => $this->isoOrNull($latest?->getAttribute('synced_at')),
            ];
        })->values();

        return [
            'locations' => $rows->all(),
            'rating_changed_locations' => $rows
                ->filter(fn (array $row): bool => $row['rating'] !== null && $row['rating_previous'] !== null && $row['rating'] !== $row['rating_previous'])
                ->map(fn (array $row): array => [
                    'location_id' => $row['location_id'],
                    'location_name' => $row['location_name'],
                    'from' => $row['rating_previous'],
                    'to' => $row['rating'],
                ])
                ->values()
                ->all(),
            'review_count_changed_locations' => $rows
                ->filter(fn (array $row): bool => $row['total_reviews'] !== null && $row['total_reviews_previous'] !== null && $row['total_reviews'] !== $row['total_reviews_previous'])
                ->map(fn (array $row): array => [
                    'location_id' => $row['location_id'],
                    'location_name' => $row['location_name'],
                    'from' => $row['total_reviews_previous'],
                    'to' => $row['total_reviews'],
                    'delta' => (int) $row['total_reviews'] - (int) $row['total_reviews_previous'],
                ])
                ->values()
                ->all(),
            'provenance' => 'business_profile_snapshots (latest verified Google profile)',
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function greplioWork(Tenant $tenant, Collection $locations, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $ids = $locations->pluck('id')->all();

        $draftsGenerated = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $draftsPublished = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereNotNull('published_at')
            ->whereBetween('published_at', [$start, $end])
            ->count();

        $draftsApproved = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->where('status', ReviewReplyDraftStatus::APPROVED)
            ->whereBetween('approved_at', [$start, $end])
            ->count();

        $profileIssues = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $campaignsPrepared = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $campaignsSent = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereBetween('last_sent_at', [$start, $end])
            ->count();

        return [
            'reply_drafts_generated' => $draftsGenerated,
            'replies_approved' => $draftsApproved,
            'approved_replies_published' => $draftsPublished,
            'profile_issues_diagnosed' => $profileIssues,
            'review_campaigns_prepared' => $campaignsPrepared,
            'review_campaigns_sent' => $campaignsSent,
            'locations_monitored' => $locations->count(),
            'provenance' => 'review_reply_drafts, google_profile_health_issues, review_request_campaigns (persisted workflow rows)',
        ];
    }

    /**
     * Conservative observed movement: comparisons only, never causation.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function outcomes(Tenant $tenant, Collection $locations, CarbonImmutable $start, CarbonImmutable $end, array $previous): array
    {
        $ids = $locations->pluck('id')->all();

        $profileIssuesResolved = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->where('status', 'resolved')
            ->whereBetween('updated_at', [$start, $end])
            ->count();

        return [
            'observed' => [
                'new_reviews_changed' => $this->changeLabel(
                    (int) Review::query()
                        ->where('tenant_id', $tenant->getKey())
                        ->whereIn('location_id', $ids)
                        ->whereNotNull('reviewed_at')
                        ->whereBetween('reviewed_at', [$previous['start'], $previous['end']])
                        ->count(),
                    (int) Review::query()
                        ->where('tenant_id', $tenant->getKey())
                        ->whereIn('location_id', $ids)
                        ->whereNotNull('reviewed_at')
                        ->whereBetween('reviewed_at', [$start, $end])
                        ->count(),
                    'new reviews',
                ),
                'profile_issues_resolved' => $profileIssuesResolved,
            ],
            'verified_outcome' => [],
            'too_early_to_judge' => [
                'review_growth_campaign_effect' => __('A prepared or recently sent campaign needs more than one period before any change can be compared honestly.'),
            ],
            'causation_claimed' => false,
            'statement' => __('Greplio reports what changed between periods. It never claims the campaign, post or reply caused the change.'),
            'provenance' => 'reviews, google_profile_health_issues period comparisons (customer problems are current state in the customer_problems block)',
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function needsYou(Tenant $tenant, Collection $locations): array
    {
        $ids = $locations->pluck('id')->all();
        $items = [];

        $drafts = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereIn('status', [
                ReviewReplyDraftStatus::DRAFT,
                ReviewReplyDraftStatus::PENDING_REVIEW,
                ReviewReplyDraftStatus::NEEDS_APPROVAL,
            ])
            ->with('review')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($drafts as $draft) {
            $items[] = [
                'kind' => 'reply_awaiting_approval',
                'location_id' => (int) $draft->location_id,
                'location_name' => (string) ($locations->firstWhere('id', $draft->location_id)?->name ?? ''),
                'what_needs_you' => __('A suggested review reply is waiting for your approval.'),
                'why' => __('Greplio never publishes a reply without a human decision.'),
                'cta_target' => 'reviews',
            ];
        }

        /*
         * Canonical customer problems only: one action per group that the
         * Customer Issues board says needs attention. A location with only
         * watching problems is never promoted to "needs you" by Reports, and a
         * raw analysed review row is never presented as a business problem.
         */
        $attentionProblems = $this->canonicalProblems($tenant, $ids)
            ->where('state', CustomerIssueStatus::NEEDS_ATTENTION)
            ->take(10);

        foreach ($attentionProblems as $problem) {
            $items[] = [
                'kind' => 'customer_issue_open',
                'location_id' => (int) $problem['location_id'],
                'location_name' => (string) ($problem['location_name'] ?? $locations->firstWhere('id', $problem['location_id'])?->name ?? ''),
                'what_needs_you' => (string) $problem['problem'],
                'why' => (string) ($problem['pattern_detail'] ?: $problem['what_greplio_found']),
                'cta_target' => 'customer_issues',
            ];
        }

        $warrantedCampaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->getKey())
            ->whereIn('location_id', $ids)
            ->whereIn('status', ['draft', 'ready'])
            ->whereNull('approved_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($warrantedCampaigns as $campaign) {
            $items[] = [
                'kind' => 'review_campaign_awaiting_review',
                'location_id' => (int) $campaign->location_id,
                'location_name' => (string) ($locations->firstWhere('id', $campaign->location_id)?->name ?? ''),
                'what_needs_you' => __('A prepared review campaign is waiting for your review.'),
                'why' => __('Nothing is sent to customers without your approval.'),
                'cta_target' => 'review_requests',
            ];
        }

        return $items;
    }

    /**
     * Canonical current customer problems for the report scope.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, array<string, mixed>>
     */
    private function canonicalProblems(Tenant $tenant, array $ids): Collection
    {
        $cacheKey = $tenant->getKey().':'.implode(',', $ids);

        return $this->problemGroupsCache[$cacheKey] ??= collect($this->problemBoard->groups($tenant))
            ->when($ids !== [], fn (Collection $groups): Collection => $groups->whereIn('location_id', $ids))
            ->values();
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @return array<string, mixed>
     */
    private function customerProblems(Tenant $tenant, Collection $locations): array
    {
        $groups = $this->canonicalProblems($tenant, $locations->pluck('id')->all());

        return [
            'total' => $groups->count(),
            'needs_attention' => $groups->where('state', CustomerIssueStatus::NEEDS_ATTENTION)->count(),
            'watching' => $groups->where('state', CustomerIssueStatus::WATCHING)->count(),
            'resolved' => $groups->where('state', CustomerIssueStatus::RESOLVED)->count(),
            'affected_locations' => $groups->pluck('location_id')->unique()->values()->map(fn ($id): int => (int) $id)->all(),
            'by_location' => $groups
                ->groupBy('location_id')
                ->map(fn (Collection $rows): array => [
                    'needs_attention' => $rows->where('state', CustomerIssueStatus::NEEDS_ATTENTION)->count(),
                    'watching' => $rows->where('state', CustomerIssueStatus::WATCHING)->count(),
                ])
                ->all(),
            'cta_target' => 'customer_issues',
            'provenance' => 'customer_issues (canonical grouped business problems; grouped per location + problem identity)',
        ];
    }

    /**
     * Repeated problem truth: one row per canonical grouped problem, aggregated
     * by problem identity across locations instead of printing the same label
     * once per review row.
     *
     * @param  Collection<int, Location>  $locations
     * @return array<int, array<string, mixed>>
     */
    private function repeatedIssues(Tenant $tenant, Collection $locations, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->canonicalProblems($tenant, $locations->pluck('id')->all())
            ->groupBy('problem_identity')
            ->map(function (Collection $group): array {
                /** @var array<string, mixed> $sample */
                $sample = $group->first();
                $locationsInGroup = $group->pluck('location_id')->unique()->values();

                return [
                    'issue_type' => (string) $sample['problem_identity'],
                    'label' => (string) $sample['problem'],
                    'location_count' => $locationsInGroup->count(),
                    'location_ids' => $locationsInGroup->map(fn ($id): int => (int) $id)->all(),
                    // "rows" = underlying review evidence rows behind the problems.
                    'rows' => (int) $group->sum(fn (array $problem): int => (int) $problem['source_count']),
                    'current_period_mentions' => (int) $group->sum(fn (array $problem): int => (int) $problem['recent_count']),
                    'statuses' => $group->pluck('state')->unique()->values()->all(),
                ];
            })
            ->sortByDesc('location_count')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  array<int, array<string, mixed>>  $issues
     * @return array<int, array<string, mixed>>
     */
    private function nextSteps(Collection $locations, array $issues): array
    {
        $steps = [
            [
                'kind' => 'monitor_next_cycle',
                'description' => __('Keep monitoring all :count locations each period.', ['count' => $locations->count()]),
                'owner' => 'greplio',
            ],
        ];

        foreach ($issues as $issue) {
            if ($issue['location_count'] >= (int) config('services.greplio.reports.executive.repeated_issue_min_locations', 2)) {
                $steps[] = [
                    'kind' => 'recheck_recurring_issue',
                    'description' => __('Recheck :label across :count locations next period.', [
                        'label' => $issue['label'],
                        'count' => $issue['location_count'],
                    ]),
                    'owner' => 'greplio',
                ];
            }
        }

        return $steps;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function flatFacts(array $packet): array
    {
        $facts = [];

        $facts[] = [
            'kind' => 'monitoring_scope',
            'value' => (int) $packet['scope']['location_count'],
            'statement' => __('Greplio monitored :count locations for the period :start to :end.', [
                'count' => $packet['scope']['location_count'],
                'start' => $packet['period']['start'],
                'end' => $packet['period']['end'],
            ]),
            'source' => 'locations',
        ];

        foreach ($packet['profile']['rating_changed_locations'] as $change) {
            $facts[] = [
                'kind' => 'rating_change',
                'location_id' => $change['location_id'],
                'value' => $change['to'],
                'statement' => __('The verified Google rating at :location moved from :from to :to.', [
                    'location' => $change['location_name'],
                    'from' => $change['from'],
                    'to' => $change['to'],
                ]),
                'source' => 'business_profile_snapshots',
            ];
        }

        foreach ($packet['profile']['review_count_changed_locations'] as $change) {
            $facts[] = [
                'kind' => 'review_count_change',
                'location_id' => $change['location_id'],
                'value' => $change['delta'],
                'statement' => __('The verified Google review count at :location moved :from → :to (:delta).', [
                    'location' => $change['location_name'],
                    'from' => $change['from'],
                    'to' => $change['to'],
                    'delta' => ($change['delta'] >= 0 ? '+' : '').$change['delta'],
                ]),
                'source' => 'business_profile_snapshots',
            ];
        }

        $facts[] = [
            'kind' => 'new_reviews',
            'value' => (int) $packet['reviews']['new_reviews_period'],
            'statement' => __(':count new reviews were stored for this period (:previous in the previous period).', [
                'count' => $packet['reviews']['new_reviews_period'],
                'previous' => $packet['reviews']['new_reviews_previous_period'],
            ]),
            'source' => 'reviews',
        ];

        foreach ($packet['repeated_issues'] as $issue) {
            $facts[] = [
                'kind' => 'recurring_issue',
                'value' => $issue['location_count'],
                'statement' => $issue['location_count'] > 1
                    ? __(':label — :locations locations / :mentions mentions.', [
                        'label' => $issue['label'],
                        'locations' => $issue['location_count'],
                        'mentions' => $issue['current_period_mentions'],
                    ])
                    : __(':label at one location (:mentions mentions).', [
                        'label' => $issue['label'],
                        'mentions' => $issue['current_period_mentions'],
                    ]),
                'source' => 'business_issues',
            ];
        }

        foreach ($packet['needs_you'] as $item) {
            $facts[] = [
                'kind' => 'needs_attention',
                'value' => $item['kind'],
                'statement' => $item['what_needs_you'],
                'location_id' => $item['location_id'],
                'source' => 'workflow_state',
            ];
        }

        return $facts;
    }

    /**
     * @return array<string, string>
     */
    private function provenance(): array
    {
        return [
            'owner_rating_and_review_count' => 'business_profile_snapshots.latest',
            'review_activity' => 'reviews (recent activity only)',
            'greplio_work' => 'review_reply_drafts, google_profile_health_issues, review_request_campaigns',
            'customer_issues' => 'business_issues (per location rows, aggregated by issue type)',
            'notes' => 'No AI-generated numbers. Every statement resolves to a persisted row.',
        ];
    }

    /**
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    private function previousWindow(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $days = (int) $start->diffInDays($end) + 1;

        return [
            'start' => $start->subDays($days)->startOfDay(),
            'end' => $start->subDay()->endOfDay(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function locationFacts(Location $location, CarbonImmutable $start, CarbonImmutable $end, array $previous, array $problemCounts = []): array
    {
        $newReviews = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('reviewed_at')
            ->whereBetween('reviewed_at', [$start, $end])
            ->count();

        $previousReviews = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('reviewed_at')
            ->whereBetween('reviewed_at', [$previous['start'], $previous['end']])
            ->count();

        $counts = $problemCounts[$location->id] ?? ['needs_attention' => 0, 'watching' => 0];

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'new_reviews_period' => $newReviews,
            'new_reviews_previous_period' => $previousReviews,
            'open_issues' => (int) $counts['needs_attention'],
            'problems_needing_attention' => (int) $counts['needs_attention'],
            'problems_watching' => (int) $counts['watching'],
            /* Final status is derived once, canonically, in canonicalLocations(). */
            'status' => 'NO_ACTION',
            'attention_count' => 0,
            'attention_kinds' => [],
            'reason' => null,
        ];
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, array<string, mixed>>  $locationReports
     * @param  array<int, array<string, mixed>>  $needsYou
     * @return array<int, array<string, mixed>>
     */
    private function canonicalLocations(Collection $locations, Collection $locationReports, array $needsYou): array
    {
        return $locationReports->map(function (array $row) use ($needsYou): array {
            $items = array_values(array_filter(
                $needsYou,
                fn (array $item): bool => (int) ($item['location_id'] ?? 0) === (int) $row['location_id'],
            ));

            $kinds = array_values(array_unique(array_map(fn (array $item): string => (string) ($item['kind'] ?? ''), $items)));

            if ($items !== []) {
                return array_merge($row, [
                    'status' => 'NEEDS_YOU',
                    'attention_count' => count($items),
                    'attention_kinds' => $kinds,
                    'reason' => $this->attentionReason($kinds, count($items)),
                ]);
            }

            $watchCondition = $row['new_reviews_period'] < $row['new_reviews_previous_period'];

            return array_merge($row, [
                'status' => $watchCondition ? 'WATCHING' : 'NO_ACTION',
                'attention_count' => 0,
                'attention_kinds' => [],
                'reason' => $watchCondition ? $this->watchReason($row) : null,
            ]);
        })->all();
    }

    /**
     * @param  array<int, string>  $kinds
     */
    private function attentionReason(array $kinds, int $count): string
    {
        $phrases = [];
        $hasIssue = in_array('customer_issue_open', $kinds, true);
        $hasReply = in_array('reply_awaiting_approval', $kinds, true);
        $hasCampaign = in_array('review_campaign_awaiting_review', $kinds, true);

        if ($hasIssue) {
            $phrases[] = trans_choice('{1} customer problem needs attention|[2,*] :count customer problems need attention', $count, ['count' => $count]);
        }

        if ($hasReply && $hasCampaign) {
            $phrases[] = __('suggested replies and a review campaign are waiting for approval');
        } elseif ($hasReply) {
            $phrases[] = __('suggested replies are waiting for approval');
        } elseif ($hasCampaign) {
            $phrases[] = __('a review campaign is waiting for approval');
        }

        $text = implode(' and ', $phrases);

        return $text === '' ? __('something needs your review') : ucfirst($text).'.';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function watchReason(array $row): string
    {
        return __('Greplio is monitoring — new reviews were lower than the previous period.');
    }

    private function changeLabel(int $previous, int $current, string $label): string
    {
        $delta = $current - $previous;

        return __(':label :from → :to (:delta)', [
            'label' => $label,
            'from' => $previous,
            'to' => $current,
            'delta' => ($delta >= 0 ? '+' : '').$delta,
        ]);
    }

    private function round(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }

    private function isoOrNull(mixed $value): ?string
    {
        return match (true) {
            $value instanceof CarbonInterface => $value->toIso8601String(),
            is_string($value) && $value !== '' => CarbonImmutable::parse($value)->toIso8601String(),
            default => null,
        };
    }
}
