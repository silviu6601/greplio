<?php

namespace App\Services\Greplio\Agency;

use App\Constants\AgencyClientPriority;
use App\Constants\AgencyClientState;
use App\Constants\GreplioGoLiveState;
use App\Constants\TenancyPermissionConstants;
use App\Models\AgencyAccount;
use App\Models\AgencyClientSummary;
use App\Models\BusinessIssue;
use App\Models\GreplioPortfolioRun;
use App\Models\Location;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Billing\GreplioEntitlementService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioProofOfValueService;
use App\Services\Greplio\Outcomes\GreplioOutcomeIntelligenceService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Step 16A — deterministic agency command center.
 *
 * Client summaries are derived from canonical tenant services (HQ
 * intelligence, portfolio runs, reports, proof) and persisted as a read
 * model. The command center never executes provider logic and never calls
 * managers synchronously per client on render — it reads persisted state.
 * No opaque client score: explicit priority classes only.
 */
class GreplioAgencyCommandCenterService
{
    public const MAX_PRIORITY_CLIENTS = 10;

    public function __construct(
        private AgencyAccessService $access,
        private GreplioHqIntelligenceService $hq,
        private GreplioProofOfValueService $proof,
        private TenantPermissionService $tenantPermissionService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function clientSummary(Tenant $tenant, ?User $user = null, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $owner = $user ?? $this->tenantOwner($tenant);
        $hq = $owner !== null
            ? $this->hq->intelligenceFor($tenant, $owner, '30d')
            : ['total_locations' => 0, 'go_live' => [], 'needs_you' => [], 'canonical_nba' => null, 'proof_counts' => [], 'review_growth' => [], 'competitive_growth' => [], 'operations' => []];

        $lastCycle = GreplioPortfolioRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('started_at')
            ->first();
        $lastReport = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->latest('generated_at')
            ->first();
        $riskAlerts = ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'open')
            ->count();
        $activeIssues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', [
                BusinessIssue::STATUS_OPEN,
                BusinessIssue::STATUS_ACTION_PREPARED,
                BusinessIssue::STATUS_ACTION_IN_PROGRESS,
                BusinessIssue::STATUS_MONITORING,
            ])
            ->count();
        $overdue = (int) ($hq['operations']['overdue'] ?? 0);
        $humanExceptions = count($hq['needs_you']['secondary'] ?? []) + (int) ($hq['needs_you']['blocked'] ?? 0);
        $goLive = $hq['go_live'] ?? [];
        $proofCounts = $hq['proof_counts']['30d'] ?? [];
        $growth = $hq['review_growth'] ?? [];
        $competitive = $hq['competitive_growth'] ?? [];
        $outcomeIntelligence = app(GreplioOutcomeIntelligenceService::class)->portfolioOutcomes($tenant, $this->locationIds($tenant), '90d', $now);

        $facts = [
            'client' => [
                'tenant_id' => (int) $tenant->id,
                'tenant_uuid' => $tenant->uuid,
                'name' => (string) $tenant->name,
            ],
            'locations' => (int) $hq['total_locations'],
            'go_live_state' => $tenant->go_live_state ?? GreplioGoLiveState::NOT_STARTED,
            'go_live_at' => $tenant->go_live_at?->toDateTimeString(),
            'portfolio_readiness' => [
                'portfolio_state' => $goLive['portfolio_state'] ?? 'not_started',
                'ready_locations' => (int) ($goLive['ready_locations'] ?? 0),
                'action_required_locations' => (int) ($goLive['action_required_locations'] ?? 0),
                'blocked_locations' => (int) ($goLive['blocked_locations'] ?? 0),
                'top_blockers' => array_slice($goLive['top_blockers'] ?? [], 0, 5),
                'no_opaque_score' => true,
            ],
            'canonical_nba' => $hq['canonical_nba'] ?? null,
            'human_exceptions' => $humanExceptions,
            'autonomous_actions_30d' => (int) GreplioPortfolioRun::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', '!=', 'dry_run')
                ->where('completed_at', '>=', $now->copy()->subDays(30))
                ->sum('actions_auto_executed'),
            'reputation_risks' => $riskAlerts,
            'active_issues' => $activeIssues,
            'overdue_operations' => $overdue,
            'review_growth_state' => [
                'state' => $growth['state'] ?? null,
                'campaigns_awaiting_approval' => (int) ($growth['campaigns_awaiting_approval'] ?? 0),
                'eligible_recipients' => (int) ($growth['eligible_review_request_recipients'] ?? 0),
                'requests_sent_30d' => (int) ($growth['requests_sent_30d'] ?? 0),
            ],
            'content_state' => [
                'posts_published_verified' => (int) ($proofCounts['posts_published_verified'] ?? 0),
                'replies_published' => (int) ($proofCounts['replies_published'] ?? 0),
                'prepared_visibility_content' => (int) ($proofCounts['visibility_analyses_accepted'] ?? 0),
            ],
            'visibility_opportunities' => (int) ($competitive['actionable_markets'] ?? 0),
            'competitive_opportunities' => count($competitive['top_opportunities'] ?? []),
            'proof_events_30d' => $proofCounts,
            'last_successful_portfolio_cycle' => $lastCycle !== null ? [
                'status' => $lastCycle->status,
                'completed_at' => $lastCycle->completed_at?->toDateTimeString(),
                'actions_prepared' => (int) $lastCycle->actions_prepared,
                'actions_auto_executed' => (int) $lastCycle->actions_auto_executed,
                'failures' => (int) $lastCycle->failures,
            ] : null,
            'last_executive_report' => $lastReport !== null ? [
                'period_type' => $lastReport->period_type,
                'generated_at' => $lastReport->generated_at?->toDateTimeString(),
                'period_start' => $lastReport->period_start?->toDateString(),
            ] : null,
            'reports_generated_30d' => WeeklyReport::query()
                ->where('tenant_id', $tenant->id)
                ->where('generated_at', '>=', $now->copy()->subDays(30))
                ->count(),
            'outcome_intelligence' => [
                'data_maturity' => $outcomeIntelligence['data_maturity'],
                'issues_resolved_stable' => $outcomeIntelligence['period_summary']['issues_resolved_stable'],
                'issues_reopened' => $outcomeIntelligence['period_summary']['issues_reopened'],
                'actions_with_outcome_data' => $outcomeIntelligence['period_summary']['actions_with_outcome_data'],
                'sustained_improvements' => count($outcomeIntelligence['sustained_improvements']),
                'persistent_issues' => count($outcomeIntelligence['persistent_issues']),
                'no_cross_client_benchmark' => true,
                'causality' => 'not_claimed',
            ],
            'no_opaque_score' => true,
        ];

        $facts['priority'] = $this->priorityFor($facts);
        $facts['priority_rank'] = AgencyClientPriority::ORDER[$facts['priority']] ?? 99;
        $facts['state'] = $this->clientState($facts);

        return $facts;
    }

    /**
     * @return array<string, mixed>
     */
    public function portfolio(AgencyAccount $agency, User $user): array
    {
        $tenantIds = $this->access->authorizedTenantIds($user, $agency);
        $summaries = AgencyClientSummary::query()
            ->where('agency_id', $agency->id)
            ->whereIn('tenant_id', $tenantIds)
            ->orderBy('priority_rank')
            ->orderBy('generated_at', 'desc')
            ->get();

        $clientsNeedingAttention = $summaries
            ->filter(fn (AgencyClientSummary $row): bool => $row->priority !== AgencyClientPriority::MANAGEMENT_ACTIVE)
            ->take(self::MAX_PRIORITY_CLIENTS);

        return [
            'agency' => [
                'id' => (int) $agency->id,
                'uuid' => $agency->uuid,
                'name' => (string) $agency->name,
                'logo_path' => $agency->logo_path,
                'report_header' => $agency->report_header,
                'report_footer' => $agency->report_footer,
                'accent_color' => $agency->accent_color,
            ],
            'commercial' => app(GreplioEntitlementService::class)->agencyEntitlements($agency),
            'clients' => $summaries->map(fn (AgencyClientSummary $row): array => $this->summaryToArray($row))->all(),
            'priority_clients' => $clientsNeedingAttention->map(fn (AgencyClientSummary $row): array => $this->summaryToArray($row))->values()->all(),
            'proof' => $this->agencyProof($summaries, $tenantIds->count()),
            'reports' => $this->reportList($summaries),
            'generated_at' => $summaries->max(fn (AgencyClientSummary $row) => $row->generated_at)?->toDateTimeString(),
            'no_opaque_score' => true,
        ];
    }

    /**
     * Persist fresh summaries for authorized client tenants.
     *
     * @param  array<int, int>|null  $tenantIds
     * @return array<string, mixed>
     */
    public function refresh(AgencyAccount $agency, User $user, ?array $tenantIds = null, ?Carbon $now = null): array
    {
        $authorized = $this->access->authorizedTenantIds($user, $agency);
        $targets = $tenantIds === null
            ? $authorized
            : $authorized->filter(fn (int $id): bool => in_array($id, $tenantIds, true))->values();

        $processed = 0;
        $failed = 0;
        foreach ($targets as $tenantId) {
            $tenant = Tenant::query()->find($tenantId);
            if ($tenant === null) {
                $failed++;

                continue;
            }
            try {
                $summary = $this->clientSummary($tenant, null, $now);
                AgencyClientSummary::query()->updateOrCreate(
                    ['agency_id' => $agency->id, 'tenant_id' => $tenantId],
                    [
                        'priority' => $summary['priority'],
                        'priority_rank' => $summary['priority_rank'],
                        'summary' => $summary,
                        'generated_at' => $now ?? now(),
                    ],
                );
                $processed++;
            } catch (\Throwable $exception) {
                $failed++;
            }
        }

        return ['processed' => $processed, 'failed' => $failed, 'tenant_ids' => $targets->all()];
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public function priorityFor(array $facts): string
    {
        if ((int) ($facts['reputation_risks'] ?? 0) > 0) {
            return AgencyClientPriority::REPUTATION_RISK;
        }

        $cycle = $facts['last_successful_portfolio_cycle'] ?? null;
        if ($cycle !== null && in_array($cycle['status'], ['failed', 'completed_with_failures'], true)) {
            return AgencyClientPriority::AUTOMATION_FAILURE;
        }

        if ((int) ($facts['overdue_operations'] ?? 0) > 0) {
            return AgencyClientPriority::OPERATIONS_ATTENTION;
        }

        if ((int) ($facts['human_exceptions'] ?? 0) > 0) {
            return AgencyClientPriority::HUMAN_ACTION_REQUIRED;
        }

        if ((int) ($facts['portfolio_readiness']['blocked_locations'] ?? 0) > 0) {
            return AgencyClientPriority::SETUP_BLOCKED;
        }

        if ((int) ($facts['visibility_opportunities'] ?? 0) > 0
            || (int) ($facts['review_growth_state']['campaigns_awaiting_approval'] ?? 0) > 0) {
            return AgencyClientPriority::GROWTH_OPPORTUNITY;
        }

        return AgencyClientPriority::MANAGEMENT_ACTIVE;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    public function clientState(array $facts): string
    {
        $cycle = $facts['last_successful_portfolio_cycle'] ?? null;
        if ($cycle !== null && in_array($cycle['status'], ['failed', 'completed_with_failures'], true)) {
            return AgencyClientState::MANAGEMENT_ERROR;
        }
        if ((int) ($facts['portfolio_readiness']['blocked_locations'] ?? 0) > 0
            || $facts['go_live_state'] === GreplioGoLiveState::BLOCKED) {
            return AgencyClientState::SETUP_REQUIRED;
        }
        if ($facts['priority'] !== AgencyClientPriority::MANAGEMENT_ACTIVE) {
            return AgencyClientState::NEEDS_ATTENTION;
        }
        if ((int) ($facts['portfolio_readiness']['ready_locations'] ?? 0) < (int) ($facts['locations'] ?? 0)) {
            return AgencyClientState::PARTIAL;
        }

        return AgencyClientState::MANAGEMENT_ACTIVE;
    }

    private function tenantOwner(Tenant $tenant): ?User
    {
        $members = $tenant->users()->get();
        foreach ($members as $member) {
            if ($member instanceof User && $this->tenantPermissionService->tenantUserHasPermissionTo(
                $tenant,
                $member,
                TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS,
            )) {
                return $member;
            }
        }

        $first = $members->first();

        return $first instanceof User ? $first : null;
    }

    /**
     * @return array<int, int>
     */
    private function locationIds(Tenant $tenant): array
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  Collection<int, AgencyClientSummary>  $summaries
     * @return array<string, mixed>
     */
    private function agencyProof(Collection $summaries, int $clientsManaged): array
    {
        $sum = fn (string $path): int => (int) $summaries->sum(function (AgencyClientSummary $row) use ($path): int {
            return data_get($row->summary, $path, 0);
        });

        return [
            'clients_managed' => $clientsManaged,
            'locations_managed' => $sum('locations'),
            'greplio_actions_prepared' => $sum('proof_events_30d.actions_prepared') + $sum('proof_events_30d.campaigns_prepared'),
            'auto_executed' => $sum('autonomous_actions_30d'),
            'verified' => $sum('content_state.posts_published_verified') + $sum('content_state.replies_published'),
            'outcomes_observed' => $sum('proof_events_30d.review_activity_observed_after_campaign'),
            'clients_needing_attention' => $summaries->filter(fn (AgencyClientSummary $row): bool => $row->priority !== AgencyClientPriority::MANAGEMENT_ACTIVE)->count(),
            'reports_generated' => $sum('reports_generated_30d'),
            'no_roi_claim' => true,
            'no_fake_benchmark' => true,
        ];
    }

    /**
     * @param  Collection<int, AgencyClientSummary>  $summaries
     * @return array<int, array<string, mixed>>
     */
    private function reportList(Collection $summaries): array
    {
        return $summaries
            ->map(function (AgencyClientSummary $row): array {
                $summary = $row->summary;
                if (! is_array($summary)) {
                    $summary = [];
                }

                return [
                    'tenant_id' => (int) $row->tenant_id,
                    'client' => (string) data_get($summary, 'client.name', ''),
                    'last_report' => data_get($summary, 'last_executive_report'),
                    'next_report' => 'weekly',
                    'status' => $row->priority === AgencyClientPriority::MANAGEMENT_ACTIVE ? 'current' : 'needs_attention',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryToArray(AgencyClientSummary $row): array
    {
        $summary = $row->summary;
        if (! is_array($summary)) {
            $summary = [];
        }

        return [
            'tenant_id' => (int) $row->tenant_id,
            'priority' => $row->priority,
            'priority_rank' => (int) $row->priority_rank,
            'generated_at' => $row->generated_at?->toDateTimeString(),
            'summary' => $summary,
        ];
    }
}
