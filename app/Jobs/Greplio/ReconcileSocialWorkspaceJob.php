<?php

namespace App\Jobs\Greplio;

use App\Models\SocialWorkspace;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileSocialWorkspaceJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public SocialWorkspace $workspace) {}

    /**
     * Execute the job.
     */
    public function handle(SocialConnectionService $service): void
    {
        $service->reconcileWorkspace($this->workspace);
    }
}
