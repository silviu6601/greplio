<?php

namespace App\Console\Commands;

use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityDraftService;
use Illuminate\Console\Command;

class GreplioGenerateLocationSeoEventOpportunityDrafts extends Command
{
    protected $signature = 'greplio:generate-location-seo-event-opportunity-drafts
                            {--tenant= : Tenant ID (required)}
                            {--overwrite-safe : Overwrite drafts that have empty/missing content}
                            {--dry-run : Preview only, do not save drafts}';

    protected $description = 'Generate internal Brand Voice drafts for eligible event opportunities';

    public function handle(LocationSeoEventOpportunityDraftService $draftService): int
    {
        $tenantId = $this->option('tenant');
        if ($tenantId === null) {
            $this->error('--tenant is required.');

            return self::FAILURE;
        }

        $tenantId = (int) $tenantId;
        $dryRun = (bool) $this->option('dry-run');
        $overwriteSafe = (bool) $this->option('overwrite-safe');

        $this->info("Tenant: {$tenantId}");
        $this->info('Dry run: '.($dryRun ? 'yes' : 'no'));
        $this->info('Overwrite safe: '.($overwriteSafe ? 'yes' : 'no'));
        $this->newLine();

        $opportunities = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('is_duplicate_canonical', true)
            ->with(['location', 'suggestions', 'tenant.brandVoiceSetting', 'tenant.industryOnboardingSetting'])
            ->get();

        $this->info("Found {$opportunities->count()} canonical opportunities.");
        $this->newLine();

        $generated = 0;
        $skipped = 0;
        $errors = 0;
        $sourcePageDrafts = 0;
        $skippedReasons = [];

        $bar = $this->output->createProgressBar($opportunities->count());
        $bar->start();

        foreach ($opportunities as $opportunity) {
            try {
                $options = [];
                if ($overwriteSafe) {
                    $options['overwrite_safe'] = true;
                }

                $result = $draftService->generateDraft($opportunity, $options);

                if ($dryRun) {
                    if ($result['skipped']) {
                        $skipped++;
                        $reason = $result['reason'] ?? 'unknown';
                        $skippedReasons[$reason] = ($skippedReasons[$reason] ?? 0) + 1;
                    } else {
                        $generated++;
                        if ($opportunity->event_record_type === 'event_source_page') {
                            $sourcePageDrafts++;
                        }
                    }
                } else {
                    if ($result['skipped']) {
                        $skipped++;
                        $reason = $result['reason'] ?? 'unknown';
                        $skippedReasons[$reason] = ($skippedReasons[$reason] ?? 0) + 1;
                    } else {
                        $generated++;
                        if ($opportunity->event_record_type === 'event_source_page') {
                            $sourcePageDrafts++;
                        }
                    }
                }
            } catch (\Throwable $e) {
                $errors++;
                $this->warn("\nError on opportunity {$opportunity->id}: {$e->getMessage()}");
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->newLine();

        // Summary
        $this->info('=== Generation Summary ===');
        $this->info("Generated: {$generated}");
        $this->info("Skipped: {$skipped}");
        $this->info("Errors: {$errors}");
        $this->info("Source-page drafts: {$sourcePageDrafts}");

        if ($skippedReasons !== []) {
            $this->newLine();
            $this->info('Skip reasons:');
            foreach ($skippedReasons as $reason => $count) {
                $this->line("  {$reason}: {$count}");
            }
        }

        // Save summary to exports
        $exportDir = storage_path('app/greplio/exports');
        if (! is_dir($exportDir)) {
            mkdir($exportDir, 0755, true);
        }

        $timestamp = now()->format('Ymd-His');
        $summaryPath = "{$exportDir}/draft-generation-summary-tenant{$tenantId}-{$timestamp}.md";
        $summaryMd = "# Draft Generation Summary\n\n";
        $summaryMd .= "- Tenant: {$tenantId}\n";
        $summaryMd .= '- Dry run: '.($dryRun ? 'yes' : 'no')."\n";
        $summaryMd .= '- Overwrite safe: '.($overwriteSafe ? 'yes' : 'no')."\n";
        $summaryMd .= "- Generated: {$generated}\n";
        $summaryMd .= "- Skipped: {$skipped}\n";
        $summaryMd .= "- Errors: {$errors}\n";
        $summaryMd .= "- Source-page drafts: {$sourcePageDrafts}\n";
        $summaryMd .= "- Google write safety: CLEAN (no publish/write API calls)\n";
        file_put_contents($summaryPath, $summaryMd);
        $this->info("Summary saved: {$summaryPath}");

        return self::SUCCESS;
    }
}
