<?php

namespace App\Console\Commands;

use App\Models\LocationSeoEventOpportunity;
use App\Services\Greplio\LocationSeoEventOpportunityBusinessFitService;
use App\Services\Greplio\LocationSeoEventOpportunityQualityService;
use App\Services\Greplio\LocationSeoEventOpportunityService;
use Illuminate\Console\Command;

class GreplioReclassifyEventOpportunitiesCommand extends Command
{
    protected $signature = 'greplio:reclassify-event-opportunities
        {--tenant= : Tenant id (required)}
        {--dry-run : Preview only, do not update}';

    protected $description = 'Reclassify all Location SEO event opportunities with updated quality scoring and owner actions.';

    public function handle(
        LocationSeoEventOpportunityQualityService $qualityService,
        LocationSeoEventOpportunityBusinessFitService $fitService,
        LocationSeoEventOpportunityService $opportunityService,
    ): int {
        $tenantId = (int) $this->option('tenant');
        if ($tenantId <= 0) {
            $this->error('Provide a valid --tenant id.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $opportunities = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->with('suggestions')
            ->get();

        $this->info("Processing {$opportunities->count()} opportunities for tenant {$tenantId}...");

        if ($dryRun) {
            $this->warn('DRY RUN — no changes will be persisted.');
        }

        $reclassified = 0;
        $sourceDraftCheck = 0;
        $specificEvents = 0;
        $sourcePages = 0;
        $changedOwnerAction = 0;

        foreach ($opportunities as $opportunity) {
            $classification = $qualityService->classify($opportunity);
            $fitResult = $fitService->classify($opportunity);
            $newRecordType = $qualityService->eventRecordType($classification['opportunity_kind'], $opportunity);
            $newOwnerAction = $fitService->ownerActionWithKind($fitResult['business_fit'], $classification['actionability'], $classification['opportunity_kind']);
            // Temporarily set the new record type so ownerActionV2 uses the corrected classification
            $opportunity->event_record_type = $newRecordType;
            $opportunity->opportunity_kind = $classification['opportunity_kind'];
            $newOwnerActionV2 = $fitService->ownerActionV2($opportunity, $fitResult);
            $newOwnerExplanation = $fitService->ownerExplanation($opportunity, $fitResult);
            $newOwnerNextStep = $fitService->ownerNextStep($newOwnerAction);

            $changed = false;
            if ($opportunity->event_record_type !== $newRecordType) {
                $changed = true;
            }
            if ($opportunity->opportunity_kind !== $classification['opportunity_kind']) {
                $changed = true;
            }
            if ($opportunity->actionability !== $classification['actionability']) {
                $changed = true;
            }
            if ($opportunity->owner_action_v2 !== $newOwnerActionV2) {
                $changed = true;
                $changedOwnerAction++;
            }
            if ($opportunity->owner_explanation !== $newOwnerExplanation) {
                $changed = true;
            }

            if ($newRecordType === 'specific_event') {
                $specificEvents++;
            }
            if ($newRecordType === 'event_source_page') {
                $sourcePages++;
            }
            if ($newOwnerActionV2 === 'source_draft_needs_verification') {
                $sourceDraftCheck++;
            }

            if ($dryRun) {
                if ($changed) {
                    $this->line("  #{$opportunity->id} {$opportunity->title} → rec_type:{$newRecordType} action:{$newOwnerActionV2}");
                }

                continue;
            }

            $opportunity->forceFill([
                'event_record_type' => $newRecordType,
                'opportunity_kind' => $classification['opportunity_kind'],
                'actionability' => $classification['actionability'],
                'quality_flags' => $classification['quality_flags'],
                'quality_score' => $classification['quality_score'],
                'actionability_score' => $classification['actionability_score'],
                'verification_required' => $classification['verification_required'],
                'owner_action' => $newOwnerAction,
                'owner_action_v2' => $newOwnerActionV2,
                'owner_explanation' => $newOwnerExplanation,
                'owner_next_step' => $newOwnerNextStep,
            ])->save();

            if ($changed) {
                $reclassified++;
            }
        }

        $this->info(json_encode([
            'tenant_id' => $tenantId,
            'total' => $opportunities->count(),
            'reclassified' => $reclassified,
            'changed_owner_action' => $changedOwnerAction,
            'specific_events' => $specificEvents,
            'source_pages' => $sourcePages,
            'source_draft_needs_verification' => $sourceDraftCheck,
            'dry_run' => $dryRun,
        ], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
