<?php

namespace App\Console\Commands;

use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\BusinessProfileSyncService;
use App\Services\Greplio\LocationSeoEventOpportunityService;
use App\Services\Greplio\LocationSeoSnapshotService;
use App\Services\Greplio\LocationSeoSuggestionService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Throwable;

#[Signature('greplio:dataforseo-live-check
    {--tenant= : Tenant id, uuid, domain, or name}
    {--location= : Optional location id, uuid, or slug}
    {--operation=* : Operation(s): review_sync,business_profile,seo_snapshot,seo_events,seo_suggestions,all}
    {--list-tenants : List tenants without provider calls}
    {--dry-run : Explicitly run without provider calls; this is the default unless --execute is passed}
    {--execute : Permit live provider calls}
    {--confirm-live-provider : Confirm staging-safe live DataForSEO calls are intended}
    {--json : Emit machine-readable JSON}
    {--limit=1 : Safe max locations}
    {--timeout= : Reserved for provider clients that support per-run timeouts}')]
#[Description('Safely dry-run or explicitly execute live DataForSEO/SEO verification for one tenant/location.')]
class GreplioDataForSeoLiveCheckCommand extends Command
{
    private const OPERATIONS = [
        'review_sync',
        'business_profile',
        'seo_snapshot',
        'seo_events',
        'seo_suggestions',
    ];

    public function handle(
        ReviewSyncService $reviewSyncService,
        DataForSeoReviewProvider $reviewProvider,
        BusinessProfileSyncService $businessProfileSyncService,
        DataForSeoBusinessProfileProvider $businessProfileProvider,
        LocationSeoSnapshotService $snapshotService,
        LocationSeoEventOpportunityService $eventService,
        LocationSeoSuggestionService $suggestionService,
    ): int {
        $execute = (bool) $this->option('execute');
        $json = (bool) $this->option('json');

        if ((bool) $this->option('confirm-live-provider') && ! $execute) {
            return $this->finish(['error' => 'Use --execute with --confirm-live-provider for real provider calls.'], self::FAILURE, $json);
        }

        if ($execute && ! (bool) $this->option('confirm-live-provider')) {
            return $this->finish(['error' => 'Live provider calls require --confirm-live-provider.'], self::FAILURE, $json);
        }

        if ((bool) $this->option('list-tenants')) {
            return $this->finish(['tenants' => $this->tenantList()], self::SUCCESS, $json);
        }

        $tenant = $this->resolveTenant((string) $this->option('tenant'));

        if ($tenant === null) {
            return $this->finish(['error' => 'A valid --tenant value is required unless --list-tenants is used.'], self::FAILURE, $json);
        }

        $locations = $this->locations($tenant, (string) $this->option('location'), max(1, (int) $this->option('limit')));

        if ($locations->isEmpty()) {
            return $this->finish(['error' => 'No matching location belongs to the selected tenant.'], self::FAILURE, $json);
        }

        $payload = [
            'dry_run' => ! $execute,
            'credentials_configured' => [
                'dataforseo' => filled(config('services.dataforseo.login')) && filled(config('services.dataforseo.password')),
            ],
            'tenant' => Arr::only($tenant->only(['id', 'uuid', 'name', 'domain']), ['id', 'uuid', 'name', 'domain']),
            'operations' => $this->operations(),
            'locations' => $locations->map(fn (Location $location): array => $this->locationPayload($location))->values()->all(),
            'results' => [],
        ];
        $exitCode = self::SUCCESS;

        foreach ($locations as $location) {
            foreach ($payload['operations'] as $operation) {
                $before = $this->counts($location);

                if (! $execute) {
                    $payload['results'][] = $this->result($operation, $location, 'dry_run', $before, $before, null, 'No provider call made. Add --execute --confirm-live-provider to run staging live checks.');

                    continue;
                }

                try {
                    $providerTaskId = match ($operation) {
                        'review_sync' => $this->runReviewSync($location, $reviewSyncService, $reviewProvider),
                        'business_profile' => $this->runBusinessProfile($location, $businessProfileSyncService, $businessProfileProvider),
                        'seo_snapshot' => $this->runSeoSnapshot($location, $snapshotService),
                        'seo_events' => $this->runSeoEvents($location, $eventService),
                        'seo_suggestions' => $this->runSeoSuggestions($location, $suggestionService),
                    };

                    $payload['results'][] = $this->result($operation, $location, 'completed_or_pending', $before, $this->counts($location), $providerTaskId, $this->nextStep($operation));
                } catch (Throwable $exception) {
                    $exitCode = self::FAILURE;
                    $payload['results'][] = $this->result($operation, $location, 'failed', $before, $this->counts($location), null, $this->sanitize($exception->getMessage()));
                }
            }
        }

        return $this->finish($payload, $exitCode, $json);
    }

