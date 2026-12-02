<?php

namespace App\Services\ProfileOptimization;

use App\Models\BusinessAction;
use App\Models\BusinessFact;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileSnapshot;
use Illuminate\Support\Facades\DB;

class ProfileRetentionService
{
    public function purgeExpired(): array
    {
        return DB::transaction(function (): array {
            $snapshots = ProfileSnapshot::query()->where('expires_at', '<=', now())->delete();
            $audits = ProfileAudit::query()
                ->where(function ($query): void {
                    $query->where('retention_expires_at', '<=', now())
                        ->orWhere(fn ($legacy) => $legacy->whereNull('retention_expires_at')->where('created_at', '<=', now()->subDays(30)));
                })
                ->delete();
            $facts = BusinessFact::query()
                ->whereNotNull('retention_expires_at')
                ->where('retention_expires_at', '<=', now())
                ->whereIn('source_type', [
                    BusinessFact::VERIFIED_PROVIDER,
                    BusinessFact::PUBLIC_OBSERVATION,
                ])
                ->delete();
            $actions = BusinessAction::query()
                ->where('allowed_operation', 'profile_update')
                ->where('created_at', '<=', now()->subDays(30))
                ->whereNotIn('status', ['applied_verified', 'submitted_awaiting_google_review'])
                ->update([
                    'status' => 'expired',
                    'execution_status' => 'expired',
                    'current_value' => null,
                    'proposed_value' => null,
                    'failure_code' => 'proposal_expired',
                    'failure_message' => 'The profile proposal expired before execution.',
                    'updated_at' => now(),
                ]);

            return compact('snapshots', 'audits', 'facts', 'actions');
        });
    }

    public function purgeDisconnectedLocation(Location $location): void
    {
        DB::transaction(function () use ($location): void {
            $location->profileSnapshots()->delete();
            $location->profileAudits()->delete();
            BusinessFact::query()
                ->whereBelongsTo($location)
                ->whereIn('source_type', [
                    BusinessFact::VERIFIED_PROVIDER,
                    BusinessFact::PUBLIC_OBSERVATION,
                ])
                ->delete();
            $location->businessActions()
                ->where('allowed_operation', 'profile_update')
                ->whereNotIn('status', ['applied_verified'])
                ->update([
                    'status' => 'unsupported',
                    'execution_status' => 'disconnected',
                    'failure_code' => 'location_disconnected',
                    'failure_message' => 'The Google connection was removed before execution.',
                    'updated_at' => now(),
                ]);
        });
    }
}
