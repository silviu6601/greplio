<?php

namespace App\Jobs\Greplio;

use App\Constants\ReviewSyncStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class DataForSeoReviewSyncJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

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
    ) {
        $this->onQueue('dataforseo');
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
    public function handle(ReviewSyncService $reviewSyncService, DataForSeoReviewProvider $provider, ?DataForSeoDiagnosticsLogger $diagnosticsLogger = null): void
    {
        $diagnosticsLogger ??= app(DataForSeoDiagnosticsLogger::class);
        $location = Location::query()->whereKey($this->locationId)->whereHas('tenant')->first();

        if ($location === null) {
            return;
        }
        $identity = $this->externalLocationIdentity($location);
        $options = $this->options;
        $syncRun = null;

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

        $lock = Cache::lock($this->lockKey($location, $identity, $syncRun), 300);

        if (! $lock->get()) {
            $this->logSkip($diagnosticsLogger, 'lock_contended', $location, $syncRun);

            return;
        }

        try {
            if ($syncRun !== null) {
                $syncRun->refresh();

                if ($this->shouldSkipTerminalRun($syncRun)) {
                    $this->logSkip($diagnosticsLogger, 'terminal_status_'.$syncRun->status, $location, $syncRun);

                    return;
                }
            }

            $syncRun = $reviewSyncService->sync($location, $provider, $identity, $options);
        } finally {
            $lock->release();
        }

        if ($syncRun->status === ReviewSyncStatus::RUNNING && filled($syncRun->raw_task_id)) {
            if ($this->shouldFailMissingTask($syncRun)) {
                $diagnosticsLogger->warning('dataforseo.reviews.task_get.decision', [
                    'decision' => 'fail',
                    'tenant_id' => $syncRun->tenant_id,
                    'location_id' => $syncRun->location_id,
                    'sync_run_id' => $syncRun->id,
                    'task_fingerprint' => $this->taskFingerprint((string) $syncRun->raw_task_id),
                    'status_code' => data_get($syncRun->metadata, 'last_dataforseo_status_code'),
                ]);

                $syncRun->update([
                    'status' => ReviewSyncStatus::FAILED,
                    'finished_at' => now(),
                    'error_message' => 'DataForSEO could not find the review task after waiting. Check the Google Place ID/CID or try again later.',
                ]);

                return;
            }

            $diagnosticsLogger->debug('dataforseo.reviews.task_get.decision', [
                'decision' => 'retry',
                'tenant_id' => $syncRun->tenant_id,
                'location_id' => $syncRun->location_id,
                'sync_run_id' => $syncRun->id,
                'task_fingerprint' => $this->taskFingerprint((string) $syncRun->raw_task_id),
                'status_code' => data_get($syncRun->metadata, 'last_dataforseo_status_code'),
                'retry_delay_seconds' => $this->retryDelay(),
            ]);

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

        if (! ExternalLocationIdentity::query()->whereKey($this->externalLocationIdentityId)->exists()) {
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

    private function shouldFailMissingTask(ReviewSyncRun $syncRun): bool
    {
        if ((int) data_get($syncRun->metadata, 'last_dataforseo_status_code') !== 40401) {
            return false;
        }

        $startedAt = $syncRun->started_at ?? $syncRun->created_at;

        return $startedAt !== null && $startedAt->lte(now()->subMinutes(30));
    }

    private function shouldSkipTerminalRun(ReviewSyncRun $syncRun): bool
    {
        if ($syncRun->status === ReviewSyncStatus::COMPLETED) {
            return true;
        }

        return $syncRun->status === ReviewSyncStatus::FAILED
            && ! (bool) ($this->options['force'] ?? false);
    }

    private function lockKey(Location $location, ?ExternalLocationIdentity $identity, ?ReviewSyncRun $syncRun): string
    {
        if ($syncRun !== null && filled($syncRun->raw_task_id)) {
            return 'greplio:dataforseo:reviews:task:'.hash('sha256', (string) $syncRun->raw_task_id);
        }

        if ($syncRun !== null) {
            return 'greplio:dataforseo:reviews:sync-run:'.$syncRun->id;
        }

        return sprintf(
            'greplio:dataforseo:reviews:location:%d:identity:%s',
            $location->id,
            $identity?->id ?? 'none',
        );
    }

    private function logSkip(DataForSeoDiagnosticsLogger $diagnosticsLogger, string $decision, Location $location, ?ReviewSyncRun $syncRun): void
    {
        $diagnosticsLogger->debug('dataforseo.reviews.sync_job.skipped', [
            'decision' => $decision,
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'sync_run_id' => $syncRun?->id,
            'status' => $syncRun?->status,
            'has_task_id' => filled($syncRun?->raw_task_id),
            'task_fingerprint' => filled($syncRun?->raw_task_id) ? $this->taskFingerprint((string) $syncRun->raw_task_id) : null,
        ]);
    }

    private function taskFingerprint(string $taskId): string
    {
        return substr(hash('sha256', $taskId), 0, 12);
    }
}
