<?php

namespace App\Services\Greplio;

use App\Constants\ReportLocationScope;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class HqReportLocationScopeService
{
    public function __construct(
        private LocationAccessService $locationAccessService,
        private ReputationReportService $reputationReportService,
    ) {}

    public function scopeQueryForViewer(Builder $query, User $user, Tenant $tenant): Builder
    {
        $query->where('tenant_id', $tenant->id);

        if ($this->locationAccessService->canViewAllLocations($user, $tenant)) {
            return $query;
        }

        $locationIds = $this->locationAccessService->accessibleLocationIds($user, $tenant);

        if ($locationIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use ($locationIds): void {
            $query->where('location_scope', ReportLocationScope::ALL);

            foreach ($locationIds as $locationId) {
                $query->orWhereJsonContains('location_ids', (int) $locationId);
            }
        });
    }

    public function reportForViewer(WeeklyReport $report, ?User $user, ?Tenant $tenant): WeeklyReport
    {
        if ($user === null || $tenant === null || (int) $report->tenant_id !== (int) $tenant->id) {
            return $report;
        }

        if ($this->locationAccessService->canViewAllLocations($user, $tenant)) {
            return $report;
        }

        $locationIds = $this->visibleLocationIds($report, $user, $tenant);
        $scope = $locationIds->count() === 1
            ? ReportLocationScope::SINGLE
            : ReportLocationScope::SELECTED;

        $metrics = $this->reputationReportService->metricsForLocations(
            $tenant,
            $report->period_start,
            $report->period_end,
            $locationIds->all(),
        );

        $scopedReport = clone $report;
        $scopedReport->setAttribute('location_scope', $scope);
        $scopedReport->setAttribute('location_ids', $locationIds->all());
        $scopedReport->setAttribute('metrics', $metrics);
        $scopedReport->setAttribute('summary_text', $this->reputationReportService->summaryTextForMetrics(
            $metrics,
            $report->period_type,
            $scope,
        ));
        $scopedReport->setAttribute('recommended_actions', $this->reputationReportService->recommendedActionsForMetrics($metrics));
        $scopedReport->setRelation('tenant', $report->tenant);

        return $scopedReport;
    }

    private function visibleLocationIds(WeeklyReport $report, User $user, Tenant $tenant): Collection
    {
        $accessibleLocationIds = $this->locationAccessService
            ->accessibleLocationIds($user, $tenant)
            ->map(fn (int|string $locationId): int => (int) $locationId);

        if ($accessibleLocationIds->isEmpty()) {
            return collect();
        }

        if ($report->location_scope === ReportLocationScope::ALL) {
            return $accessibleLocationIds->sort()->values();
        }

        return collect($report->location_ids ?? [])
            ->map(fn (int|string $locationId): int => (int) $locationId)
            ->intersect($accessibleLocationIds)
            ->sort()
            ->values();
    }
}
