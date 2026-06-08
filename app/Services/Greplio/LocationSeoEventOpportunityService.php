<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoProviderTask;
use App\Services\Greplio\LocationSeoEvents\LocalEventDiscoveryProviderInterface;
use App\Services\Greplio\LocationSeoEvents\SeasonalOpportunityCalendarService;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Str;

class LocationSeoEventOpportunityService
{
    public function __construct(
        private LocalEventDiscoveryProviderInterface $localEventDiscoveryProvider,
        private SeasonalOpportunityCalendarService $seasonalCalendarService,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{events_discovered: int, seasonal_opportunities: int, skipped: int, local_events_discovered: int, seasonal_opportunities_created: int, seasonal_duplicates_skipped: int, local_event_search_skipped_or_failed: int, provider_pending: bool}
     */
    public function discoverForLocation(Location $location, array $options = []): array
    {
        $events = [];
        $seasonal = [];
        $localSearchSkippedOrFailed = 0;
        $providerPending = false;

        if (config('services.greplio.location_seo_event_intelligence_enabled', true) && ! ($options['seasonal_only'] ?? false)) {
            try {
                $pendingTask = $this->pendingTask($location, 'local_event_search');
                $events = $this->localEventDiscoveryProvider->discover($location, $pendingTask === null ? $options : ($options + ['task_id' => $pendingTask->task_id]));

                $pendingTask?->update([
                    'status' => 'completed',
                    'last_checked_at' => now(),
                ]);
            } catch (ReviewProviderNotReadyException $exception) {
                $providerPending = true;
                $localSearchSkippedOrFailed++;
                if (filled($exception->taskId)) {
                    $this->storePendingTask($location, 'local_event_search', (string) $exception->taskId);
                }
                $events = [];
            } catch (\Throwable) {
                $localSearchSkippedOrFailed++;
                $events = [];
            }
        }

        if (config('services.greplio.location_seo_seasonal_calendar_enabled', true)) {
            $seasonal = $this->seasonalCalendarService->opportunities(
                $location,
                (int) ($options['lookahead_days'] ?? config('services.greplio.location_seo_event_lookahead_days', 45)),
            );
        }

        if ($options['dry_run'] ?? false) {
            return [
                'events_discovered' => count($events),
                'seasonal_opportunities' => count($seasonal),
                'skipped' => 0,
                'local_events_discovered' => count($events),
                'seasonal_opportunities_created' => count($seasonal),
                'seasonal_duplicates_skipped' => 0,
                'local_event_search_skipped_or_failed' => $localSearchSkippedOrFailed,
                'provider_pending' => $providerPending,
            ];
        }

        $localStore = $this->store($location, $events);
        $seasonalStore = $this->store($location, $seasonal);

        return [
            'events_discovered' => $localStore['created_or_updated'],
            'seasonal_opportunities' => $seasonalStore['created_or_updated'],
            'skipped' => $localStore['skipped'] + $seasonalStore['skipped'],
            'local_events_discovered' => $localStore['created_or_updated'],
            'seasonal_opportunities_created' => $seasonalStore['created'],
            'seasonal_duplicates_skipped' => $seasonalStore['duplicates'],
            'local_event_search_skipped_or_failed' => $localSearchSkippedOrFailed,
            'provider_pending' => $providerPending,
        ];
    }

    public function mark(LocationSeoEventOpportunity $opportunity, string $status): LocationSeoEventOpportunity
    {
        $opportunity->update(['status' => $status]);

        return $opportunity->refresh();
    }

    /**
     * @param  array<int, array<string, mixed>>  $opportunities
     * @return array{created_or_updated: int, created: int, duplicates: int, skipped: int}
     */
    private function store(Location $location, array $opportunities): array
    {
        $count = 0;
        $created = 0;
        $duplicates = 0;
        $skipped = 0;

        foreach ($opportunities as $data) {
            if (! $this->isSafeOpportunity($data)) {
                $skipped++;

                continue;
            }

            $opportunity = LocationSeoEventOpportunity::query()->firstOrNew([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'source_type' => $data['source_type'],
                'title' => $data['title'],
                'event_date' => $data['event_date'] ?? null,
                'source_domain' => $data['source_domain'] ?? null,
            ]);

            if ($opportunity->exists) {
                $duplicates++;
            } else {
                $created++;
            }

            $opportunity->fill([
                'summary' => $data['summary'] ?? null,
                'start_date' => $data['start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
                'city' => $data['city'] ?? $location->city,
                'state' => $data['state'] ?? $location->state,
                'country' => $data['country'] ?? $location->country,
                'category_match' => $data['category_match'] ?? null,
                'source_url' => $data['source_url'] ?? null,
                'source_domain' => $data['source_domain'] ?? null,
                'relevance_score' => (int) ($data['relevance_score'] ?? 0),
                'confidence_score' => (int) ($data['confidence_score'] ?? 0),
                'status' => 'discovered',
                'discovered_at' => $data['discovered_at'] ?? now(),
                'metadata' => $this->safeMetadata($data['metadata'] ?? []),
            ])->save();

            $count++;
        }

        return [
            'created_or_updated' => $count,
            'created' => $created,
            'duplicates' => $duplicates,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isSafeOpportunity(array $data): bool
    {
        if (blank($data['title'] ?? null) || blank($data['source_type'] ?? null)) {
            return false;
        }

        if (($data['source_type'] ?? null) === 'local_event_search') {
            return filled($data['source_url'] ?? null)
                && filled($data['source_domain'] ?? null)
                && (int) ($data['confidence_score'] ?? 0) >= 45
                && Str::of((string) $data['source_url'])->startsWith(['https://', 'http://']);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function safeMetadata(array $metadata): array
    {
        return collect($metadata)->only(['source_title', 'safe_note'])->all();
    }

    private function pendingTask(Location $location, string $sourceType): ?LocationSeoProviderTask
    {
        return LocationSeoProviderTask::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', 'dataforseo')
            ->where('source_type', $sourceType)
            ->where('status', 'pending')
            ->latest('created_at')
            ->first();
    }

    private function storePendingTask(Location $location, string $sourceType, string $taskId): void
    {
        LocationSeoProviderTask::query()->updateOrCreate([
            'provider' => 'dataforseo',
            'task_id' => $taskId,
        ], [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source_type' => $sourceType,
            'status' => 'pending',
            'last_checked_at' => now(),
            'metadata' => [
                'safe_note' => 'DataForSEO task pending; fallback seasonal opportunities can still be generated.',
            ],
        ]);
    }
}
