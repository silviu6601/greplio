<?php

namespace App\Jobs\Greplio;

use App\Services\Greplio\LocationBootstrapService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class BootstrapLocationMonitoringJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public int $tenantId,
        public int $locationId,
    ) {
        $this->onQueue('default');
    }

    public function handle(LocationBootstrapService $locationBootstrapService): void
    {
        $locationBootstrapService->bootstrap($this->tenantId, $this->locationId);
    }
}
