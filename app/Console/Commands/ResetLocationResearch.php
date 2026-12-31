<?php

namespace App\Console\Commands;

use App\Models\BusinessAction;
use App\Models\BusinessContentItem;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequest;
use App\Models\BusinessTwinRun;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\PhotoRequest;
use App\Models\ProspectReport;
use App\Models\ProviderPurchase;
use App\Models\WeeklyManagerCycle;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Archives the derived research and growth state of one connected location so the next analysis
 * starts from the business identity, not from earlier generated results.
 *
 * Preserved untouched: the Google connection, workspace membership, business facts, owner
 * confirmations and declines, profile snapshots and audits, reviews, provider cost records and AI
 * execution history. Audit trail rows (prospect reports, business assessments) are archived by
 * revoking public reuse, never deleted.
 */
class ResetLocationResearch extends Command
{
    protected $signature = 'greplio:reset-location-research {location : Location id to reset} {--force : Confirm the destructive reset}';

    protected $description = 'Clear the derived research and growth state for one location only, preserving identity, facts and audit history';

    public function handle(): int
    {
        $location = Location::query()->findOrFail((int) $this->argument('location'));

        $this->line('Resetting research state for location '.$location->id.' ('.$location->name.') in tenant '.$location->tenant_id.'.');

        if (! $this->option('force')) {
            $this->error('This clears derived research data. Re-run with --force after confirming the location id.');

            return self::FAILURE;
        }

        $this->reconcileProviderTasks($location);

        $before = $this->counts($location);
        $this->line('Before: '.json_encode($before, JSON_UNESCAPED_SLASHES));

        DB::transaction(function () use ($location): void {
            $this->archiveReports($location);
            $this->detachSource($location);
            $this->clearDerived($location);
        });

        $after = $this->counts($location);
        $this->line('After: '.json_encode($after, JSON_UNESCAPED_SLASHES));
        $this->line('Preserved: google_connection_status='.$location->fresh()->google_connection_status
            .', business_facts='.($after['business_facts'] ?? null)
            .', growth_opportunity_decisions='.($after['growth_opportunity_decisions'] ?? null));

        return self::SUCCESS;
    }

    /** @return array<string, int> */
    private function counts(Location $location): array
    {
        return [
            'growth_opportunities' => $location->growthOpportunities()->count(),
            'growth_opportunity_decisions' => $location->growthOpportunityDecisions()->count(),
            'business_actions' => $location->businessActions()->count(),
            'business_content_items' => $location->businessContentItems()->count(),
            'business_requests' => $location->businessRequests()->count(),
            'business_growth_plans' => $location->businessGrowthPlans()->count(),
            'weekly_manager_cycles' => $location->weeklyManagerCycles()->count(),
            'photo_requests' => $location->photoRequests()->count(),
            'business_facts' => $location->businessFacts()->count(),
            'source_report_fact' => BusinessFact::query()->whereBelongsTo($location)->where('key', 'intelligence.source_report')->whereNull('superseded_at')->count(),
            'analysis_fact' => BusinessFact::query()->whereBelongsTo($location)->where('key', 'intelligence.analysis')->whereNull('superseded_at')->count(),
        ];
    }

    private function reconcileProviderTasks(Location $location): void
    {
        $open = ProviderPurchase::query()
            ->whereIn('task_id', BusinessTwinRun::query()->where('location_id', $location->id)->pluck('provider_task_id')->filter())
            ->whereNotIn('status', ['completed', 'failed', 'cancelled'])
            ->count();

        if ($open > 0) {
            $this->warn('Found '.$open.' provider purchase(s) not yet settled. They are left untouched; reconcile them before starting a fresh paid run.');
        } else {
            $this->line('Provider purchase reconciliation: no outstanding paid tasks for this location.');
        }
    }

    private function archiveReports(Location $location): void
    {
        $placeId = data_get($location->profileSnapshots()->whereNotNull('normalized->metadata->placeId')->latest('captured_at')->first()?->normalized, 'metadata.placeId');

        if ($placeId === null) {
            $this->line('No Google place id is held for this location; no retained report was archived.');

            return;
        }

        $reports = ProspectReport::query()->where('place_id', $placeId)->whereNull('revoked_at')->get();

        foreach ($reports as $report) {
            $report->forceFill(['revoked_at' => now(), 'status' => 'revoked'])->save();
        }

        $this->line('Archived '.$reports->count().' retained report(s) for this business identity.');
    }

    private function detachSource(Location $location): void
    {
        foreach (['intelligence.source_report', 'intelligence.analysis'] as $key) {
            BusinessFact::query()->whereBelongsTo($location)->where('key', $key)->whereNull('superseded_at')
                ->update(['superseded_at' => now()]);
        }
    }

    private function clearDerived(Location $location): void
    {
        PhotoRequest::query()->where('location_id', $location->id)->delete();
        BusinessRequest::query()->where('location_id', $location->id)->delete();
        BusinessContentItem::query()->where('location_id', $location->id)->delete();
        BusinessAction::query()->where('location_id', $location->id)->delete();
        BusinessGrowthPlan::query()->where('location_id', $location->id)->delete();
        WeeklyManagerCycle::query()->where('location_id', $location->id)->delete();
        GrowthOpportunity::query()->where('location_id', $location->id)->delete();
    }
}
