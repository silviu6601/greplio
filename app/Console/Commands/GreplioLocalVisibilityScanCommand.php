<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Dto\LocalVisibilityOrigin;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use Illuminate\Console\Command;

/**
 * Step 4A — controlled local visibility scan (DEV pilot / explicit runs).
 *
 * Explicit tenant AND location scope are required. The command never scans
 * all tenants and never schedules recurring tracking. It only performs
 * bounded read-only provider searches (default max 3 tracked terms per
 * location) and stores append-only evidence.
 */
class GreplioLocalVisibilityScanCommand extends Command
{
    protected $signature = 'greplio:local-visibility:scan
        {--tenant= : Tenant UUID to scope the scan to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}
        {--location-id= : Single location id to scan (required)}
        {--term=* : Explicit grounded tracked term(s) for this scan (optional)}
        {--dry-run : Print preflight without any provider call or write}
        {--limit=5 : Maximum tracked terms to scan this run (hard cap 5)}
        {--origin=near-premises : Search origin role: near-premises|market-reference}';

    protected $description = 'Scan local Google Maps visibility for ONE tenant+location (Step 4A, read-only, no AI)';

    public function handle(LocalVisibilityScanService $scanService, LocalVisibilityMarketReferenceService $marketReferenceService): int
    {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $locationId = (int) $this->option('location-id');
        if ($locationId <= 0) {
            $this->error('Provide --location-id=<id>. A single explicit location is required for Step 4A.');

            return self::FAILURE;
        }

        /** @var Location|null $location */
        $location = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('id', $locationId)
            ->first();

        if ($location === null) {
            $this->error('Location not found in the given tenant scope.');

            return self::FAILURE;
        }

        if ($location->status !== LocationStatus::ACTIVE) {
            $this->warn('Location is not active; skipping scan (no provider call).');

            return self::SUCCESS;
        }

        if ($location->latitude === null || $location->longitude === null) {
            $this->error('Location has no usable coordinates; refusing an ungrounded search origin.');

            return self::FAILURE;
        }

        $origin = match ((string) $this->option('origin')) {
            'market-reference' => $marketReferenceService->resolveFor($location),
            'near-premises', 'near_premises', 'near-premise' => LocalVisibilityOrigin::nearPremises(
                (float) $location->latitude,
                (float) $location->longitude,
                (string) config('services.greplio.local_visibility.maps_live_zoom', '14z'),
            ),
            default => null,
        };

        if ($origin === null) {
            $this->error('No deterministic market reference is configured for this location; refusing an arbitrary origin.');

            return self::FAILURE;
        }

        $overrides = array_values(array_filter(array_map(
            fn (mixed $term): string => is_string($term) ? trim($term) : '',
            (array) $this->option('term'),
        )));
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $result = $scanService->scan($tenant, $location, $overrides, $limit, $dryRun, $origin);

        $this->line($dryRun ? 'PRE-FLIGHT (dry run, no provider call):' : 'LOCAL VISIBILITY SCAN:');
        $this->line(sprintf(
            'LOCATION: %s (id %d) · ORIGIN_ROLE: %s · ORIGIN: %s · TERMS_CHECKED: %d',
            $location->name,
            $location->id,
            $result['origin_role'],
            $result['origin_label'],
            $result['terms_checked'],
        ));

        foreach ($result['terms'] ?? [] as $row) {
            $this->line($this->rowLine($row));
        }

        $this->line(sprintf(
            'REQUESTS: %d · TARGET_FOUND: %d · TARGET_NOT_FOUND: %d · RESULTS_STORED: %d · FAILED: %d · SKIPPED: %d',
            $result['provider_requests'],
            $result['target_found_count'],
            $result['target_not_found_count'],
            $result['results_stored'],
            $result['failed'],
            $result['skipped'],
        ));
        $this->line(sprintf('TEXT_AI_CALLS: %d · IMAGE_AI_CALLS: %d', $result['text_ai_calls'], $result['image_ai_calls']));

        return self::SUCCESS;
    }

    private function resolveTenant(): ?Tenant
    {
        if (filled($this->option('tenant-id'))) {
            return Tenant::query()->find((int) $this->option('tenant-id'));
        }

        if (filled($this->option('tenant'))) {
            return Tenant::query()->where('uuid', (string) $this->option('tenant'))->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function rowLine(array $row): string
    {
        $term = (string) ($row['term'] ?? '');
        $status = strtoupper((string) ($row['status'] ?? $row['error_class'] ?? '?'));
        $target = $row['target_found'] === null
            ? 'preflight'
            : ($row['target_found'] ? 'FOUND@'.($row['target_position'] ?? '?') : 'NOT_FOUND');
        $extra = $row['match_method'] ?? null;
        $error = isset($row['error_summary']) ? ' · '.$row['error_summary'] : '';

        return sprintf('[%s] %s · %s%s%s', $status, $term, $target, $extra !== null ? ' · match: '.$extra : '', $error);
    }
}
