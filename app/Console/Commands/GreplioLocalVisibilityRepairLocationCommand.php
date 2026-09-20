<?php

namespace App\Console\Commands;

use App\Dto\LocalVisibilityOrigin;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityLocationTruthService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityMarketReferenceService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityScanService;
use App\Services\Greplio\LocalVisibility\LocationVisibilityTermService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 31B.1 — repair one location whose measurements were taken against the
 * wrong market.
 *
 * It never touches Google: it invalidates the wrong-market observations (kept
 * as audit history), deactivates the searches built on the wrong city,
 * regenerates grounded searches from the trusted geography and re-measures the
 * approved two views. Nothing happens unless the location is in CONFLICT and
 * the trusted geography is known.
 */
#[Signature('greplio:local-visibility:repair-location
    {--tenant-id=2 : Tenant id}
    {--location-id= : Location id to repair}')]
#[Description('Step 31B.1 — boundedly repair wrong-market Local Visibility data for one location.')]
class GreplioLocalVisibilityRepairLocationCommand extends Command
{
    public function handle(
        LocalVisibilityLocationTruthService $truth,
        LocalVisibilityScanService $scanService,
        LocalVisibilityMarketReferenceService $marketReference,
    ): int {
        $tenant = Tenant::query()->find((int) $this->option('tenant-id'));
        $location = Location::query()
            ->where('tenant_id', $tenant?->id)
            ->whereKey((int) $this->option('location-id'))
            ->first();

        if ($tenant === null || $location === null) {
            $this->error('Provide a valid --tenant-id and --location-id.');

            return self::FAILURE;
        }

        $state = $truth->forLocation($location);
        $oldTerms = LocationVisibilityTerm::query()
            ->where('location_id', $location->id)
            ->where('is_active', true)
            ->pluck('term')
            ->all();

        $this->line('location_truth_state: '.$state['state']);
        $this->line('trusted_city: '.(string) ($state['trusted_city'] ?? '-'));

        if ($state['state'] === LocalVisibilityLocationTruthService::STATE_TRUSTED) {
            $this->line('nothing to repair: the measurement geography is already trusted.');

            return self::SUCCESS;
        }

        if ($state['state'] !== LocalVisibilityLocationTruthService::STATE_CONFLICT) {
            $this->line('repair_skipped: trusted geography is not established ('.$state['reason'].').');

            return self::SUCCESS;
        }

        /*
         * 0. Establish the trusted geography on Greplio's own record. The
         * verified Google profile address is authoritative; this corrects
         * Greplio's stale city field (never the Google profile itself).
         */
        $correction = null;

        if (filled($state['verified_city_display']) && filled($state['trusted_city'])) {
            $correction = ['from' => $location->city, 'to' => $state['verified_city_display']];
            $location->forceFill(['city' => $state['verified_city_display']])->save();
            $location->refresh();
            $state = $truth->forLocation($location);
            $this->line('location_city_corrected: '.json_encode($correction));
        }

        /* 1. Exclude wrong-market observations from the canonical dataset. */
        $wrongSnapshotIds = $truth->wrongMarketSnapshotIds($location, (string) $state['trusted_city']);
        $invalidated = LocationVisibilitySnapshot::query()
            ->whereIn('id', $wrongSnapshotIds)
            ->update([
                'invalidated_at' => now(),
                'invalidated_reason' => 'wrong_market_measurement:'.$state['reason'],
                'updated_at' => now(),
            ]);

        /* 2. Retire the searches built on the wrong city. */
        $retiredTerms = LocationVisibilityTerm::query()
            ->where('location_id', $location->id)
            ->where('is_active', true)
            ->whereIn('id', LocationVisibilitySnapshot::query()
                ->whereIn('id', $wrongSnapshotIds)
                ->pluck('tracked_term_id')
                ->filter()
                ->all())
            ->update(['is_active' => false, 'updated_at' => now()]);

        /* 3. Regenerate grounded searches from the trusted geography. */
        $terms = app(LocationVisibilityTermService::class)
            ->ensureDerivedTerms($location, (int) config('services.greplio.local_visibility.max_terms_per_location', 3));

        $newTerms = $terms->pluck('term')->all();
        $calls = 0;
        $cost = 0.0;

        /* 4. Bounded two-view measurement in the trusted market. */
        foreach ([
            'near-premises' => LocalVisibilityOrigin::nearPremises(
                (float) $location->latitude,
                (float) $location->longitude,
                (string) config('services.greplio.local_visibility.maps_live_zoom', '14z'),
            ),
            'market-reference' => $marketReference->resolveFor($location),
        ] as $role => $origin) {
            if ($origin === null || $terms->isEmpty()) {
                continue;
            }

            $before = LocationVisibilitySnapshot::query()->max('id') ?? 0;

            try {
                $scanService->scan($tenant, $location, $terms->pluck('term')->all(), $terms->count(), false, $origin);
            } catch (\Throwable $exception) {
                $this->warn($role.' measurement failed: '.$exception->getMessage());

                continue;
            }

            $created = LocationVisibilitySnapshot::query()
                ->where('location_id', $location->id)
                ->where('id', '>', $before)
                ->get();

            $calls += $created->count();
            $cost += (float) $created->sum('provider_cost');
        }

        $this->line('old_searches: '.json_encode($oldTerms));
        $this->line('new_searches: '.json_encode($newTerms));
        $this->line('old_market: '.(string) $state['stored_city']);
        $this->line('new_market: '.(string) $state['trusted_city']);
        $this->line('invalidated_observations: '.$invalidated.' (retired searches: '.$retiredTerms.')');
        $this->line('new_provider_calls: '.$calls);
        $this->line('new_provider_cost_usd: '.round($cost, 4));

        return self::SUCCESS;
    }
}
