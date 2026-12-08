<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\Prospects\KeywordIntelligenceService;
use App\Services\Prospects\ManagementPlanService;
use App\Services\Prospects\ProspectBudgetService;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Console\Command;
use Throwable;

class BackfillReportIntelligence extends Command
{
    protected $signature = 'greplio:backfill-intelligence
        {--report= : Report id to backfill; otherwise all completed reports}
        {--search-demand : Fetch real country-level keyword demand where coordinates and budget allow}';

    protected $description = 'Backfill business-specific management plans and optional search demand for completed reports';

    public function handle(
        ManagementPlanService $plans,
        SearchIntelligenceService $searchIntelligence,
        KeywordIntelligenceService $keywordIntelligence,
        ProspectBudgetService $budgets,
    ): int {
        $query = ProspectReport::query()->whereIn('status', ['completed', 'completed_partial']);

        if ($id = $this->option('report')) {
            $query->whereKey((int) $id);
        }

        $updated = 0;

        foreach ($query->cursor() as $report) {
            $business = $this->business($report);
            $comparison = (array) ($report->competitor_comparison ?? []);
            $visibility = (array) ($report->search_visibility ?? []);
            $deterministic = ['opportunities' => (array) ($report->opportunities ?? [])];

            $report->forceFill([
                'management_plan' => $plans->build($business, $comparison, $visibility, $deterministic),
            ]);

            if ($this->option('search-demand')) {
                $report->forceFill([
                    'search_demand' => $this->searchDemand($report, $business, $searchIntelligence, $keywordIntelligence, $budgets),
                ]);
            }

            $report->save();
            $updated++;
        }

        $this->info("Backfilled {$updated} report(s).");

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function business(ProspectReport $report): array
    {
        $snapshot = $report->audit_mode === 'connected'
            ? ($report->business_snapshot ?? [])
            : ($report->business_snapshot ?? []);
        $profile = $report->audit_mode === 'connected' ? ($report->profile_snapshot ?? []) : [];

        return [
            'category' => $snapshot['category'] ?? $profile['primary_category']['displayName'] ?? null,
            'description' => $snapshot['description'] ?? $profile['description'] ?? null,
            'phone' => $snapshot['phone'] ?? $profile['primary_phone'] ?? null,
            'website' => $snapshot['website'] ?? $profile['website'] ?? null,
            'services' => $snapshot['services'] ?? $profile['service_items'] ?? [],
            'address' => $snapshot['address'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    private function searchDemand(
        ProspectReport $report,
        array $business,
        SearchIntelligenceService $searchIntelligence,
        KeywordIntelligenceService $keywordIntelligence,
        ProspectBudgetService $budgets,
    ): array {
        $profile = (array) ($report->profile_snapshot ?? []);
        $address = (array) data_get($profile, 'address', []);
        $context = $searchIntelligence->resolveContext(
            data_get($address, 'regionCode'),
            data_get($address, 'languageCode'),
            data_get($address, 'locality') ?: $report->address,
            (string) ($report->address ?? ''),
        );
        $reference = 'backfill-demand:'.$report->uuid;
        $estimate = (float) config('services.prospect_intelligence.estimated_keywords_cost_usd', 0.012)
            + (float) config('services.prospect_intelligence.estimated_ads_volume_cost_usd', 0.01);

        try {
            $budgets->reserve($estimate, $reference, internalValidation: true);
        } catch (Throwable $exception) {
            return [
                'scope' => 'Country-scoped Google keyword dataset; not local Maps demand.',
                'status' => 'unavailable',
                'keywords' => [],
                'limitations' => ['Keyword demand was not authorized: '.mb_substr($exception->getMessage(), 0, 180)],
            ];
        }

        try {
            return $keywordIntelligence->buildPortfolio(
                $business,
                $context['locality'],
                $context['country'],
                $context['language'],
                $reference,
            );
        } finally {
            $budgets->settle($reference, null);
        }
    }
}
