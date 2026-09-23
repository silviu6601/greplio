<?php

namespace App\Services\Greplio;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\AnalyzeGoogleProfileManagerJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\BusinessProfileProviders\Contracts\BusinessProfileProviderInterface;
use App\Services\Greplio\BusinessProfileProviders\Contracts\ProvidesBusinessProfileRawPayloads;
use App\Services\Greplio\BusinessProfileProviders\Contracts\ProvidesBusinessProfileSyncMetadata;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Throwable;

class BusinessProfileSyncService
{
    public function __construct(
        private DataForSeoDiagnosticsLogger $diagnosticsLogger,
        private ProviderRawPayloadService $providerRawPayloadService,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function sync(Location $location, BusinessProfileProviderInterface $provider, ?ExternalLocationIdentity $identity = null, array $options = []): BusinessProfileSyncRun
    {
        $this->ensureIdentityBelongsToLocation($location, $identity);

        $syncRun = $this->syncRun($location, $provider, $identity, $options);
        $options['business_profile_sync_run_id'] ??= $syncRun->id;

        try {
            $profileData = $provider->fetchProfile($location, $identity, $options);
            $providerSyncRunData = $this->providerSyncRunData($provider);

            $snapshot = BusinessProfileSnapshot::query()->create(array_merge(
                Arr::only($profileData, [
                    'business_name',
                    'rating',
                    'review_count',
                    'rating_distribution',
                    'primary_category',
                    'additional_categories',
                    'address',
                    'phone',
                    'website',
                    'domain',
                    'work_hours',
                    'description',
                    'main_image_url',
                    'total_photos',
                    'is_claimed',
                    'latitude',
                    'longitude',
                    'raw_payload',
                    'seo_facts',
                    'synced_at',
                ]),
                [
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'external_location_identity_id' => $identity?->id,
                    'provider_slug' => $provider->providerSlug(),
                ],
            ));

            $this->storeBusinessProfileProviderPayloads($location, $provider, $syncRun, $snapshot, $providerSyncRunData['raw_task_id'] ?? $syncRun->raw_task_id);

            $syncRun->update([
                'status' => ReviewSyncStatus::COMPLETED,
                'finished_at' => now(),
                'business_profile_snapshot_id' => $snapshot->id,
                'metadata' => array_merge($syncRun->metadata ?? [], $providerSyncRunData['metadata'] ?? []),
            ] + Arr::except($providerSyncRunData, ['metadata']));

            $this->logSyncRunPersistence($syncRun->refresh(), 'completed');

            $this->queueProfileManagerAnalysis($location);

            return $syncRun->refresh();
        } catch (ReviewProviderNotReadyException $exception) {
            $providerSyncRunData = $this->providerSyncRunData($provider);

            $syncRun->update([
                'status' => ReviewSyncStatus::RUNNING,
                'raw_task_id' => $exception->taskId,
                'metadata' => array_merge($syncRun->metadata ?? [], $providerSyncRunData['metadata'] ?? [], [
                    'last_not_ready_at' => now()->toISOString(),
                ]),
            ] + Arr::except($providerSyncRunData, ['metadata']));

            $this->logSyncRunPersistence($syncRun->refresh(), 'not_ready');

            return $syncRun->refresh();
        } catch (Throwable $exception) {
            $providerSyncRunData = $this->providerSyncRunData($provider);

            $syncRun->update([
                'status' => ReviewSyncStatus::FAILED,
                'finished_at' => now(),
                'error_message' => $this->safeExceptionMessage($exception),
                'metadata' => array_merge($syncRun->metadata ?? [], $providerSyncRunData['metadata'] ?? []),
            ] + Arr::except($providerSyncRunData, ['metadata']));

            $this->logSyncRunPersistence($syncRun->refresh(), 'failed');

            throw $exception;
        }
    }

    /**
     * Step 28B — a materially changed verified profile queues the canonical
     * Profile Manager analysis. The job is fingerprint-guarded, so an unchanged
     * profile costs nothing, and nothing runs inline on a page render.
     */
    private function queueProfileManagerAnalysis(Location $location): void
    {
        if (! app(GoogleProfileManagerProductionService::class)->shouldQueueAnalysis()) {
            return;
        }

        AnalyzeGoogleProfileManagerJob::dispatch((int) $location->id);
    }

    private function syncRun(Location $location, BusinessProfileProviderInterface $provider, ?ExternalLocationIdentity $identity, array $options): BusinessProfileSyncRun
    {
        if (filled($options['business_profile_sync_run_id'] ?? null)) {
            $syncRun = BusinessProfileSyncRun::query()
                ->whereKey($options['business_profile_sync_run_id'])
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('provider_slug', $provider->providerSlug())
                ->firstOrFail();

            if ($syncRun->external_location_identity_id !== $identity?->id) {
                throw new InvalidArgumentException('The business profile sync run does not belong to the selected external location identity.');
            }

            return $syncRun;
        }

        return BusinessProfileSyncRun::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity?->id,
            'provider_slug' => $provider->providerSlug(),
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now(),
            'metadata' => [
                'options' => Arr::except($options, [
                    'business_profile_sync_run_id',
                    'task_id',
                ]),
            ],
        ]);
    }

    private function ensureIdentityBelongsToLocation(Location $location, ?ExternalLocationIdentity $identity): void
    {
        if ($identity === null) {
            return;
        }

        if ($identity->tenant_id !== $location->tenant_id || $identity->location_id !== $location->id) {
            throw new InvalidArgumentException('The external location identity does not belong to the selected location.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function providerSyncRunData(BusinessProfileProviderInterface $provider): array
    {
        if (! $provider instanceof ProvidesBusinessProfileSyncMetadata) {
            return [];
        }

        return Arr::only($provider->syncMetadata(), [
            'raw_task_id',
            'metadata',
        ]);
    }

    private function safeExceptionMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();

        foreach ($this->configuredSecretValues() as $secretValue) {
            $message = str_replace($secretValue, '[redacted]', $message);
        }

        return $message;
    }

    private function logSyncRunPersistence(BusinessProfileSyncRun $syncRun, string $decision): void
    {
        $this->diagnosticsLogger->debug('dataforseo.business_profile.sync_run.persisted', [
            'provider_slug' => $syncRun->provider_slug,
            'tenant_id' => $syncRun->tenant_id,
            'location_id' => $syncRun->location_id,
            'sync_run_id' => $syncRun->id,
            'task_id' => $syncRun->raw_task_id,
            'raw_task_id' => $syncRun->raw_task_id,
            'status' => $syncRun->status,
            'metadata_keys' => array_keys($syncRun->metadata ?? []),
            'decision' => $decision,
        ]);
    }

    private function storeBusinessProfileProviderPayloads(Location $location, BusinessProfileProviderInterface $provider, BusinessProfileSyncRun $syncRun, BusinessProfileSnapshot $snapshot, mixed $externalTaskId): void
    {
        if (! $provider instanceof ProvidesBusinessProfileRawPayloads || $provider->providerSlug() !== 'dataforseo') {
            return;
        }

        $taskId = filled($externalTaskId) ? (string) $externalTaskId : $syncRun->raw_task_id;
        $taskGetResponse = $provider->latestBusinessProfileTaskGetResponse();

        if ($taskGetResponse !== null) {
            $this->providerRawPayloadService->store(
                $location->tenant,
                $location,
                $provider->providerSlug(),
                'business_profile_task_get_response',
                $taskGetResponse,
                $syncRun,
                $taskId,
            );
        }

        $businessProfileResult = $provider->latestBusinessProfileResult();

        if ($businessProfileResult !== null) {
            $this->providerRawPayloadService->store(
                $location->tenant,
                $location,
                $provider->providerSlug(),
                'business_profile_result',
                $businessProfileResult,
                $snapshot,
                $taskId,
                filled($snapshot->business_name) ? $snapshot->business_name : null,
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function configuredSecretValues(): array
    {
        return collect(Arr::dot(config('services')))
            ->filter(fn (mixed $value, string $key): bool => is_string($value)
                && filled($value)
                && strlen($value) >= 4
                && str($key)->contains(['key', 'secret', 'password', 'token', 'login']))
            ->values()
            ->all();
    }
}
