<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueForensicArchiveService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Step 26A.1 — build the single downloadable forensic package of the Customer
 * Issue Intelligence full-corpus run.
 *
 * Reads persisted shadow analyses only: 0 AI calls, no production mutation.
 */
#[Signature('greplio:customer-issue-intelligence:archive {--tenant-id=} {--as-of=}')]
#[Description('Build the Customer Issue Intelligence full-corpus forensic ZIP (read-only, 0 AI calls).')]
class GreplioCustomerIssueIntelligenceArchiveCommand extends Command
{
    public function handle(CustomerIssueForensicArchiveService $archive): int
    {
        $tenantId = (int) $this->option('tenant-id');
        if ($tenantId <= 0) {
            $this->error('--tenant-id is required.');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            $this->error('Tenant not found: '.$tenantId);

            return self::FAILURE;
        }

        $asOf = filled($this->option('as-of'))
            ? Carbon::parse((string) $this->option('as-of'))
            : now();

        $result = $archive->build($tenant, $asOf);
        $metrics = $result['metrics'];

        $this->table(['Key', 'Value'], [
            ['zip', $result['zip']],
            ['sha256', $result['sha256']],
            ['size (bytes)', (string) $result['size_bytes']],
            ['zip valid', $result['zip_valid'] ? 'yes' : 'no'],
            ['secret scan', $result['secret_scan']['result']],
            ['files scanned', (string) $result['secret_scan']['files_scanned']],
            ['playbook version', (string) $result['playbook_version']],
            ['reviews analyzed', (string) $metrics['total_analyzed']],
            ['needs business action', (string) $metrics['needs_business_action']],
            ['policy review recommended', (string) $metrics['policy_review_count']],
        ]);

        return self::SUCCESS;
    }
}
