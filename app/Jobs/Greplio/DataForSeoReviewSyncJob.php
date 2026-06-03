<?php

namespace App\Jobs\Greplio;

use App\Constants\ReviewSyncStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DataForSeoReviewSyncJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     *
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public int $locationId,
        public ?int $externalLocationIdentityId = null,
        public array $options = [],
        public ?int $reviewSyncRunId = null,
    ) {}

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
    public function handle(ReviewSyncService $reviewSyncService, DataForSeoReviewProvider $provider): void
    {
        $location = Location::query()->findOrFail($this->locationId);
        $identity = $this->externalLocationIdentity($location);
        $options = $this->options;

        if ($this->reviewSyncRunId !== null) {
            $syncRun = ReviewSyncRun::query()
                ->whereKey($this->reviewSyncRunId)
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('provider_slug', $provider->providerSlug())
                ->firstOrFail();

            $options['review_sync_run_id'] = $syncRun->id;

            if (filled($syncRun->raw_task_id)) {
                $options['task_id'] = $syncRun->raw_task_id;
            }
        }

        $syncRun = $reviewSyncService->sync($location, $provider, $identity, $options);

        if ($syncRun->status === ReviewSyncStatus::RUNNING && filled($syncRun->raw_task_id)) {
            self::dispatch(
                $location->id,
                $identity?->id,
                $this->options,
                $syncRun->id,
            )->delay(now()->addSeconds($this->retryDelay()));
        }
    }

    private function externalLocationIdentity(Location $location): ?ExternalLocationIdentity
    {
        if ($this->externalLocationIdentityId === null) {
            return null;
        }

        return ExternalLocationIdentity::query()
            ->whereKey($this->externalLocationIdentityId)
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->firstOrFail();
    }

    private function retryDelay(): int
    {
        $backoff = $this->backoff();
        $attempt = max(1, $this->attempts());

        return $backoff[min($attempt - 1, count($backoff) - 1)];
    }
}
