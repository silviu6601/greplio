<?php

namespace App\Console\Commands;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestionAuditExportService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class GreplioExportLocationSeoSuggestionsAuditCommand extends Command
{
    protected $signature = 'greplio:export-location-seo-suggestions-audit
        {--tenant= : Tenant id (required)}
        {--location-id= : Location id (optional)}
        {--active-only : Only active suggestions}
        {--output= : Output directory (default storage/app/greplio/exports)}';

    protected $description = 'Export location SEO suggestions audit ZIP for quality review.';

    public function handle(LocationSeoSuggestionAuditExportService $service): int
    {
        $tenantId = (int) $this->option('tenant');

        if ($tenantId <= 0) {
            $this->error('Provide a valid --tenant id.');

            return self::FAILURE;
        }

        $query = LocationSeoSuggestion::query()->where('tenant_id', $tenantId)
            ->when(filled($this->option('location-id')), fn (Builder $q): Builder => $q->where('location_id', (int) $this->option('location-id')))
            ->when((bool) $this->option('active-only'), fn (Builder $q): Builder => $q->whereIn('status', ['suggested', 'planned']))
            ->with(['location']);

        $outputDir = $this->option('output') ?: storage_path('app/greplio/exports');
        $suggestions = $query->get();

        if ($suggestions->isEmpty()) {
            $this->warn('No suggestions found for the given filters.');

            return self::FAILURE;
        }

        $path = $service->export($suggestions, $tenantId, $outputDir, [
            'active_only' => (bool) $this->option('active-only'),
            'location_id' => $this->option('location-id'),
        ]);

        $this->info("Audit ZIP created: {$path}");

        $stats = [
            'total' => $suggestions->count(),
            'openai' => $suggestions->where('ai_provider', 'openai_location_seo_v1')->count(),
            'fallback' => $suggestions->where('ai_provider', 'rule_based_fallback')->count(),
            'rule_based' => $suggestions->where('ai_provider', 'rule_based')->count(),
        ];
        $this->line(json_encode($stats, JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
