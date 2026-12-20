<?php

namespace App\Console\Commands;

use App\Models\ProspectReport;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\SearchIntelligenceService;
use Illuminate\Console\Command;

class ScanGeoRankings extends Command
{
    protected $signature = 'greplio:scan-geo-rankings
        {report : ProspectReport id}
        {--lat= : Center latitude (falls back to the stored business location)}
        {--lng= : Center longitude (falls back to the stored business location)}
        {--keyword= : Commercial Maps query (defaults to the first visibility query)}
        {--radius=1500 : Scan radius in meters}
        {--grid-size=10 : Full-grid side length (10 means a 100-point grid)}
        {--per-ring=4 : Points per ring}
        {--rings=1 : Number of rings}';

    protected $description = 'Run a bounded coordinate-level Maps ranking scan for a report';

    public function handle(GeographicRankingScanService $scan, SearchIntelligenceService $search): int
    {
        $report = ProspectReport::query()->findOrFail((int) $this->argument('report'));
        $business = is_array($report->business_snapshot) ? $report->business_snapshot : [];
        $latitude = $this->option('lat');
        $longitude = $this->option('lng');

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            $location = data_get($business, 'location', []);
            $latitude = data_get($location, 'latitude', data_get($location, 'lat'));
            $longitude = data_get($location, 'longitude', data_get($location, 'lng'));
        }

        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            $this->error('No center coordinates available. Provide --lat and --lng for a verified business.');

            return self::FAILURE;
        }

        $keyword = (string) ($this->option('keyword') ?: '');

        if ($keyword === '') {
            $keyword = (string) data_get($report->search_visibility, 'queries.0.query', '');
        }

        $context = $search->resolveContext($business['country_code'] ?? null, null, (string) ($business['address'] ?? ''), (string) ($business['address'] ?? ''), (float) $latitude, (float) $longitude);

        if ($keyword === '') {
            $keyword = trim((string) ($business['category'] ?? '').' '.($context['locality'] ?? ''));
        }

        if ($keyword === '') {
            $this->error('No keyword available for the scan.');

            return self::FAILURE;
        }

        $heatmap = $scan->scan(
            $keyword,
            (string) ($business['address'] ?? $keyword),
            [(float) $latitude, (float) $longitude],
            $business,
            $context['language'],
            (int) $this->option('radius'),
            (int) $this->option('per-ring'),
            (int) $this->option('rings'),
            depth: (int) config('services.prospect_intelligence.geo_scan_max_depth', 20),
            internalValidation: true,
            reference: 'geo-scan:report-'.$report->getKey().':'.now()->timestamp,
            country: $context['country'],
            gridColumns: (int) $this->option('grid-size'),
            gridRows: (int) $this->option('grid-size'),
        );
        $visibility = is_array($report->search_visibility) ? $report->search_visibility : [];
        $visibility['heatmap'] = $heatmap;
        $report->forceFill(['search_visibility' => $visibility])->save();

        $this->info(json_encode($heatmap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
