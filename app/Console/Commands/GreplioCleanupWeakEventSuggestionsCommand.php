<?php

namespace App\Console\Commands;

use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoEventOpportunityQualityService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:cleanup-weak-event-suggestions {--tenant= : Tenant id (required)} {--dry-run : Preview only, do not update}')]
#[Description('Flag Location SEO suggestions generated from weak/source_page_only/outdated event opportunities.')]
class GreplioCleanupWeakEventSuggestionsCommand extends Command
{
    public function handle(LocationSeoEventOpportunityQualityService $qualityService): int
    {
        $tenantId = (int) $this->option('tenant');
        if ($tenantId <= 0) {
            $this->error('Provide a valid --tenant id.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $suggestions = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->whereNotNull('location_seo_event_opportunity_id')
            ->with('eventOpportunity')
            ->get();

        if ($suggestions->isEmpty()) {
            $this->warn('No suggestions with event opportunities found.');

            return self::FAILURE;
        }

        $flagged = 0;
        $alreadyFlagged = 0;

        $weakActionability = [
            LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY,
            LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED,
            LocationSeoEventOpportunityQualityService::ACTIONABILITY_WEAK,
        ];

        foreach ($suggestions as $suggestion) {
            $event = $suggestion->eventOpportunity;
            if ($event === null) {
                continue;
            }

            $classification = $qualityService->classify($event);

            if (! in_array($classification['actionability'], $weakActionability, true)) {
                continue;
            }

            $currentFlags = $suggestion->content_quality_flags ?? [];

            if (in_array('generated_from_weak_event_opportunity', $currentFlags, true)) {
                $alreadyFlagged++;

                continue;
            }

            // Do not destructively change completed/planned suggestions
            $isUserHandled = in_array($suggestion->status, ['completed', 'planned'], true);

            $newFlags = array_values(array_unique(array_merge($currentFlags, ['generated_from_weak_event_opportunity'])));

            $metadata = $suggestion->metadata ?? [];
            $metadata['source_event_actionability'] = $classification['actionability'];
            $metadata['source_event_opportunity_kind'] = $classification['opportunity_kind'];
            $metadata['source_event_quality_score'] = $classification['quality_score'];
            $metadata['source_event_quality_flags'] = $classification['quality_flags'];

            if ($dryRun) {
                $this->line("Would flag suggestion #{$suggestion->id} (status: {$suggestion->status}, event #{$event->id}, actionability: {$classification['actionability']})");
                $flagged++;

                continue;
            }

            $suggestion->forceFill([
                'content_quality_flags' => $newFlags,
                'metadata' => $metadata,
            ]);

            // Only change status if not user-handled and currently suggested
            if (! $isUserHandled && $suggestion->status === 'suggested') {
                $suggestion->status = 'needs_verification';
            }

            $suggestion->save();
            $flagged++;
        }

        $this->info(json_encode([
            'tenant_id' => $tenantId,
            'total_examined' => $suggestions->count(),
            'flagged' => $flagged,
            'already_flagged' => $alreadyFlagged,
            'dry_run' => $dryRun,
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
