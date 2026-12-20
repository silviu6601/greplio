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
            'ranking' => $this->ranking($location, $end),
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
        $work = $this->workPerformed($location, $start, $end)['period_events'];
        $attention = $cycles->pluck('summary.attention')->flatten()->unique()->values()->all();

        return [
            'weekly_cycles' => $cycles->count(),
            'verified_external_actions' => $work['verified_external'],
            'verified_simulated_actions' => $work['verified_simulated'],
            'prepared_actions' => $work['prepared'],
            'outstanding_decisions' => count($attention),
            'attention' => array_slice($attention, 0, 6),
        ];
    }

    /**
     * Immutable lifecycle events attributed by the timestamp of the event
     * itself. A later verification is never moved back into the month of an
     * earlier preparation or approval, and a prepared-but-unapproved action is
     * still reported for the month it was actually prepared.
     *
     * @return array<string, mixed>
     */
    private function workPerformed(Location $location, Carbon $start, Carbon $end): array
    {
        $counts = [
            'prepared' => 0,
            'approved' => 0,
            'submitted' => 0,
            'verified_external' => 0,
            'verified_simulated' => 0,
            'failed' => 0,
        ];
        $actions = $location->businessActions()
            ->where(function ($query) use ($start, $end): void {
                $query->whereBetween('created_at', [$start, $end])
                    ->orWhereBetween('authorized_at', [$start, $end])
                    ->orWhereBetween('executed_at', [$start, $end])
                    ->orWhereBetween('verified_at', [$start, $end]);
            })
            ->get(['status', 'execution_status', 'created_at', 'authorized_at', 'executed_at', 'verified_at', 'updated_at']);

        foreach ($actions as $action) {
            if ($this->inPeriod($action->created_at, $start, $end)) {
                $counts['prepared']++;
            }

            if ($this->inPeriod($action->authorized_at, $start, $end)) {
                $counts['approved']++;
            }

            if ($this->inPeriod($action->executed_at, $start, $end)) {
                $counts['submitted']++;
            }

            $status = (string) $action->execution_status;

            if ($this->inPeriod($action->verified_at, $start, $end) && $status === 'applied_verified') {
                $counts['verified_external']++;
            }

            if ($this->inPeriod($action->verified_at, $start, $end) && $status === 'applied_verified_simulated') {
                $counts['verified_simulated']++;
            }

            if ($status === 'failed' && $this->inPeriod($action->executed_at ?? $action->updated_at, $start, $end)) {
                $counts['failed']++;
            }
        }

        $outstanding = $location->businessActions()
            ->whereIn('execution_status', ['awaiting_approval', 'approved', 'submitted_awaiting_google_review', 'manual_handoff_required', 'prepared'])
            ->get(['execution_status']);

        return [
            'period_events' => $counts,
            'current_outstanding' => [
                'prepared' => $outstanding->where('execution_status', 'prepared')->count(),
                'awaiting_approval' => $outstanding->where('execution_status', 'awaiting_approval')->count(),
                'approved' => $outstanding->where('execution_status', 'approved')->count(),
                'submitted_pending' => $outstanding->where('execution_status', 'submitted_awaiting_google_review')->count(),
                'manual_handoff' => $outstanding->where('execution_status', 'manual_handoff_required')->count(),
            ],
        ];
    }

    private function inPeriod(mixed $timestamp, Carbon $start, Carbon $end): bool
    {
        if (! $timestamp instanceof \DateTimeInterface) {
            return false;
        }

        $time = Carbon::instance($timestamp);

        return $time->between($start, $end);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function ranking(Location $location, Carbon $end): ?array
    {
        $report = $this->latestReport($location, $end);

        if (! $report instanceof ProspectReport) {
            return null;
        }

        $visibilityService = app(LocalVisibilityService::class);
        $authoritative = $visibilityService->authoritativeScans((array) $report->search_visibility);
        $asOf = array_values(array_filter(
            $authoritative['current'],
            fn (array $scan): bool => ($scan['observed_at'] ?? '') !== ''
                && Carbon::parse((string) $scan['observed_at'])->lte($end),
        ));
        $scans = $asOf === [] ? $visibilityService->headlineScans($report) : $asOf;
        $metrics = $visibilityService->computeForScans($scans);
        $perKeyword = $visibilityService->perKeywordRankings((array) $report->search_visibility, $scans);

        return [
            'report_uuid' => (string) $report->uuid,
            'as_of' => collect($scans)->pluck('observed_at')->filter()->max() ?? $report->observed_at,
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

    private function latestReport(Location $location, ?Carbon $asOf = null): ?ProspectReport
    {
        $query = $location->growthOpportunities()
            ->whereNotNull('prospect_report_id')
            ->latest('generated_at');

        if ($asOf instanceof Carbon) {
            $query->where('generated_at', '<=', $asOf);
        }

        return $query->first()?->prospectReport;
    }
}
