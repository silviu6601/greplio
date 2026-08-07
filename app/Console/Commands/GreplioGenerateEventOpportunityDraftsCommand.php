<?php

namespace App\Console\Commands;

use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityDraftService;
use Illuminate\Console\Command;

class GreplioGenerateEventOpportunityDraftsCommand extends Command
{
    protected $signature = 'greplio:generate-location-seo-event-opportunity-drafts
        {--tenant= : Tenant id (required)}
        {--location= : Optional location id}
        {--only-visible : Only generate for default-queue-visible rows}
        {--limit= : Max rows to process}
        {--overwrite-safe : Replace existing drafts that are not completed/planned}
        {--force : Overwrite even user-handled drafts}
        {--dry-run : Preview only, do not persist}';

    protected $description = 'Generate internal Brand Voice drafts for eligible event opportunities. Never publishes to Google.';

    public function handle(LocationSeoEventOpportunityDraftService $draftService): int
    {
        $tenantId = (int) $this->option('tenant');
        if ($tenantId <= 0) {
            $this->error('Provide a valid --tenant id.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $overwriteSafe = (bool) $this->option('overwrite-safe');
        $force = (bool) $this->option('force');
        $onlyVisible = (bool) $this->option('only-visible');
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;

        $query = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->with(['location', 'suggestions']);

        if ($this->option('location')) {
            $query->where('location_id', (int) $this->option('location'));
        }

        if ($onlyVisible) {
            $query->where('default_queue_visible', true);
        }

        if ($limit !== null) {
            $query->limit($limit);
        }

        $query->orderBy('business_fit_score', 'desc');

        $opportunities = $query->get();

        $this->info("Processing {$opportunities->count()} opportunities for tenant {$tenantId}...");
        if ($dryRun) {
            $this->warn('DRY RUN — no changes will be persisted.');
        }

        $generated = 0;
        $skipped = 0;
        $sourcePageDrafts = 0;
        $specificDrafts = 0;

        $options = [
            'overwrite_safe' => $overwriteSafe || $force,
            'force' => $force,
        ];

        foreach ($opportunities as $opportunity) {
            if ($dryRun) {
                $result = $draftService->generateDraft($opportunity, $options);
                if ($result['skipped']) {
                    $skipped++;
                    $this->line("  SKIP #{$opportunity->id}: {$result['reason']}");
                } else {
                    $generated++;
                    if ($opportunity->event_record_type === 'event_source_page') {
                        $sourcePageDrafts++;
                    } else {
                        $specificDrafts++;
                    }
                    $this->line("  DRAFT #{$opportunity->id}: {$opportunity->title}");
                }

                continue;
            }

            $result = $draftService->generateDraft($opportunity, $options);
            if ($result['skipped']) {
                $skipped++;
            } else {
                $generated++;
                if ($opportunity->event_record_type === 'event_source_page') {
                    $sourcePageDrafts++;
                } else {
                    $specificDrafts++;
                }
            }
        }

        $this->info(json_encode([
            'tenant_id' => $tenantId,
            'total_processed' => $opportunities->count(),
            'generated' => $generated,
            'skipped' => $skipped,
            'source_page_drafts' => $sourcePageDrafts,
            'specific_drafts' => $specificDrafts,
            'dry_run' => $dryRun,
            'overwrite_safe' => $overwriteSafe,
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
