<?php

namespace App\Console\Commands;

use App\Models\ProfileSnapshot;
use App\Models\ProspectReport;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use App\Services\Prospects\ConnectedFreeAuditService;
use Illuminate\Console\Command;

class RepairConnectedReport extends Command
{
    protected $signature = 'greplio:repair-connected-report
        {--report= : Connected report ID to repair}';

    protected $description = 'Recompute deterministic connected-audit findings from an existing profile snapshot without a new provider read.';

    public function handle(
        ComprehensiveProfileAuditService $audits,
        ConnectedFreeAuditService $service,
    ): int {
        $report = ProspectReport::query()->whereKey((int) $this->option('report'))->firstOrFail();

        if ($report->audit_mode !== 'connected' || ! is_array($report->profile_snapshot)) {
            $this->error('Only connected reports with a stored profile snapshot can be repaired.');

            return self::FAILURE;
        }

        $metadata = (array) ($report->source_metadata ?? []);
        $snapshot = new ProfileSnapshot([
            'uuid' => (string) $report->uuid,
            'provider' => 'bundle_social',
            'status' => 'completed',
            'identity_match_status' => 'verified',
            'normalized' => (array) $report->profile_snapshot,
            'capability_matrix' => (array) ($metadata['capability_matrix'] ?? ['location' => 'available']),
            'provider_metadata' => (array) ($metadata['provider_metadata'] ?? []),
            'captured_at' => now(),
            'cost_usd' => 0,
            'cost_basis' => 'not_charged',
        ]);

        $comprehensive = $audits->connected($snapshot, [], null);
        $recomputed = $service->recomputeDeterministic(
            (array) $report->profile_snapshot,
            null,
            $comprehensive,
        );

        $report->forceFill([
            'registry_version' => $comprehensive['registry_version'] ?? $report->registry_version,
            'coverage_summary' => $comprehensive['coverage_summary'] ?? $report->coverage_summary,
            'section_analysis' => $comprehensive['section_analysis'] ?? $report->section_analysis,
            'evidence_graph' => $comprehensive['evidence_graph'] ?? $report->evidence_graph,
            'website_evidence' => $comprehensive['website_evidence'] ?? $report->website_evidence,
            'opportunities' => $recomputed['opportunities'],
            'business_understanding' => $recomputed['business_understanding'],
            'summary' => $recomputed['summary'],
        ])->save();

        $this->info('Repaired connected report '.$report->getKey().' with '.count($recomputed['opportunities']).' deterministic opportunities.');

        return self::SUCCESS;
    }
}
