<?php

namespace App\Console\Commands\Greplio;

use App\Jobs\Greplio\EnsureTenantSocialWorkspacesJob;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:bundle-social:ensure-workspaces {--tenant= : Tenant UUID} {--limit=100}')]
#[Description('Ensure one primary Bundle SocialWorkspace/team per active location.')]
class EnsureSocialWorkspacesCommand extends Command
{
    public function handle(): int
    {
        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($query) => $query->where('uuid', $this->option('tenant')))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($tenants as $tenant) {
            dispatch(new EnsureTenantSocialWorkspacesJob($tenant));
        }

        $this->info('Queued workspace provisioning for '.$tenants->count().' tenants.');

        return self::SUCCESS;
    }
}
