<?php

namespace App\Jobs\Greplio;

use App\Models\Location;
use App\Services\Greplio\LocationSeoSuggestionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;

class GenerateLocationSeoSuggestionsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /*
     * Step 44 — the DataForSEO location read plus one business-fit reasoning
     * pass regularly exceeds one minute (74 historical TimeoutExceeded
     * failures). The job now has two bounded attempts and a timeout that fits
     * the `seo` supervisor (see config/horizon.php supervisor-1 timeout).
     */
    public int $tries = 2;

    public int $timeout = 280;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 3600;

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
        return [120, 600];
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->locationId;
    }

    /**
     * Execute the job.
     */
    public function handle(LocationSeoSuggestionService $service): void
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
            $service->generateForLocation($location, $this->options);
        } catch (\Throwable $exception) {
            Log::warning('location_seo.suggestions_job.failed', [
                'tenant_id' => $this->tenantId,
                'location_id' => $this->locationId,
                'exception_class' => $exception::class,
                'message' => 'Location SEO suggestion job failed.',
            ]);

            throw $exception;
        }
    }

    public function failed(?\Throwable $exception): void
    {
        Log::warning('location_seo.suggestions_job.failed_terminal', [
            'tenant_id' => $this->tenantId,
            'location_id' => $this->locationId,
            'exception_class' => $exception === null ? null : $exception::class,
            'message' => 'Location SEO suggestion job failed terminally.',
            'timed_out' => $exception instanceof TimeoutExceededException,
        ]);
    }
}