    private function runReviewSync(Location $location, ReviewSyncService $service, DataForSeoReviewProvider $provider): ?string
    {
        $identity = $this->identity($location);
        $syncRun = $service->sync($location, $provider, $identity, ['trigger' => 'greplio_dataforseo_live_check']);

        return $syncRun->raw_task_id;
    }

    private function runBusinessProfile(Location $location, BusinessProfileSyncService $service, DataForSeoBusinessProfileProvider $provider): ?string
    {
        $identity = $this->identity($location);
        $syncRun = $service->sync($location, $provider, $identity, ['trigger' => 'greplio_dataforseo_live_check']);

        return $syncRun->raw_task_id;
    }

    private function runSeoSnapshot(Location $location, LocationSeoSnapshotService $service): ?string
    {
        $service->sync($location, ['trigger' => 'greplio_dataforseo_live_check']);

        return $this->latestProviderTaskId($location, 'business_updates');
    }

    private function runSeoEvents(Location $location, LocationSeoEventOpportunityService $service): ?string
    {
        $service->discoverForLocation($location, ['trigger' => 'greplio_dataforseo_live_check']);

        return $this->latestProviderTaskId($location, 'local_event_search');
    }

    private function runSeoSuggestions(Location $location, LocationSeoSuggestionService $service): ?string
    {
        $service->generateForLocation($location, ['trigger' => 'greplio_dataforseo_live_check']);

        return null;
    }

    private function resolveTenant(string $value): ?Tenant
    {
        if (blank($value)) {
            return null;
        }

        return Tenant::query()
            ->where(function (Builder $query) use ($value): void {
                $query->where('id', ctype_digit($value) ? (int) $value : 0)
                    ->orWhere('uuid', $value)
                    ->orWhere('domain', $value)
                    ->orWhere('name', $value);
            })
            ->first();
    }

