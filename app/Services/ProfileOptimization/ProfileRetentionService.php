<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiExecution;
use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\BusinessRequest;
use App\Models\BusinessReview;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileGuardScan;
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
                ->update([
                    'status' => 'retention_expired',
                    'summary' => 'Provider profile content was removed at the end of its retention period.',
                    'findings' => null,
                    'capability_matrix' => null,
                    'coverage_summary' => null,
                    'coverage_ledger' => null,
                    'section_analysis' => null,
                    'semantic_opportunities' => null,
                    'service_opportunities' => null,
                    'attribute_opportunities' => null,
                    'evidence_graph' => null,
                    'website_evidence' => null,
                    'limitations' => ['Provider content retention period expired.'],
                    'error_code' => null,
                    'error_message' => null,
                    'updated_at' => now(),
                ]);
            $facts = BusinessFact::query()
                ->whereNotNull('retention_expires_at')
                ->where('retention_expires_at', '<=', now())
                ->whereIn('source_type', [
                    BusinessFact::VERIFIED_PROVIDER,
                    BusinessFact::PUBLIC_OBSERVATION,
                ])
                ->delete();
            $assessments = $this->redactAssessments();
            $plans = $this->redactGrowthPlans();
            $actions = BusinessAction::query()
                ->where(function ($query): void {
                    $query->where('retention_expires_at', '<=', now())
                        ->orWhere(fn ($legacy) => $legacy
                            ->whereNull('retention_expires_at')
                            ->where('created_at', '<=', now()->subDays(30)));
                })
                ->update([
                    'status' => 'retention_expired',
                    'execution_status' => 'retention_expired',
                    'current_value' => null,
                    'proposed_value' => null,
                    'failure_code' => 'proposal_expired',
                    'failure_message' => 'The profile proposal expired before execution.',
                    'authorization_fingerprint' => null,
                    'updated_at' => now(),
                ]);
            $executions = AiExecution::query()
                ->where(function ($query): void {
                    $query->where('retention_expires_at', '<=', now())
                        ->orWhere(fn ($legacy) => $legacy
                            ->whereNull('retention_expires_at')
                            ->where('created_at', '<=', now()->subDays(30)));
                })
                ->update([
                    'input_summary' => null,
                    'output_summary' => null,
                    'source_references' => null,
                    'error_message' => null,
                ]);
            $guardScans = ProfileGuardScan::query()
                ->where(function ($query): void {
                    $query->where('retention_expires_at', '<=', now())
                        ->orWhere(fn ($legacy) => $legacy
                            ->whereNull('retention_expires_at')
                            ->where('created_at', '<=', now()->subDays(30)));
                })
                ->update([
                    'summary' => 'Profile Guard provider content expired.',
                    'findings' => null,
                    'capability_matrix' => null,
                    'error_message' => null,
                    'updated_at' => now(),
                ]);
            $requests = BusinessRequest::query()
                ->whereHas('action', fn ($query) => $query->where('allowed_operation', 'profile_update'))
                ->where(function ($query): void {
                    $query->where('created_at', '<=', now()->subDays(30))
                        ->orWhere(fn ($legacy) => $legacy->where('expires_at', '<=', now()));
                })
                ->update([
                    'reason' => 'Profile proposal content expired.',
                    'requested_information' => json_encode(['retention' => 'expired'], JSON_THROW_ON_ERROR),
                    'response' => null,
                    'updated_at' => now(),
                ]);

            // Google content obtained through the connection may be held for 30 days. A review that is
            // still being read is renewed daily; one that is not is removed.
            $reviews = BusinessReview::withTrashed()->where('provider', 'bundle_social')
                ->where('last_synced_at', '<=', now()->subDays(30))->forceDelete();

            return compact('snapshots', 'audits', 'facts', 'assessments', 'plans', 'actions', 'executions', 'guardScans', 'requests', 'reviews');
        });
    }

    /**
     * Connected Google content that has no reason to stay once the connection is gone. Public
     * observations, the owner's answers and the listing's identity (kept for reconnection) are not part of it.
     */
    public function removeConnectedContent(Location $location): int
    {
        return (int) BusinessReview::withTrashed()->where('location_id', $location->getKey())->where('provider', 'bundle_social')->forceDelete();
    }

    public function purgeDisconnectedLocation(Location $location): void
    {
        DB::transaction(function () use ($location): void {
            $this->removeConnectedContent($location);
            $location->profileSnapshots()->delete();
            $location->profileAudits()->update([
                'status' => 'retention_expired',
                'summary' => 'Provider content was removed after disconnection.',
                'findings' => null,
                'capability_matrix' => null,
                'coverage_summary' => null,
                'coverage_ledger' => null,
                'section_analysis' => null,
                'semantic_opportunities' => null,
                'service_opportunities' => null,
                'attribute_opportunities' => null,
                'evidence_graph' => null,
                'website_evidence' => null,
                'limitations' => ['Provider content removed after disconnection.'],
                'error_message' => null,
                'updated_at' => now(),
            ]);
            $location->profileGuardScans()->update([
                'status' => 'retention_expired',
                'summary' => 'Provider content was removed after disconnection.',
                'findings' => null,
                'capability_matrix' => null,
                'error_message' => null,
                'updated_at' => now(),
            ]);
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
            $location->businessAssessments()->update([
                'source_snapshot' => null,
                'findings' => null,
                'opportunities' => null,
                'summary' => 'Provider content was removed after the location disconnected.',
                'updated_at' => now(),
            ]);
            $location->businessGrowthPlans()->update([
                'summary' => 'Provider content was removed after the location disconnected.',
                'business_understanding' => [],
                'working_signals' => [],
                'attention_items' => [],
                'opportunities' => [],
                'next_action' => null,
                'evidence' => [],
                'updated_at' => now(),
            ]);
            $location->businessRequests()
                ->whereHas('action', fn ($query) => $query->where('allowed_operation', 'profile_update'))
                ->update([
                    'reason' => 'Profile proposal content removed after disconnection.',
                    'requested_information' => json_encode(['retention' => 'disconnected'], JSON_THROW_ON_ERROR),
                    'response' => null,
                    'updated_at' => now(),
                ]);
            AiExecution::query()
                ->where(function ($query) use ($location): void {
                    $query->where('input_summary->location_id', $location->getKey())
                        ->orWhere('output_summary->location_id', $location->getKey());
                })
                ->update([
                    'input_summary' => null,
                    'output_summary' => null,
                    'source_references' => null,
                ]);
        });
    }

    private function redactAssessments(): int
    {
        return BusinessAssessment::query()
            ->where(function ($query): void {
                $query->where('retention_expires_at', '<=', now())
                    ->orWhere(fn ($legacy) => $legacy
                        ->whereNull('retention_expires_at')
                        ->where('created_at', '<=', now()->subDays(30)));
            })
            ->update([
                'source_snapshot' => null,
                'findings' => null,
                'opportunities' => null,
                'summary' => 'Provider profile content was removed at the end of its retention period.',
                'updated_at' => now(),
            ]);
    }

    private function redactGrowthPlans(): int
    {
        return BusinessGrowthPlan::query()
            ->where(function ($query): void {
                $query->where('retention_expires_at', '<=', now())
                    ->orWhere(fn ($legacy) => $legacy
                        ->whereNull('retention_expires_at')
                        ->where('created_at', '<=', now()->subDays(30)));
            })
            ->update([
                'summary' => 'Provider profile content was removed at the end of its retention period.',
                'business_understanding' => [],
                'working_signals' => [],
                'attention_items' => [],
                'opportunities' => [],
                'next_action' => null,
                'evidence' => [],
                'updated_at' => now(),
            ]);
    }
}
