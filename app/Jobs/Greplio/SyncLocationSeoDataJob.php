<?php

namespace App\Jobs\Greplio;

use App\Models\Location;
use App\Services\Greplio\LocationSeoSnapshotService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SyncLocationSeoDataJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public int $tenantId,
        public int $locationId,
        public array $options = [],
    ) {
        $this->onQueue('seo');
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    /**
     * Execute the job.
     */
    public function handle(LocationSeoSnapshotService $service): void
    {
        $location = Location::query()
            ->whereKey($this->locationId)
            ->where('tenant_id', $this->tenantId)
            ->whereHas('tenant')
            ->first();

        if ($location === null) {
            return;
        }

        try {
            $service->sync($location, $this->options);
        } catch (\Throwable $exception) {
            Log::warning('location_seo.snapshot_job.failed', [
                'tenant_id' => $this->tenantId,
                'location_id' => $this->locationId,
                'exception_class' => $exception::class,
                'message' => 'Location SEO snapshot job failed.',
            ]);

            throw $exception;
        }
    }
}
