<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\Ops\GreplioPilotReadinessService;
use Illuminate\Console\Command;

/**
 * Step 44 — the standard pre-onboarding check for a paying pilot customer.
 */
class GreplioPilotReadinessCommand extends Command
{
    protected $signature = 'greplio:pilot-readiness
        {--tenant= : Tenant UUID (required)}
        {--json : Emit machine-readable JSON}
        {--by-location : Include the per-location table}';

    protected $description = 'Issue the paid-pilot readiness certificate for one tenant (read-only)';

    public function handle(GreplioPilotReadinessService $readiness): int
    {
        $tenant = Tenant::query()->where('uuid', (string) $this->option('tenant'))->first();

        if (! $tenant instanceof Tenant) {
            $this->error('Provide --tenant=<uuid>.');

            return self::FAILURE;
        }

        $certificate = $readiness->certificate($tenant);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($certificate, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

            return self::SUCCESS;
        }

        $this->line(sprintf('PILOT_READINESS tenant=%s (%s)', $certificate['tenant_uuid'], $certificate['tenant_name']));
        $this->line('OVERALL: '.$certificate['overall']);
        $this->newLine();

        $rows = [];
        foreach ($certificate['sections'] as $key => $section) {
            $rows[] = [$key, $section['status'], $section['reason']];
        }
        $this->table(['Dimension', 'Status', 'Detail'], $rows);

        if ((bool) $this->option('by-location')) {
            $locationRows = [];
            foreach ($certificate['locations'] as $location) {
                $locationRows[] = [
                    $location['location'],
                    $location['monitoring'] ? 'fresh' : 'stale',
                    (string) ($location['last_review_sync'] ?? 'never'),
                    (string) ($location['profile_data'] ?? 'never'),
                    (string) $location['reply_drafts'],
                    $location['google_publishing'],
                    $location['review_requests'],
                ];
            }
            $this->table(
                ['Location', 'Monitoring', 'Last review sync', 'Profile data', 'Drafts', 'Google publishing', 'Review requests'],
                $locationRows,
            );
        }

        if ($certificate['blockers'] !== []) {
            $this->newLine();
            $this->error('Blockers:');
            foreach ($certificate['blockers'] as $blocker) {
                $this->line('  - '.$blocker);
            }
        }

        if ($certificate['actions_required'] !== []) {
            $this->newLine();
            $this->warn('Needs action:');
            foreach ($certificate['actions_required'] as $action) {
                $this->line('  - '.$action);
            }
        }

        $this->newLine();
        $this->line('SYSTEM_PILOT_READY='.($certificate['system_pilot_ready'] ? 'yes' : 'no'));

        if ($certificate['customer_actions_remaining'] !== []) {
            $this->line('CUSTOMER_ACTIONS_REMAINING:');
            foreach ($certificate['customer_actions_remaining'] as $action) {
                $this->line('  - '.$action);
            }
        } else {
            $this->line('CUSTOMER_ACTIONS_REMAINING: none');
        }

        if ($certificate['operator_actions_remaining'] !== []) {
            $this->line('OPERATOR_ACTIONS_REMAINING:');
            foreach ($certificate['operator_actions_remaining'] as $action) {
                $this->line('  - '.$action);
            }
        }

        $this->newLine();
        $this->line('PILOT_READY='.($certificate['overall'] === GreplioPilotReadinessService::READY ? 'yes' : 'no'));

        // Reporting command: the PILOT_READY line is the contract, so the exit
        // code stays successful even when the certificate reports blockers.
        return self::SUCCESS;
    }
}
