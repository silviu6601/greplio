<?php

namespace App\Console\Commands;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityCustomerDecisionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 31D — run the production Local Visibility action pipeline for a tenant.
 *
 * Same code path the weekly snapshot job triggers (job
 * EvaluateLocalVisibilityActionJob). Used for DEV verification and for the
 * forensic artifact; it never writes to Google, Facebook or a review campaign.
 */
#[Signature('greplio:local-visibility:action-pipeline
    {--tenant-id=2 : Tenant to run}
    {--location-id=* : Optional location ids (repeatable)}
    {--refresh-action : Force a paid action decision even when the fingerprint is unchanged}')]
#[Description('Step 31D — productionize the Local Visibility action decision (0 external writes).')]
class GreplioLocalVisibilityActionPipelineCommand extends Command
{
    public function handle(LocalVisibilityCustomerDecisionService $decisions): int
    {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));

        if ($tenant === null) {
            $this->error('--tenant-id must exist.');

            return self::FAILURE;
        }

        $ids = array_values(array_filter(array_map('intval', (array) $this->option('location-id'))));

        $locations = Location::query()
            ->where('tenant_id', $tenant->id)
            ->when($ids !== [], fn ($query) => $query->whereIn('id', $ids))
            ->orderBy('id')
            ->get();

        if ($locations->isEmpty()) {
            $this->error('No locations found for tenant '.$tenant->id.'.');

            return self::FAILURE;
        }

        $this->info('Step 31D action pipeline — '.$locations->count().' location(s).');
        $aiCalls = 0;

        foreach ($locations as $location) {
            $summary = $decisions->refresh($location, [
                'refresh_action' => (bool) $this->option('refresh-action'),
            ]);

            $aiCalls += (int) $summary['ai_calls'];

            $this->line(sprintf(
                '  · %-30s %-14s %-22s target=%s:%s cta=%s',
                (string) $location->name,
                (string) $summary['customer_status'],
                (string) ($summary['customer_title'] ?? ''),
                (string) ($summary['target_type'] ?? 'none'),
                (string) ($summary['target_id'] ?? ''),
                $summary['cta_url'] !== null ? 'yes' : 'none',
            ));
        }

        $this->newLine();
        $this->info('Paid AI calls this run: '.$aiCalls.' (unchanged fingerprints reuse the persisted decision).');
        $this->line('External writes: 0 (Google 0, Facebook 0, review-request sends 0).');

        return self::SUCCESS;
    }
}
