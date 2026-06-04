<?php

namespace App\Jobs\Greplio;

use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\BusinessProfileSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DataForSeoBusinessProfileSyncJob implements ShouldQueue
{
    use Queueable;

    /**
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public int $locationId,
        public ?int $externalLocationIdentityId = null,
        public array $options = [],
        public ?int $businessProfileSyncRunId = null,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(BusinessProfileSyncService $syncService, DataForSeoBusinessProfileProvider $provider): void
    {
        $location = Location::query()->findOrFail($this->locationId);
        $identity = $this->externalLocationIdentity($location);
        $options = $this->options;

        if ($this->businessProfileSyncRunId !== null) {
            $syncRun = BusinessProfileSyncRun::query()
                ->whereKey($this->businessProfileSyncRunId)
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('provider_slug', $provider->providerSlug())
                ->firstOrFail();

            $options['business_profile_sync_run_id'] = $syncRun->id;

            if (filled($syncRun->raw_task_id)) {
                $options['task_id'] = $syncRun->raw_task_id;
            }
        }

        $syncRun = $syncService->sync($location, $provider, $identity, $options);

        if ($syncRun->status === ReviewSyncStatus::RUNNING && filled($syncRun->raw_task_id)) {
            if ($this->shouldFailMissingTask($syncRun)) {
                $syncRun->update([
                    'status' => ReviewSyncStatus::FAILED,
                    'finished_at' => now(),
                    'error_message' => 'DataForSEO could not find the business profile task after waiting. Check the Google Place ID/CID or try again later.',
                ]);

                return;
            }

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

    private function shouldFailMissingTask(BusinessProfileSyncRun $syncRun): bool
    {
        if ((int) data_get($syncRun->metadata, 'last_dataforseo_status_code') !== 40401) {
            return false;
        }

        $startedAt = $syncRun->started_at ?? $syncRun->created_at;

        return $startedAt !== null && $startedAt->lte(now()->subMinutes(30));
    }
}
