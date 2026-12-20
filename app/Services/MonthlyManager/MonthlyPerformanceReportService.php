<?php

namespace App\Services\MonthlyManager;

use App\Models\Location;
use App\Models\ProspectReport;
use App\Models\WeeklyManagerCycle;
use App\Services\Prospects\LocalVisibilityService;
use Illuminate\Support\Carbon;

/**
 * Period-bound owner-facing monthly report.
 *
 * Only work that happened inside the requested month is counted. Prepared,
 * simulated and submitted-but-unverified actions are reported separately and
 * never folded into verified external work. Missing provider observations are
 * disclosed, never silently treated as a healthy or zero state.
 */
class MonthlyPerformanceReportService
{
    /**
     * @return array<string, mixed>
     */
    public function report(Location $location, ?Carbon $month = null): array
    {
        $month ??= now()->startOfMonth();
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();

        return [
            'period' => [
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
                'generated_at' => now()->toIso8601String(),
            ],
            'executive_summary' => $this->executiveSummary($location, $start, $end),
            'work_performed' => $this->workPerformed($location, $start, $end),
            'ranking' => $this->ranking($location),
            'reputation' => $this->reputation($location, $start, $end),
            'profile' => $this->profileActivity($location, $start, $end),
            'content' => $this->contentActivity($location, $start, $end),
            'next_month_focus' => app(MonthlyGrowthFocusService::class)->focus($location),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function executiveSummary(Location $location, Carbon $start, Carbon $end): array
    {
        $cycles = $this->cycles($location, $start, $end);
        $verified = $cycles->sum(fn (WeeklyManagerCycle $cycle): int => (int) data_get($cycle->summary, 'verified_external_this_week', 0));
        $attention = $cycles->pluck('summary.attention')->flatten()->unique()->values()->all();

        return [
            'weekly_cycles' => $cycles->count(),
            'verified_external_actions' => $verified,
            'outstanding_decisions' => count($attention),
            'attention' => array_slice($attention, 0, 6),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function workPerformed(Location $location, Carbon $start, Carbon $end): array
    {
        $counts = [
            'prepared' => 0,
            'awaiting_approval' => 0,
            'approved' => 0,
            'submitted_pending' => 0,
            'verified_external' => 0,
            'verified_simulated' => 0,
            'manual_handoff' => 0,
            'failed' => 0,
        ];
        $actions = $location->businessActions()
            ->where(function ($query) use ($start, $end): void {
                $query->whereBetween('verified_at', [$start, $end])
                    ->orWhereBetween('executed_at', [$start, $end])
                    ->orWhereBetween('authorized_at', [$start, $end]);
            })
            ->get(['status', 'execution_status']);

        foreach ($actions as $action) {
            $status = (string) $action->execution_status;
            $counts['verified_external'] += $status === 'applied_verified' ? 1 : 0;
            $counts['verified_simulated'] += $status === 'applied_verified_simulated' ? 1 : 0;
            $counts['submitted_pending'] += $status === 'submitted_awaiting_google_review' ? 1 : 0;
            $counts['manual_handoff'] += $status === 'manual_handoff_required' ? 1 : 0;
            $counts['failed'] += $status === 'failed' ? 1 : 0;
            $counts['awaiting_approval'] += $status === 'awaiting_approval' ? 1 : 0;
            $counts['approved'] += $status === 'approved' ? 1 : 0;
            $counts['prepared'] += $status === 'prepared' ? 1 : 0;
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ranking(Location $location): ?array
    {
        $report = $this->latestReport($location);

        if (! $report instanceof ProspectReport) {
            return null;
        }

        $metrics = app(LocalVisibilityService::class)->computeForReport($report);
        $perKeyword = app(LocalVisibilityService::class)->perKeywordRankings((array) $report->search_visibility);

        return [
            'report_uuid' => (string) $report->uuid,
            'observed_at' => $report->observed_at,
            'valid_observations' => $metrics['valid_observations'],
            'provider_failures' => $metrics['provider_failures'],
            'top_three_observations' => $metrics['top_three_observations'],
            'top_ten_observations' => $metrics['top_ten_observations'],
            'average_observed_rank' => $metrics['average_observed_rank'],
            'per_keyword' => $perKeyword,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reputation(Location $location, Carbon $start, Carbon $end): array
    {
        return [
            'new_reviews' => $location->businessReviews()->whereBetween('review_created_at', [$start, $end])->count(),
            'awaiting_reply' => $location->businessReviews()
                ->whereNull('owner_reply')
                ->whereNotNull('text')
                ->count(),
            'total_imported' => $location->businessReviews()->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profileActivity(Location $location, Carbon $start, Carbon $end): array
    {
        $guard = $location->profileGuardScans()->whereBetween('finished_at', [$start, $end])->latest('finished_at')->first();

        return [
            'guard_checks' => $location->profileGuardScans()->whereBetween('finished_at', [$start, $end])->count(),
            'latest_risk_level' => $guard?->risk_level,
            'unresolved_findings' => $guard?->resolutions
                ? collect((array) $guard->resolutions)->filter(fn ($resolution): bool => is_array($resolution) && ($resolution['status'] ?? null) === 'unresolved')->count()
                : 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentActivity(Location $location, Carbon $start, Carbon $end): array
    {
        $items = $location->businessContentItems()->whereBetween('created_at', [$start, $end])->get();

        return [
            'drafts_created' => $items->where('status', 'draft')->count(),
            'awaiting_approval' => $items->where('status', 'awaiting_approval')->count(),
            'approved' => $items->where('status', 'approved')->count(),
            'scheduled_internally' => $items->where('status', 'scheduled_internally')->count(),
        ];
    }

    /**
     * @return Collection<int, WeeklyManagerCycle>
     */
    private function cycles(Location $location, Carbon $start, Carbon $end): \Illuminate\Support\Collection
    {
        return $location->weeklyManagerCycles()->whereBetween('finished_at', [$start, $end])->get();
    }

    private function latestReport(Location $location): ?ProspectReport
    {
        return $location->growthOpportunities()
            ->whereNotNull('prospect_report_id')
            ->latest('generated_at')
            ->first()
            ?->prospectReport;
    }
}
