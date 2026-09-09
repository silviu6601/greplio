<?php

namespace App\Services\Greplio\CustomerSuccess;

use App\Constants\GreplioGoLiveState;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Portfolio\GreplioNeedsYouService;
use Carbon\CarbonImmutable;

/**
 * Step 22A — customer success loop COMPOSITION service.
 *
 * Answers WHAT CHANGED / WHAT MATTERS / WHAT GREPLIO PREPARED / NEEDS YOU /
 * WHAT HAPPENS NEXT by composing existing managers and persisted summaries.
 * It owns no jobs and replaces no managers. Pure reads.
 */
class GreplioCustomerSuccessLoopService
{
    public function __construct(
        private readonly GreplioCustomerLifecycleService $lifecycle,
        private readonly GreplioOperationalHealthService $operational,
        private readonly GreplioNeedsYouService $needsYou,
        private readonly GreplioStaleApprovalService $stale,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function stateFor(Tenant $tenant, User $user, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $lifecycle = $this->lifecycle->stateFor($tenant, $now);
        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->pluck('id')
            ->map(fn (int|string $id): int => (int) $id)
            ->values()
            ->all();

        $needsYou = $this->needsYou->summaryFor($tenant, $user);
        $operational = $this->operational->healthFor($tenant, $locationIds, $now);
        $attentionOperational = collect($operational['operational'])
            ->filter(fn (array $row): bool => in_array($row['state'], ['attention', 'critical'], true))
            ->values()
            ->all();
        $stale = $this->stale->staleItems($tenant, $locationIds, $now);
        $latestWeekly = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_WEEKLY)
            ->latest('generated_at')
            ->first();
        $firstMonth = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', GreplioCustomerSummaryService::KIND_FIRST_MONTH)
            ->latest('generated_at')
            ->first();

        return [
            'available' => (bool) $tenant->is_demo
                || in_array($tenant->go_live_state, [GreplioGoLiveState::LIVE, GreplioGoLiveState::LIVE_WITH_EXCEPTIONS], true),
            'lifecycle' => $lifecycle,
            'location_count' => count($locationIds),
            'single_location' => count($locationIds) === 1,
            'what_changed' => $this->whatChanged($latestWeekly),
            'what_greplio_prepared' => $this->preparedSummary($latestWeekly),
            'needs_you' => $needsYou,
            'stale_approvals' => $stale,
            'what_happens_next' => $needsYou['priority'] ?? null,
            'operational_health' => [
                'attention_items' => $attentionOperational,
                'ok' => $attentionOperational === [],
            ],
            'latest_weekly_brief' => $latestWeekly?->id !== null ? (int) $latestWeekly->id : null,
            'first_month_summary' => $firstMonth?->id !== null ? (int) $firstMonth->id : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function whatChanged(?WeeklyReport $brief): array
    {
        if ($brief === null) {
            return [];
        }
        /** @var array<string, mixed> $facts */
        $facts = $brief->facts ?? $brief->metrics ?? [];
        $rows = [];
        $changes = $facts['changes'] ?? [];
        if ((int) ($changes['important_new_reviews'] ?? 0) > 0) {
            $rows[] = ['label' => 'Important reviews', 'value' => (string) $changes['important_new_reviews']];
        }
        if ((int) ($changes['new_reviews'] ?? 0) > 0) {
            $rows[] = ['label' => 'New reviews', 'value' => (string) $changes['new_reviews']];
        }
        $prepared = $facts['prepared'] ?? [];
        if ((int) ($prepared['issues_resolved'] ?? 0) > 0) {
            $rows[] = ['label' => 'Issues resolved', 'value' => (string) $prepared['issues_resolved']];
        }

        return array_slice($rows, 0, 4);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function preparedSummary(?WeeklyReport $brief): array
    {
        if ($brief === null) {
            return [];
        }
        /** @var array<string, mixed> $facts */
        $facts = $brief->facts ?? $brief->metrics ?? [];
        $prepared = $facts['prepared'] ?? [];
        $rows = [];
        foreach ([
            'reply_drafts' => 'Reply drafts prepared',
            'google_post_drafts' => 'Google Posts prepared',
            'issues_found' => 'Issues found',
            'tasks_created' => 'Actions created',
            'replies_completed' => 'Replies approved',
            'tasks_completed' => 'Actions completed',
            'issues_resolved' => 'Issues resolved',
        ] as $key => $label) {
            $count = (int) ($prepared[$key] ?? 0);
            if ($count > 0) {
                $rows[] = ['label' => $label, 'value' => (string) $count];
            }
        }

        return $rows;
    }
}