    /**
     * @return Collection<int, Location>
     */
    private function locations(Tenant $tenant, string $location, int $limit)
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->when(filled($location), function (Builder $query) use ($location): void {
                $query->where(function (Builder $query) use ($location): void {
                    $query->where('id', ctype_digit($location) ? (int) $location : 0)
                        ->orWhere('uuid', $location)
                        ->orWhere('slug', $location);
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    private function identity(Location $location): ?ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByRaw('case when cid is not null then 0 when place_id is not null then 1 else 2 end')
            ->first();
    }

    /**
     * @return array<int, string>
     */
    private function operations(): array
    {
        $raw = collect((array) $this->option('operation'))
            ->flatMap(fn (string $operation): array => array_map('trim', explode(',', $operation)))
            ->filter()
            ->values();

        if ($raw->isEmpty() || $raw->contains('all')) {
            return self::OPERATIONS;
        }

        return $raw->intersect(self::OPERATIONS)->values()->all();
    }

    /**
     * @return array<string, int>
     */
    private function counts(Location $location): array
    {
        return [
            'review_sync_runs' => ReviewSyncRun::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'reviews' => Review::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'business_profile_sync_runs' => BusinessProfileSyncRun::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'business_profile_snapshots' => BusinessProfileSnapshot::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'location_seo_provider_tasks' => LocationSeoProviderTask::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'location_business_posts' => LocationBusinessPost::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'location_seo_snapshots' => LocationSeoSnapshot::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'location_seo_event_opportunities' => LocationSeoEventOpportunity::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'location_seo_suggestions' => LocationSeoSuggestion::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
        ];
    }

    /**
     * @param  array<string, int>  $before
     * @param  array<string, int>  $after
     * @return array<string, mixed>
     */
    private function result(string $operation, Location $location, string $status, array $before, array $after, ?string $providerTaskId, string $message): array
    {
        return [
            'operation' => $operation,
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'location_uuid' => $location->uuid,
            'provider_task_id' => $providerTaskId,
            'status_before' => $this->latestStatus($operation, $location),
            'status_after' => $status,
            'rows_before' => $before,
            'rows_after' => $after,
            'rows_delta' => collect($after)->map(fn (int $count, string $table): int => $count - ($before[$table] ?? 0))->all(),
            'tables_affected' => array_keys(array_filter($after, fn (int $count, string $table): bool => $count !== ($before[$table] ?? 0), ARRAY_FILTER_USE_BOTH)),
            'message' => $message,
        ];
    }

    private function latestStatus(string $operation, Location $location): ?string
    {
        return match ($operation) {
            'review_sync' => ReviewSyncRun::query()->where('location_id', $location->id)->latest('updated_at')->value('status'),
            'business_profile' => BusinessProfileSyncRun::query()->where('location_id', $location->id)->latest('updated_at')->value('status'),
            'seo_snapshot', 'seo_events' => LocationSeoProviderTask::query()->where('location_id', $location->id)->latest('updated_at')->value('status'),
            default => LocationSeoSuggestion::query()->where('location_id', $location->id)->latest('updated_at')->value('status'),
        };
    }

    private function latestProviderTaskId(Location $location, string $sourceType): ?string
    {
        return LocationSeoProviderTask::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', 'dataforseo')
            ->where('source_type', $sourceType)
            ->latest('updated_at')
            ->value('task_id');
    }

    /**
     * @return array<string, mixed>
     */
    private function locationPayload(Location $location): array
    {
        return [
            'id' => $location->id,
            'uuid' => $location->uuid,
            'slug' => $location->slug,
            'name' => $location->name,
            'external_identity_configured' => $this->identity($location) !== null,
            'current_counts' => $this->counts($location),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tenantList(): array
    {
        return Tenant::query()
            ->withCount('locations')
            ->orderBy('id')
            ->limit(25)
            ->get()
            ->map(fn (Tenant $tenant): array => $tenant->only(['id', 'uuid', 'name', 'domain']) + ['locations_count' => $tenant->locations_count])
            ->all();
    }

    private function nextStep(string $operation): string
    {
        if (in_array($operation, ['review_sync', 'business_profile'], true)) {
            return 'If status is running, wait for DataForSEO readiness/pingback or run greplio:check-dataforseo-* tasks; Horizon processes follow-up jobs.';
        }

        if (in_array($operation, ['seo_snapshot', 'seo_events'], true)) {
            return 'If a provider task is pending, rerun the scheduled selector or check greplio:failed-jobs-audit --include-seo-data.';
        }

        return 'Review stored location SEO suggestions and confirm no duplicate unsafe rows were created.';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function finish(array $payload, int $exitCode, bool $json): int
    {
        $payload = $this->sanitizePayload($payload);

        if ($json) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT));

            return $exitCode;
        }

        if (isset($payload['error'])) {
            $this->error((string) $payload['error']);

            return $exitCode;
        }

        $this->line(json_encode($payload, JSON_PRETTY_PRINT));

        return $exitCode;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        return collect($payload)
            ->map(fn (mixed $value): mixed => $this->sanitizeValue($value))
            ->all();
    }

    private function sanitizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return collect($value)->map(fn (mixed $item): mixed => $this->sanitizeValue($item))->all();
        }

        if (is_string($value)) {
            return $this->sanitize($value);
        }

        return $value;
    }

    private function sanitize(string $message): string
    {
        foreach (collect(Arr::dot(config('services')))->filter(fn (mixed $value, string $key): bool => is_string($value) && filled($value) && strlen($value) >= 4 && str($key)->contains(['key', 'secret', 'password', 'token', 'login'])) as $secret) {
            $message = str_replace((string) $secret, '[redacted]', $message);
        }

        return str($message)->limit(500, '')->toString();
    }
}
