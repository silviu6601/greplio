<?php

namespace App\Services\Greplio\Portfolio;

use App\Constants\GreplioTrustEventType;
use App\Models\BusinessIssue;
use App\Models\GreplioTrustRecord;
use App\Models\ReputationTask;
use App\Models\ReviewRequestCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\GreplioNextBestActionService;
use App\Services\Greplio\ReviewGrowthCampaignPreparationService;

/**
 * Step 13A — bounded human-exception read model.
 *
 * ONE canonical NBA priority + up to 5 secondary "also needs you" items +
 * a small factual Greplio-handling summary. Derived from existing state; no
 * new task system; zero writes on render.
 */
class GreplioNeedsYouService
{
    public const MAX_SECONDARY = 5;

    public function __construct(
        private readonly GreplioNextBestActionService $nba,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summaryFor(Tenant $tenant, User $user): array
    {
        $nba = $this->nba->determineFor($tenant, $user);
        $secondary = collect();

        $awaitingCampaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->created_by', ReviewGrowthCampaignPreparationService::PREPARED_BY)
            ->whereIn('status', ['draft', 'ready'])
            ->whereNull('approved_at')
            ->with('location')
            ->get();
        foreach ($awaitingCampaigns as $campaign) {
            $secondary->push([
                'type' => 'approve_campaign',
                'title' => __('Approve review growth campaign'),
                'detail' => $campaign->location?->name,
                'location_id' => (int) $campaign->location_id,
            ]);
        }

        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('source', 'business_issue')
            ->whereIn('status', ['open', 'in_progress', 'overdue'])
            ->where(function ($query): void {
                $query->whereNull('assigned_to_user_id')->orWhere('status', 'overdue');
            })
            ->with('location')
            ->limit(self::MAX_SECONDARY)
            ->get();
        foreach ($tasks as $task) {
            $secondary->push([
                'type' => $task->assigned_to_user_id === null ? 'needs_owner' : 'overdue_action',
                'title' => $task->assigned_to_user_id === null ? __('Assign operational action') : __('Overdue operational action'),
                'detail' => $task->location?->name,
                'location_id' => (int) $task->location_id,
            ]);
        }

        $failedAutonomy = GreplioTrustRecord::query()
            ->where('tenant_id', $tenant->id)
            ->where('event_type', GreplioTrustEventType::FAILED)
            ->where('occurred_at', '>=', now()->subDays(7))
            ->orderByDesc('id')
            ->first();
        if ($failedAutonomy !== null) {
            $secondary->push([
                'type' => 'autonomy_exception',
                'title' => __('Automatic action needs attention'),
                'detail' => str_replace('_', ' ', (string) $failedAutonomy->action_type),
                'location_id' => $failedAutonomy->location_id,
            ]);
        }

        return [
            'priority' => $nba['winner'],
            'secondary' => $secondary->unique('title')->take(self::MAX_SECONDARY)->values()->all(),
            'handling' => [
                'scheduled_internal_actions' => ReputationTask::query()->where('tenant_id', $tenant->id)->where('source', 'business_issue')->whereIn('status', ['open', 'in_progress'])->count(),
                'campaigns_processing' => ReviewRequestCampaign::query()->where('tenant_id', $tenant->id)->whereIn('status', ['sending', 'scheduled'])->count(),
                'issues_monitored' => BusinessIssue::query()->where('tenant_id', $tenant->id)->whereIn('status', ['monitoring', 'improving'])->count(),
                'background_checks' => 4,
            ],
        ];
    }
}
