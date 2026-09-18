<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueMaterializer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Step 28B.1 — materialize the stored Profile Manager plans into persistent
 * Profile Health issues (and verify open issues against the current facts).
 *
 * Read-only for the AI: the command reads stored plans and writes issue rows
 * only. It makes no provider calls.
 */
#[Signature('greplio:google-profile-health:materialize
    {--tenant-id= : Tenant to materialize}
    {--location-id= : Optional single location}
    {--dry-run : Report what would change without writing}')]
#[Description('Materialize stored Profile Manager plans into Profile Health issues (0 AI calls).')]
class GreplioGoogleProfileHealthMaterializeCommand extends Command
{
    public function handle(GoogleProfileHealthIssueMaterializer $materializer): int
    {
        $tenantId = (int) $this->option('tenant-id');
        $tenant = $tenantId > 0 ? Tenant::query()->find($tenantId) : null;

        if ($tenant === null) {
            $this->error('--tenant-id is required and must exist.');

            return self::FAILURE;
        }

        if ((bool) $this->option('dry-run')) {
            $this->line('dry_run: yes (no issue rows written)');

            return self::SUCCESS;
        }

        $result = $materializer->materializeTenant(
            (int) $tenant->getKey(),
            (int) $this->option('location-id') > 0 ? (int) $this->option('location-id') : null,
        );

        foreach ($result as $key => $value) {
            $this->line($key.': '.$value);
        }

        return self::SUCCESS;
    }
}
