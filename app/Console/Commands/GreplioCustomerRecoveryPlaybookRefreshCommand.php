<?php

namespace App\Console\Commands;

use App\Services\Greplio\CustomerIssues\CustomerRecoveryPlaybookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 26A — manual refresh of the Customer Recovery & Review Policy Playbook.
 *
 * Greplio never browses the web per review: this command periodically digests
 * trusted research and stores only structured guidance. Raw page content is
 * never persisted and never becomes a production prompt.
 */
#[Signature('greplio:customer-recovery-playbook:refresh {--dry-run} {--print} {--json}')]
#[Description('Refresh the versioned Customer Recovery & Review Policy Playbook from trusted research.')]
class GreplioCustomerRecoveryPlaybookRefreshCommand extends Command
{
    public function handle(CustomerRecoveryPlaybookService $playbook): int
    {
        $result = $playbook->refresh(dryRun: (bool) $this->option('dry-run'));

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

            return self::SUCCESS;
        }

        $this->table(['Key', 'Value'], [
            ['status', (string) ($result['status'] ?? '')],
            ['version', (string) ($result['version'] ?? '')],
            ['sources', (string) ($result['sources'] ?? 0)],
            ['providers', implode('+', (array) ($result['providers'] ?? []))],
            ['ai_calls', (string) ($result['ai_calls'] ?? 0)],
        ]);

        foreach ((array) ($result['gaps'] ?? []) as $gap) {
            $this->warn('Gap: '.$gap);
        }

        if ($this->option('print')) {
            $this->newLine();
            $current = $playbook->current();
            $this->line('Playbook version: '.$current['version'].' (baseline: '.($current['is_baseline'] ? 'yes' : 'no').')');
            $this->line(json_encode($current['guidance'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
        }

        return self::SUCCESS;
    }
}
