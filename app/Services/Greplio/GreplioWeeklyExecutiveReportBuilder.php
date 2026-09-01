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
    public function build(Tenant $tenant, User $user, string $periodType = 'week'): array
    {
        $periodDays = $periodType === 'month' ? 30 : 7;
        $hqPeriod = $periodType === 'month' ? '30d' : '7d';
        $hq = $this->hq->intelligenceFor($tenant, $user, $hqPeriod);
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
            'needs_you' => [
                'priority' => $hq['needs_you']['priority'] ?? null,
                'secondary' => array_slice($hq['needs_you']['secondary'] ?? [], 0, 5),
                'handling' => $hq['needs_you']['handling'] ?? [],
            ],
            'operations' => $hq['operations'] ?? [],
            'portfolio' => $hq['go_live'] ?? [],
            'operating_cycle' => $hq['operating_cycle'] ?? [],
            'reputation_across_sources' => $hq['multi_source'] ?? [],
            'competitive_growth' => $hq['competitive_growth'] ?? [],
            'outcomes_and_learning' => $hq['outcomes_and_learning'] ?? [],
        ];

        $recommendedActions = collect($hq['priority_locations'])
            ->map(fn (array $row): array => [
                'location' => $row['location_name'],
                'reason' => $row['primary_reason'],
                'deep_link' => $row['deep_link'],
            ])
            ->values()
            ->all();

        $growth = $hq['review_growth'] ?? [];
        $growthLine = sprintf(
            ' Review growth: %d campaign(s) awaiting approval, %d eligible recipient(s), %d request(s) sent in the last 30 days, %d link click(s).',
            (int) ($growth['campaigns_awaiting_approval'] ?? 0),
            (int) ($growth['eligible_review_request_recipients'] ?? 0),
            (int) ($growth['requests_sent_30d'] ?? 0),
            (int) ($growth['link_clicks_30d'] ?? 0),
        );

        $summary = $hq['executive_summary'].($winner !== null ? ' Priority: '.$winner['title'].' ('.$winner['target_location_name'].').' : '').$growthLine;
        $handling = $hq['needs_you']['handling'] ?? [];
        $summary .= sprintf(
            ' Greplio handled: %d internal action(s) tracked, %d campaign(s) processing, %d issue(s) monitored. Needs you: %d item(s).',
            (int) ($handling['scheduled_internal_actions'] ?? 0),
            (int) ($handling['campaigns_processing'] ?? 0),
            (int) ($handling['issues_monitored'] ?? 0),
            count($hq['needs_you']['secondary'] ?? []),
        );

        $report = WeeklyReport::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', $periodType)
            ->where('location_scope', 'all')
            ->where('location_scope_key', 'all')
            ->whereDate('period_start', now()->subDays($periodDays)->toDateString())
            ->first();

        $attributes = [
            'period_start' => now()->subDays($periodDays)->startOfDay(),
            'period_end' => now()->endOfDay(),
            'location_ids' => collect($hq['locations'])->pluck('location_id')->values()->all(),
            'summary_text' => $summary,
            'metrics' => $metrics,
            'recommended_actions' => $recommendedActions,
            'generated_at' => now(),
        ];

        $report = $report === null
            ? WeeklyReport::query()->create([
                'tenant_id' => $tenant->id,
                'period_type' => $periodType,
                'location_scope' => 'all',
                'location_scope_key' => 'all',
                ...$attributes,
            ])
            : tap($report)->update($attributes);

        $previewUrl = WeeklyReportResource::getUrl('view', ['record' => $report], true, 'dashboard', tenant: $tenant);

        return ['report' => $report, 'preview_url' => $previewUrl];
    }
}
