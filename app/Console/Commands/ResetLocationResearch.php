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
use App\Services\Prospects\ProspectReportAccessService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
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
    protected $signature = 'greplio:reset-location-research {location : Location id to reset} {--force : Confirm the destructive reset} {--dry-run : List what would be archived and cleared without changing anything}';

    protected $description = 'Clear the derived research and growth state for one location only, preserving identity, facts and audit history';

    public function handle(): int
    {
        $location = Location::query()->findOrFail((int) $this->argument('location'));

        $this->line('Resetting research state for location '.$location->id.' ('.$location->name.') in tenant '.$location->tenant_id.'.');

        if ($this->option('dry-run')) {
            $this->inventory($location);

            return self::SUCCESS;
        }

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

    /** Read-only inventory: what a reset would preserve, archive and clear, plus provider tasks. */
    private function inventory(Location $location): void
    {
        $placeId = $this->placeId($location);
        $this->line('Dry run: nothing was changed.');
        $this->line('Tenant and location: tenant='.$location->tenant_id.' location='.$location->id.' place_id='.($placeId ?? 'none').'.');
        $this->line('Would preserve: Google connection, workspace membership, '.$location->businessFacts()->count().' business facts, owner decisions, profile snapshots and audits, reviews, provider cost records and AI execution history.');
        $this->line('Would archive (revoke, never delete) '.$this->reportTargets($location)->count().' retained report(s) claimed by this tenant.');
        $this->line('Would clear: '.json_encode($this->counts($location), JSON_UNESCAPED_SLASHES).'.');
        $this->reconcileProviderTasks($location);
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
        $reportTasks = $this->placeId($location) === null ? 0 : ProviderPurchase::query()
            ->where('business', $this->placeId($location))
            ->where('endpoint', 'like', '%task_post')
            ->whereIn('status', ['submitted', 'failed', 'ambiguous'])
            ->count();

        if ($open > 0 || $reportTasks > 0) {
            $this->warn('Found '.$open.' twin provider task(s) and '.$reportTasks.' report-level Maps task(s) not yet settled. They are left untouched; reconcile them before starting a fresh paid run.');
        } else {
            $this->line('Provider purchase reconciliation: no outstanding paid tasks for this location.');
        }
    }

    private function archiveReports(Location $location): void
    {
        $placeId = $this->placeId($location);

        if ($placeId === null) {
            $this->line('No Google place id is held for this location; no retained report was archived.');

            return;
        }

        $reports = $this->reportTargets($location);

        foreach ($reports as $report) {
            $report->forceFill(['revoked_at' => now(), 'status' => 'revoked'])->save();
        }

        $this->line('Archived '.$reports->count().' retained report(s) for this business identity.');
    }

    /** Only reports this tenant actually relies on are archived; another tenant's evidence stays. */
    private function reportTargets(Location $location): Collection
    {
        $placeId = $this->placeId($location);
        if ($placeId === null) {
            return collect();
        }

        $access = app(ProspectReportAccessService::class);
        $claimed = $location->tenant?->users()->get()
            ->flatMap(fn ($user): Collection => $access->claimed($user))
            ->unique()
            ->all();
        $sourceIds = BusinessFact::query()->whereBelongsTo($location)
            ->whereIn('key', ['intelligence.source_report', 'intelligence.analysis'])
            ->whereNull('superseded_at')
            ->pluck('value')
            ->map(fn ($value): mixed => is_array($value) ? ($value['report_id'] ?? null) : null)
            ->filter()
            ->values()
            ->all();

        return ProspectReport::query()->where('place_id', $placeId)->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereIn('id', $claimed)
                ->orWhereIn('id', $sourceIds))
            ->get();
    }

    private function placeId(Location $location): ?string
    {
        $placeId = data_get($location->profileSnapshots()->whereNotNull('normalized->metadata->placeId')->latest('captured_at')->first()?->normalized, 'metadata.placeId');

        return is_string($placeId) && $placeId !== '' ? $placeId : null;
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
        GrowthOpportunity::query()->where('location_id', $location->id)->where('tenant_id', $location->tenant_id)->delete();
    }
}
