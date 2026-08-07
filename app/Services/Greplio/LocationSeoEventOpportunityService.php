<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoProviderTask;
use App\Services\Greplio\LocationSeoEvents\LocalEventDiscoveryProviderInterface;
use App\Services\Greplio\LocationSeoEvents\SeasonalOpportunityCalendarService;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LocationSeoEventOpportunityService
{
    public function __construct(
        private LocalEventDiscoveryProviderInterface $localEventDiscoveryProvider,
        private SeasonalOpportunityCalendarService $seasonalCalendarService,
        private LocationSeoEventOpportunityDateParser $dateParser,
        private LocationSeoEventOpportunityQualityService $qualityService,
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

    /**
     * Compute duplicate groups across all opportunities for a tenant.
     *
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    public function assignDuplicateGroups(Collection $opportunities): int
    {
        $groups = $opportunities->groupBy(fn ($o) => $this->duplicateGroupKey($o));
        $updated = 0;

        foreach ($groups as $group) {
            $count = $group->count();
            if ($count <= 1) {
                $first = $group->first();
                if ($first->duplicate_count !== 1 || ! $first->is_duplicate_canonical) {
                    $first->forceFill([
                        'duplicate_group_key' => $this->duplicateGroupKey($first),
                        'duplicate_rank' => 1,
                        'is_duplicate_canonical' => true,
                        'duplicate_count' => 1,
                        'duplicate_hidden_from_default_queue' => false,
                    ])->save();
                    $updated++;
                }

                continue;
            }

            $sorted = $group->sortByDesc(function (LocationSeoEventOpportunity $o): int {
                $score = 0;
                if ($o->event_date !== null) {
                    $score += 1000;
                }
                if ($o->actionability === 'ready_to_generate') {
                    $score += 500;
                }
                $score += (int) ($o->actionability_score ?? 0);
                $score += (int) ($o->quality_score ?? 0);
                $score += (int) ($o->confidence_score ?? 0);

                return $score;
            })->values();

            $groupKey = $this->duplicateGroupKey($group->first());
            $rank = 0;

            foreach ($sorted as $opportunity) {
                $rank++;
                $isCanonical = $rank === 1;

                $opportunity->forceFill([
                    'duplicate_group_key' => $groupKey,
                    'duplicate_rank' => $rank,
                    'is_duplicate_canonical' => $isCanonical,
                    'duplicate_count' => $count,
                    'duplicate_hidden_from_default_queue' => ! $isCanonical,
                ])->save();
                $updated++;
            }
        }

        return $updated;
    }

    public function updateDefaultQueueVisibility(LocationSeoEventOpportunity $opportunity): LocationSeoEventOpportunity
    {
        $classification = $this->qualityService->classify($opportunity);
        $actionability = $classification['actionability'];
        $hiddenReasons = [];

        if (in_array($actionability, ['source_page_only', 'outdated', 'weak'], true)) {
            $hiddenReasons[] = "actionability:{$actionability}";
        }

        if ($opportunity->duplicate_hidden_from_default_queue) {
            $hiddenReasons[] = 'duplicate_non_canonical';
        }

        $visible = empty($hiddenReasons);

        $opportunity->forceFill([
            'default_queue_visible' => $visible,
            'default_queue_hidden_reason' => $visible ? null : implode('; ', $hiddenReasons),
        ])->save();

        return $opportunity->refresh();
    }

    public function applyParsedDates(LocationSeoEventOpportunity $opportunity): LocationSeoEventOpportunity
    {
        if ($opportunity->event_date !== null) {
            return $opportunity;
        }

        $metadataNote = data_get($opportunity->metadata, 'source_title') ?? data_get($opportunity->metadata, 'safe_note');
        $result = $this->dateParser->parse(
            (string) $opportunity->title,
            (string) ($opportunity->summary ?? ''),
            (string) ($metadataNote ?? ''),
        );

        $opportunity->forceFill([
            'date_text_raw' => $result['date_text_raw'],
            'date_parse_confidence' => $result['date_parse_confidence'],
            'parsed_event_start_date' => $result['start_date'],
            'parsed_event_end_date' => $result['end_date'],
        ]);

        if ($result['event_date'] !== null && $result['date_parse_confidence'] >= 75) {
            $opportunity->event_date = $result['event_date'];
        }

        $opportunity->save();

        return $opportunity->refresh();
    }

    public function duplicateGroupKey(LocationSeoEventOpportunity $opportunity): string
    {
        $title = $this->normalizeTitle($opportunity->title);
        $domain = Str::lower(trim((string) $opportunity->source_domain));
        $url = $this->normalizeUrl($opportunity->source_url);

        $parts = [
            $opportunity->tenant_id,
            $opportunity->location_id,
            $domain,
            $opportunity->source_type,
            $title,
        ];

        if ($url !== null) {
            $parts[] = $url;
        }

        return hash('sha256', implode('|', $parts));
    }

    private function normalizeTitle(string $title): string
    {
        return Str::of($title)
            ->lower()
            ->trim()
            ->replaceMatches('/\s+/', ' ')
            ->rtrim('!.,;:')
            ->toString();
    }

    private function normalizeUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        return Str::of($url)
            ->lower()
            ->trim()
            ->replaceMatches('/[?&](utm_source|utm_medium|utm_campaign|utm_content|utm_term|fbclid|gclid|ref|source)=[^&]*/i', '')
            ->rtrim('?&')
            ->toString();
    }
}
