<?php

namespace App\Jobs\Greplio;

use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class EnsureTenantSocialWorkspacesJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public Tenant $tenant) {}

    /**
     * Execute the job.
     */
    public function handle(SocialWorkspaceService $service): void
    {
        $service->ensureForTenant($this->tenant);
    }
}
