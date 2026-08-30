<?php

namespace App\Console\Commands;

use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerImagePreparationService;
use Illuminate\Console\Command;

/**
 * Controlled Step 3C.1 image preparation command (DEV pilot / future job
 * reuse). Explicit tenant scope required; never processes all tenants
 * accidentally. Reuses the existing OpenAI image pipeline and only attaches
 * images to existing manager-prepared drafts. Never uploads to Bundle, never
 * publishes, never schedules recurring work.
 */
class GreplioContentManagerPrepareImagesCommand extends Command
{
    protected $signature = 'greplio:content-manager:prepare-images
        {--tenant= : Tenant UUID to scope preparation to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}
        {--location-id= : Only posts for this location (optional)}
        {--post-id= : Single post id to prepare (optional)}
        {--dry-run : Print eligibility without making any AI call or write}
        {--limit=2 : Maximum eligible posts to prepare this run}';

    protected $description = 'Prepare images for existing manager-prepared Google post drafts (Step 3C.1, no Bundle upload, no publish)';

    public function handle(GoogleContentManagerImagePreparationService $preparation): int
    {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $query = LocationSeoSuggestion::query()->where('tenant_id', $tenant->id);
        if ($this->option('location-id') !== null) {
            $query->where('location_id', (int) $this->option('location-id'));
        }
        if ($this->option('post-id') !== null) {
            $query->where('id', (int) $this->option('post-id'));
        }

        $postIds = $query->pluck('id')->map(fn (mixed $id): int => (int) $id)->values()->all();
        if ($postIds === []) {
            $this->info('No posts in scope.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));
        $result = $preparation->prepareImagesForPosts($tenant, $postIds, $limit, $dryRun);

        $this->line($dryRun ? 'PRE-FLIGHT (dry run, no AI call):' : 'IMAGE PREPARATION RUN:');

        foreach ($result['results'] as $row) {
            $this->line(sprintf(
                '[%s] post #%d · %s %s',
                strtoupper((string) ($row['status_label'] ?? $row['status'])),
                $row['post_id'],
                $row['location_name'],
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
            return sprintf(
                'candidate #%s · direction: %s',
                $row['candidate_id'] ?? '?',
                $row['safe_visual_direction'] ?? $row['image_prompt_summary'] ?? '?',
            );
        }

        if (isset($row['reason'])) {
            return 'reason: '.$row['reason'];
        }

        return '';
    }
}
