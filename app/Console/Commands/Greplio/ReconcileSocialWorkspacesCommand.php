<?php

namespace App\Console\Commands\Greplio;

use App\Jobs\Greplio\ReconcileSocialWorkspaceJob;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:bundle-social:reconcile {--tenant= : Tenant UUID} {--location= : Location ID} {--limit=100}')]
#[Description('Reconcile Bundle SocialWorkspace/team provider truth into local state.')]
class ReconcileSocialWorkspacesCommand extends Command
{
    public function handle(): int
    {
        $workspaces = SocialWorkspace::query()
            ->when($this->option('tenant'), function ($query) {
                $tenantId = Tenant::query()->where('uuid', $this->option('tenant'))->value('id');

                $query->where('tenant_id', $tenantId);
            })
            ->when($this->option('location'), fn ($query) => $query->where('location_id', $this->option('location')))
            ->whereNotNull('external_team_id')
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($workspaces as $workspace) {
            dispatch(new ReconcileSocialWorkspaceJob($workspace));
        }

        $this->info('Queued reconciliation for '.$workspaces->count().' social workspaces.');

        return self::SUCCESS;
    }
}
