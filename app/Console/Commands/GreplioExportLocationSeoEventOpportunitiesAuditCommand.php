<?php

namespace App\Console\Commands;

use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityAuditExportService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class GreplioExportLocationSeoEventOpportunitiesAuditCommand extends Command
{
    protected $signature = 'greplio:export-location-seo-event-opportunities-audit
        {--tenant= : Tenant id (required)}
        {--location= : Location id (optional)}
        {--status= : Filter by status (discovered, suggested, dismissed, used)}
        {--active-only : Only non-dismissed/non-used opportunities}
        {--include-generated-suggestions : Include opportunities with generated suggestions (default true)}
        {--limit= : Limit rows for sample export}
        {--output= : Output directory (default storage/app/greplio/exports)}';

    protected $description = 'Export Location SEO event opportunities audit ZIP for quality review.';

    public function handle(LocationSeoEventOpportunityAuditExportService $service): int
    {
        $tenantId = (int) $this->option('tenant');

        if ($tenantId <= 0) {
            $this->error('Provide a valid --tenant id.');

            return self::FAILURE;
        }

        $query = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->when(filled($this->option('location')), fn (Builder $q): Builder => $q->where('location_id', (int) $this->option('location')))
            ->when(filled($this->option('status')), fn (Builder $q): Builder => $q->where('status', $this->option('status')))
            ->when((bool) $this->option('active-only'), fn (Builder $q): Builder => $q->whereNotIn('status', ['dismissed', 'used']))
            ->with(['location', 'suggestions']);

        $outputDir = $this->option('output') ?: storage_path('app/greplio/exports');

        $opportunities = $query->orderBy('id')->get();

        if ($opportunities->isEmpty()) {
            $this->warn('No event opportunities found for the given filters.');

            return self::FAILURE;
        }

        $path = $service->export($opportunities, $tenantId, $outputDir, [
            'status' => $this->option('status'),
            'active_only' => (bool) $this->option('active-only'),
            'location_id' => $this->option('location'),
        ]);

        $this->info("Audit ZIP created: {$path}");

        $stats = [
            'total' => $opportunities->count(),
            'by_status' => $opportunities->groupBy('status')->map->count()->all(),
            'local_event_search' => $opportunities->where('source_type', 'local_event_search')->count(),
            'seasonal_calendar' => $opportunities->where('source_type', 'seasonal_calendar')->count(),
            'missing_date' => $opportunities->whereNull('event_date')->count(),
            'with_suggestions' => $opportunities->filter(fn ($o) => $o->suggestions->isNotEmpty())->count(),
        ];
        $this->line(json_encode($stats, JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
