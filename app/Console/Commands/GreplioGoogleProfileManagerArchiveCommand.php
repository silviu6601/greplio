<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerForensicArchiveService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 28A — build the private Google Profile Manager shadow artifact.
 * Read-only: it reads stored facts, plans and the active playbook (0 AI calls).
 */
#[Signature('greplio:google-profile-manager:archive {--tenant-id= : Tenant to package}')]
#[Description('Build the Google Profile Manager (Step 28A) forensic ZIP from stored shadow plans.')]
class GreplioGoogleProfileManagerArchiveCommand extends Command
{
    public function handle(GoogleProfileManagerForensicArchiveService $archive): int
    {
        $tenantId = (int) $this->option('tenant-id');
        $tenant = $tenantId > 0 ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null) {
            $this->error('--tenant-id is required and must exist.');

            return self::FAILURE;
        }

        $result = $archive->build($tenant);

        $this->line('zip: '.$result['zip']);
        $this->line('sha256: '.$result['sha256']);
        $this->line('size_bytes: '.$result['size_bytes']);
        $this->line('zip_valid: '.($result['zip_valid'] ? 'yes' : 'no'));
        $this->line('secret_scan: '.$result['secret_scan']['result'].' ('.$result['secret_scan']['files_scanned'].' files)');
        $this->line('prompt_version: '.$result['prompt_version']);
        $this->line('locations_analyzed: '.($result['metrics']['locations_analyzed'] ?? 'n/a'));

        return $result['zip_valid'] ? self::SUCCESS : self::FAILURE;
    }
}
