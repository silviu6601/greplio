<?php

namespace App\Services\Greplio;

use App\Filament\Dashboard\Resources\WeeklyReports\WeeklyReportResource;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReport;

/**
 * Step 7A — real multi-location executive weekly report builder.
 *
 * Generates a concise report payload from the canonical HQ intelligence
 * (single priority engine). The report row is persisted through the EXISTING
 * WeeklyReport model and previewed through the existing Weekly Reports
 * resource; no email is sent by this builder.
 */
class GreplioWeeklyExecutiveReportBuilder
{
    public function __construct(
        private readonly GreplioHqIntelligenceService $hq,
    ) {}

    /**
     * @return array{report: WeeklyReport, preview_url: string}
     */
    public function build(Tenant $tenant, User $user): array
    {
        $hq = $this->hq->intelligenceFor($tenant, $user, '7d');
        $winner = $hq['canonical_nba'] ?? null;

        $metrics = [
            'locations_total' => $hq['total_locations'],
            'locations_needing_attention' => $hq['locations_needing_attention'],
            'priority_locations' => collect($hq['priority_locations'])->pluck('location_name')->values()->all(),
            'organization_issues' => collect($hq['organization_issues'])->map(fn (array $row): array => [
                'issue_type' => $row['issue_type'],
                'locations_affected' => $row['locations_affected'],
                'current' => $row['current_evidence_count'],
                'previous' => $row['previous_comparable_count'],
            ])->all(),
            'proof' => $hq['proof'],
            'review_growth' => $hq['review_growth'],
        ];

        $recommendedActions = collect($hq['priority_locations'])
            ->map(fn (array $row): array => [
                'location' => $row['location_name'],
                'reason' => $row['primary_reason'],
                'deep_link' => $row['deep_link'],
            ])
            ->values()
            ->all();

        $summary = $hq['executive_summary'].($winner !== null ? ' Priority: '.$winner['title'].' ('.$winner['target_location_name'].').' : '');

        $report = WeeklyReport::create([
            'tenant_id' => $tenant->id,
            'period_type' => 'week',
            'period_start' => now()->subDays(7)->startOfDay(),
            'period_end' => now()->endOfDay(),
            'location_scope' => 'all',
            'location_ids' => collect($hq['locations'])->pluck('location_id')->values()->all(),
            'location_scope_key' => 'all',
            'summary_text' => $summary,
            'metrics' => $metrics,
            'recommended_actions' => $recommendedActions,
            'generated_at' => now(),
        ]);

        $previewUrl = WeeklyReportResource::getUrl('view', ['record' => $report], true, 'dashboard', tenant: $tenant);

        return ['report' => $report, 'preview_url' => $previewUrl];
    }
}
