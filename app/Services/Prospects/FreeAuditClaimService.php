<?php

namespace App\Services\Prospects;

use App\Constants\GoogleConnectionStatus;
use App\Constants\LocationAccessLevel;
use App\Jobs\PrepareConnectedLocation;
use App\Models\FreeAuditConnection;
use App\Models\Location;
use App\Models\ProspectReport;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class FreeAuditClaimService
{
    public function __construct(
        private readonly LocationAccessService $access,
        private readonly ProspectReportService $reports,
        private readonly GoogleProfileReadService $profiles,
    ) {}

    /**
     * Claim a completed anonymous free-audit connection for the signed-up user.
     *
     * The connection and its exact Google channel must match the conversion
     * session. The location is created (or reused) in an explicitly authorized
     * workspace, the owner is granted manager access, team-scoped decisions are
     * moved to the managed location, and the stored opportunities are re-bound.
     */
    public function claim(User $user, ?Tenant $tenant = null): Location
    {
        $conversion = $this->conversion();
        $tenant = $this->resolveTenant($user, $tenant);
        $connectionUuid = (string) ($conversion['connection_uuid'] ?? '');

        return Cache::lock('free-audit-claim:'.$connectionUuid, 30)->block(10, function () use ($user, $tenant, $conversion): Location {
            return DB::transaction(function () use ($user, $tenant, $conversion): Location {
                $connection = FreeAuditConnection::query()
                    ->where('uuid', (string) ($conversion['connection_uuid'] ?? ''))
                    ->lockForUpdate()
                    ->first();

                $this->assertClaimable($connection, $conversion, $tenant, $user);

                if ($connection->isClaimed()) {
                    $existing = $this->existingClaimedLocation($connection, $tenant);

                    if ($existing !== null) {
                        $this->rememberClaim($conversion, $existing);

                        return $existing;
                    }
                }

                $location = $this->resolveLocation($connection, $tenant);
                $this->access->assign($user, $location, LocationAccessLevel::MANAGER);

                $connection->forceFill([
                    'tenant_id' => $tenant->getKey(),
                    'location_id' => $location->getKey(),
                    'claimed_business_name' => $location->name,
                ])->save();

                $report = $this->completedReport($connection);

                if ($report !== null) {
                    $this->adoptDecisions($report, $connection, $location);
                    $this->reports->refreshGrowthOpportunities(
                        $report,
                        $tenant->getKey(),
                        $location->getKey(),
                        (string) $connection->team_id,
                    );
                }

                $this->rememberClaim($conversion, $location);
                $this->refreshProfile($location);
                PrepareConnectedLocation::dispatch((int) $location->getKey(), (int) $user->getKey())->afterCommit();

                return $location;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $conversion
     */
    private function assertClaimable(
        ?FreeAuditConnection $connection,
        array $conversion,
        Tenant $tenant,
        User $user,
    ): void {
        if (! $connection instanceof FreeAuditConnection) {
            throw new ProspectIntelligenceException('connection_missing', 'The free audit claim is no longer available.');
        }

        if (! hash_equals((string) $connection->uuid, (string) ($conversion['connection_uuid'] ?? ''))) {
            throw new ProspectIntelligenceException('connection_mismatch', 'This claim does not match the audit that was started.');
        }

        if (! $user->canAccessTenant($tenant)) {
            throw new ProspectIntelligenceException('workspace_unauthorized', 'You do not have access to this workspace.');
        }

        if (! in_array($connection->status, ['selected', 'connected', 'completed'], true)) {
            throw new ProspectIntelligenceException('connection_not_ready', 'This Google connection is not ready to be claimed.');
        }

        if (! $connection->isClaimed() && ! $connection->isUsable()) {
            throw new ProspectIntelligenceException('connection_expired', 'This Google connection has expired. Please connect Google again.');
        }

        if (blank($connection->team_id) || blank($connection->selected_channel_id)) {
            throw new ProspectIntelligenceException('location_missing', 'Choose a Google location before continuing.');
        }

        if (! hash_equals((string) $connection->team_id, (string) ($conversion['team_id'] ?? ''))) {
            throw new ProspectIntelligenceException('connection_mismatch', 'This claim does not match the connected Google team.');
        }

        if (! hash_equals((string) $connection->selected_channel_id, (string) ($conversion['channel_id'] ?? ''))) {
            throw new ProspectIntelligenceException('location_changed', 'The selected Google location changed. Please run the audit again.');
        }

        $report = $this->completedReport($connection);

        if ($report === null) {
            throw new ProspectIntelligenceException('report_missing', 'This audit has not finished yet.');
        }

        $sessionName = mb_strtolower(trim((string) ($conversion['business_name'] ?? '')));
        $reportName = mb_strtolower(trim((string) $report->business_name));
        $channelName = mb_strtolower(trim((string) $connection->selected_channel_name));

        if ($sessionName !== '' && $reportName !== '' && $sessionName !== $reportName) {
            throw new ProspectIntelligenceException('business_mismatch', 'This claim does not match the audited business.');
        }

        if ($channelName !== '' && $reportName !== '' && $channelName !== $reportName) {
            throw new ProspectIntelligenceException('business_mismatch', 'The connected Google profile no longer matches the audit.');
        }

        if ($connection->isClaimed() && (int) $connection->tenant_id !== (int) $tenant->getKey()) {
            throw new ProspectIntelligenceException('already_claimed', 'This Google business is already claimed in another workspace.');
        }
    }

    private function resolveTenant(User $user, ?Tenant $tenant): Tenant
    {
        if ($tenant instanceof Tenant) {
            return $tenant;
        }

        $eligible = $user->tenants()->get()->filter(
            fn (Tenant $candidate): bool => $this->access->isTenantAdmin($user, $candidate) || $this->access->canCreate($user, $candidate),
        );

        if ($eligible->count() === 1) {
            return $eligible->first();
        }

        if ($eligible->count() > 1) {
            throw new ProspectIntelligenceException('workspace_selection_required', 'Choose the workspace where this business should be connected.');
        }

        throw new ProspectIntelligenceException('workspace_missing', 'You need a workspace before claiming this business.');
    }

    private function resolveLocation(FreeAuditConnection $connection, Tenant $tenant): Location
    {
        $location = $tenant->locations()
            ->where('bundle_team_id', (string) $connection->team_id)
            ->first();

        if ($location instanceof Location) {
            $this->assertLocationMatchesChannel($location, $connection);

            return $location;
        }

        return $tenant->locations()->create([
            'name' => (string) ($connection->selected_channel_name ?: 'Google Business Profile'),
            'bundle_team_id' => (string) $connection->team_id,
            'google_location_id' => (string) $connection->selected_channel_id,
            'google_location_name' => (string) ($connection->selected_channel_name ?: 'Google Business Profile'),
            'google_location_address' => $connection->selected_channel_address,
            'google_connection_status' => GoogleConnectionStatus::CONNECTING->value,
            'google_connected_at' => null,
        ]);
    }

    private function existingClaimedLocation(FreeAuditConnection $connection, Tenant $tenant): ?Location
    {
        $location = Location::query()
            ->whereKey($connection->location_id)
            ->where('tenant_id', $tenant->getKey())
            ->first();

        if ($location instanceof Location) {
            $this->assertLocationMatchesChannel($location, $connection);
        }

        return $location;
    }

    private function assertLocationMatchesChannel(Location $location, FreeAuditConnection $connection): void
    {
        if ((string) $location->google_location_id !== (string) $connection->selected_channel_id
            || (string) $location->bundle_team_id !== (string) $connection->team_id) {
            throw new ProspectIntelligenceException('location_conflict', 'This Google team is already attached to a different location in this workspace.');
        }
    }

    private function completedReport(FreeAuditConnection $connection): ?ProspectReport
    {
        return $connection->reports()
            ->whereIn('status', ['completed', 'completed_partial'])
            ->latest('id')
            ->first();
    }

    private function adoptDecisions(ProspectReport $report, FreeAuditConnection $connection, Location $location): void
    {
        app(GrowthOpportunityEngine::class)->adoptTeamDecisions(
            $report,
            (string) $connection->team_id,
            (int) $location->tenant_id,
            (int) $location->getKey(),
        );
    }

    /**
     * A valid authorization is not enough to present a current managed
     * profile. The location stays in the connecting state until Greplio has
     * successfully read the profile at least once.
     */
    private function refreshProfile(Location $location): void
    {
        $location->forceFill([
            'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
        ])->save();

        try {
            $snapshot = $this->profiles->refresh($location);

            if ($snapshot->status === 'failed') {
                $location->forceFill([
                    'google_connection_status' => GoogleConnectionStatus::CONNECTING->value,
                    'google_connected_at' => null,
                ])->save();

                return;
            }

            $location->forceFill([
                'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
                'google_connected_at' => now(),
            ])->save();
        } catch (ProfileOptimizationException) {
            $location->forceFill([
                'google_connection_status' => GoogleConnectionStatus::CONNECTING->value,
                'google_connected_at' => null,
            ])->save();
        }
    }

    /**
     * @param  array<string, mixed>  $conversion
     */
    private function rememberClaim(array $conversion, Location $location): void
    {
        session()->put('free_audit_conversion', [
            ...$conversion,
            'tenant_uuid' => (string) $location->tenant->uuid,
            'location_id' => (int) $location->getKey(),
            'claimed_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function conversion(): array
    {
        $conversion = session('free_audit_conversion');

        if (! is_array($conversion) || blank($conversion['connection_uuid'] ?? null)) {
            throw new ProspectIntelligenceException('conversion_missing', 'The free audit claim is no longer available.');
        }

        return $conversion;
    }
}
