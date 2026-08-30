<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use Illuminate\Console\Command;

/**
 * Controlled Step 3B.1 preparation command (DEV pilot / future job reuse).
 *
 * Explicit tenant scoping is required; this command never processes every
 * tenant unexpectedly. It only prepares LOCAL Google Post drafts through
 * GoogleContentManagerPreparationService. It never publishes, never calls
 * image AI, and never schedules recurring work.
 */
class GreplioContentManagerPrepareCommand extends Command
{
    protected $signature = 'greplio:content-manager:prepare
        {--tenant= : Tenant UUID to scope preparation to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}
        {--location-id= : Single location id to prepare (optional)}
        {--dry-run : Print eligibility without making any AI call or write}
        {--limit=2 : Maximum eligible locations to prepare this run}';

    protected $description = 'Prepare local Google post copy for eligible locations (Step 3B.1, no publish, no image)';

    public function handle(GoogleContentManagerPreparationService $preparation): int
    {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $locationQuery = Location::query()->where('tenant_id', $tenant->id);
        if ($this->option('location-id') !== null) {
            $locationQuery->where('id', (int) $this->option('location-id'));
        }

        $locationIds = $locationQuery->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
        if ($locationIds === []) {
            $this->info('No locations in scope.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $result = $preparation->prepareForLocations($tenant, $locationIds, $limit, $dryRun);

        $this->line($dryRun ? 'PRE-FLIGHT (dry run, no AI call):' : 'PREPARATION RUN:');

        foreach ($result['results'] as $row) {
            $this->line(sprintf(
                '[%s] %s (id %d) %s',
                strtoupper((string) ($row['status_label'] ?? $row['status'])),
                $row['location_name'],
                $row['location_id'],
                $this->rowDetail($row),
            ));
        }

        $counts = $result['counts'];
        $this->line(sprintf(
            'PREPARED: %d · SKIPPED: %d · BLOCKED: %d · FAILED: %d',
            $counts['prepared'],
            $counts['skipped'],
            $counts['blocked'],
            $counts['failed'],
        ));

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
    private function rowDetail(array $row): string
    {
        if (($row['status_label'] ?? null) === 'would_prepare' || ($row['status'] ?? null) === 'prepared') {
            $detail = sprintf(
                'candidate #%s (%s) "%s" · language %s',
                $row['candidate_id'] ?? '?',
                $row['candidate_type'] ?? '?',
                $row['candidate_title'] ?? '?',
                $row['language'] ?? '?',
            );

            if (($row['status'] ?? null) === 'prepared' && isset($row['post_id'])) {
                $detail .= sprintf(' · post #%d', $row['post_id']);
            }

            return $detail;
        }

        if (isset($row['reason'])) {
            return 'reason: '.$row['reason'];
        }

        return '';
    }
}
