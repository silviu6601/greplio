<?php

namespace App\Services\Prospects;

use App\Constants\GoogleConnectionStatus;
use App\Constants\LocationAccessLevel;
use App\Models\FreeAuditConnection;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Facades\DB;

class FreeAuditClaimService
{
    public function __construct(
        private readonly LocationAccessService $access,
        private readonly ProspectReportService $reports,
        private readonly GoogleProfileReadService $profiles,
    ) {}

    /**
     * Claim a completed free-audit connection for the signed-up user.
     *
     * The pre-login free audit is anonymous. After registration we create (or
     * reuse) the tenant-scoped Location for that exact bundle.social team,
     * grant the owner manager access, and re-bind the stored growth
     * opportunities to the tenant and location.
     */
    public function claim(User $user, Tenant $tenant): Location
    {
        $conversion = session('free_audit_conversion');

        if (! is_array($conversion) || blank($conversion['connection_uuid'] ?? null)) {
            throw new ProspectIntelligenceException('conversion_missing', 'The free audit claim is no longer available.');
        }

        $connection = FreeAuditConnection::query()
            ->where('uuid', (string) $conversion['connection_uuid'])
            ->where('team_id', (string) ($conversion['team_id'] ?? ''))
            ->where('expires_at', '>', now())
            ->first();

        if (! $connection instanceof FreeAuditConnection) {
            throw new ProspectIntelligenceException('connection_expired', 'The Google connection expired. Please connect Google again.');
        }

        if (blank($connection->team_id) || blank($connection->selected_channel_id)) {
            throw new ProspectIntelligenceException('location_missing', 'Choose a Google location before continuing.');
        }

        return DB::transaction(function () use ($user, $tenant, $connection, $conversion): Location {
            $location = $tenant->locations()
                ->where('bundle_team_id', $connection->team_id)
                ->first();

            if ($location instanceof Location) {
                $this->guardExistingClaim($location, $connection);
            } else {
                $location = $tenant->locations()->create([
                    'name' => (string) ($connection->selected_channel_name ?: 'Google Business Profile'),
                    'bundle_team_id' => (string) $connection->team_id,
                    'google_location_id' => (string) $connection->selected_channel_id,
                    'google_location_name' => (string) ($connection->selected_channel_name ?: 'Google Business Profile'),
                    'google_location_address' => $connection->selected_channel_address,
                    'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
                    'google_connected_at' => now(),
                ]);
            }

            $this->access->assign($user, $location, LocationAccessLevel::MANAGER);

            $connection->forceFill([
                'tenant_id' => $tenant->getKey(),
                'location_id' => $location->getKey(),
                'claimed_business_name' => $location->name,
            ])->save();

            $report = $connection->reports()
                ->whereIn('status', ['completed', 'completed_partial'])
                ->latest('id')
                ->first();

            if ($report !== null) {
                $this->reports->refreshGrowthOpportunities(
                    $report,
                    $tenant->getKey(),
                    $location->getKey(),
                    (string) $connection->team_id,
                );
            }

            session()->put('free_audit_conversion', [
                ...$conversion,
                'tenant_uuid' => $tenant->uuid,
                'location_id' => $location->getKey(),
                'claimed_at' => now()->toIso8601String(),
            ]);

            try {
                $this->profiles->refresh($location);
            } catch (ProfileOptimizationException) {
                // The claim remains valid; the dashboard can retry the read.
            }

            return $location;
        });
    }

    private function guardExistingClaim(Location $location, FreeAuditConnection $connection): void
    {
        $alreadyClaimed = $connection->location_id !== null
            && (int) $connection->location_id === (int) $location->getKey();
        $sameChannel = (string) $location->google_location_id === (string) $connection->selected_channel_id;

        if (! $alreadyClaimed && ! $sameChannel) {
            throw new ProspectIntelligenceException('location_conflict', 'This Google team is already attached to a different location in this workspace.');
        }
    }
}
