<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Dashboard\DashboardStep36aArtifact;
use Illuminate\Console\Command;

/**
 * Step 36A — build the Dashboard orchestration forensic archive (read-only).
 */
class GreplioDashboardForensicArchiveCommand extends Command
{
    protected $signature = 'greplio:dashboard:forensic-archive
        {--tenant-id= : Tenant to package}
        {--user-email= : User used as the audit subject}';

    protected $description = 'Build the Dashboard orchestration (Step 36A) forensic ZIP. Read-only, 0 AI calls, 0 provider calls, 0 writes to manager state.';

    public function handle(): int
    {
        $tenantId = (int) ($this->option('tenant-id') ?? 0);
        $tenant = $tenantId > 0
            ? Tenant::query()->find($tenantId)
            : Tenant::query()->orderBy('id')->first();

        if ($tenant === null) {
            $this->error('No tenant found.');

            return self::FAILURE;
        }

        $email = (string) ($this->option('user-email') ?? '');

        $user = $email !== ''
            ? User::query()->where('email', $email)->first()
            : User::query()
                ->whereHas('tenants', fn ($query) => $query->where('tenant_id', $tenant->id))
                ->orderBy('id')
                ->first();

        $result = app(DashboardStep36aArtifact::class)->build($tenant, $user);

        $this->info('zip: '.$result['path']);
        $this->info('sha256: '.$result['sha256']);
        $this->info('files: '.count($result['files']));
        $this->info('secret_scan: '.$result['secret_scan']['result'].' ('.$result['secret_scan']['files_scanned'].' scanned)');

        return self::SUCCESS;
    }
}
