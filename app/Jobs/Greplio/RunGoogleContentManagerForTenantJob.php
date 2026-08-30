<?php

namespace App\Jobs\Greplio;

use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerOrchestrator;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;

/**
 * Step 3D.1 — one tenant-scoped Content Manager automation run.
 *
 * The daily dispatcher queues one job per eligible tenant; each job
 * re-checks the automation gate and evaluates only that tenant's locations.
 * Unique per tenant so a slow run never overlaps a second instance.
 */
class RunGoogleContentManagerForTenantJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 3600;

    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public int $tenantId,
        public array $options = [],
    ) {
        $this->onQueue('seo');
    }

    public function uniqueId(): string
    {
        return 'greplio:content-manager:tenant:'.$this->tenantId;
    }

    /**
     * Execute the job.
     */
    public function handle(GoogleContentManagerOrchestrator $orchestrator): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }

        $result = $orchestrator->runForTenant($tenant, $this->options);
        Log::info('greplio.content_manager.tenant_job_completed', [
            'tenant_id' => $this->tenantId,
            'status' => $result['status'],
            'posts_prepared' => $result['posts_prepared'],
            'images_prepared' => $result['images_prepared'],
            'text_ai_calls' => $result['text_ai_calls'],
            'image_ai_calls' => $result['image_ai_calls'],
        ]);
    }

    public function failed(?\Throwable $exception): void
    {
        Log::warning('greplio.content_manager.tenant_job_failed', [
            'tenant_id' => $this->tenantId,
            'exception_class' => $exception === null ? null : $exception::class,
            'message' => 'Content Manager tenant automation job failed terminally.',
            'timed_out' => $exception instanceof TimeoutExceededException,
        ]);
    }
}
