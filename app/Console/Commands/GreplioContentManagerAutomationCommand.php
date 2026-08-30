<?php

namespace App\Console\Commands;

use App\Jobs\Greplio\RunGoogleContentManagerForTenantJob;
use App\Services\Greplio\GoogleContentManagerAutomationGate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:content-manager:automate {--dry-run : List eligible tenants without dispatching jobs}')]
#[Description('Dispatch one tenant-scoped Content Manager automation job per eligible tenant (Step 3D.1).')]
class GreplioContentManagerAutomationCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(GoogleContentManagerAutomationGate $gate): int
    {
        if (! $gate->globallyEnabled()) {
            $this->info('Content Manager automation is disabled (GREPLIO_CONTENT_MANAGER_AUTOMATION_ENABLED=false). No jobs dispatched.');

            return self::SUCCESS;
        }

        $tenants = $gate->enabledTenants();
        if ($tenants->isEmpty()) {
            $this->info('No automation-enabled tenants with locations. No jobs dispatched.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line('Automation-enabled tenants (dry run):');
            foreach ($tenants as $tenant) {
                $this->line(sprintf('- %s (%s)', $tenant->name, $tenant->uuid));
            }

            return self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            RunGoogleContentManagerForTenantJob::dispatch((int) $tenant->id);
        }

        $this->info(sprintf('Dispatched %d Content Manager tenant job(s).', $tenants->count()));

        return self::SUCCESS;
    }
}
