<?php

namespace App\Jobs\Greplio;

use App\Models\Location;
use App\Services\Greplio\GoogleContentManagerService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class PrepareGoogleContentForLocationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 3600;

    public function __construct(
        public int $tenantId,
        public int $locationId,
        public bool $allowAi = true,
    ) {
        $this->onQueue('seo');
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->locationId;
    }

    public function handle(GoogleContentManagerService $service): void
    {
        $location = Location::query()
            ->whereKey($this->locationId)
            ->where('tenant_id', $this->tenantId)
            ->first();

        if ($location === null) {
            return;
        }

        try {
            $service->prepareForLocation($location, $this->allowAi);
        } catch (Throwable $exception) {
            Log::warning('greplio.content_manager.job_failed', [
                'tenant_id' => $this->tenantId,
                'location_id' => $this->locationId,
                'exception_class' => $exception::class,
                'message' => 'Google content preparation job failed.',
            ]);

            throw $exception;
        }
    }
}
