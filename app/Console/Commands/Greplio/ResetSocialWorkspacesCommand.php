<?php

namespace App\Console\Commands\Greplio;

use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\SocialWorkspaceResetService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:bundle-social:reset {--tenant= : Tenant UUID} {--location= : Location ID}')]
#[Description('Reset DEV social workspaces without deleting Locations, reviews, or DataForSEO data.')]
class ResetSocialWorkspacesCommand extends Command
{
    public function handle(SocialWorkspaceResetService $service): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('This command is restricted to local/testing environments.');

            return self::FAILURE;
        }

        if ($this->option('location')) {
            $location = Location::query()->findOrFail($this->option('location'));
            $result = $service->resetLocation($location);
            $this->info(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $tenant = $this->option('tenant')
            ? Tenant::query()->where('uuid', $this->option('tenant'))->firstOrFail()
            : Tenant::query()->orderBy('id')->first();

        $results = $service->resetTenant($tenant);
        $this->info(json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
