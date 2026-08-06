<?php

namespace App\Services\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSnapshot;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessUpdatesProvider;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

class LocationSeoSnapshotService
{
    public function __construct(
        private DataForSeoBusinessUpdatesProvider $businessUpdatesProvider,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{snapshot: ?LocationSeoSnapshot, posts_synced: int, skipped: bool}
     */
    public function sync(Location $location, array $options = []): array
    {
        $postsSynced = 0;

        if (! ($options['skip_posts'] ?? false)) {
            try {
                $postsSynced = $this->syncPosts($location, $options);
            } catch (ReviewProviderNotReadyException $exception) {
                if (filled($exception->taskId)) {
                    $this->storePendingTask($location, (string) $exception->taskId);
                }

                Log::info('location_seo.business_updates.not_ready', [
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'task_id' => $exception->taskId,
                ]);
            } catch (\Throwable $exception) {
                Log::warning('location_seo.business_updates.failed', [
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'exception_class' => $exception::class,
                    'message' => $this->safeExceptionMessage($exception->getMessage()),
                ]);
            }
        }

        if ($options['dry_run'] ?? false) {
            return ['snapshot' => null, 'posts_synced' => $postsSynced, 'skipped' => false];
        }

        return [
            'snapshot' => $this->buildSnapshot($location),
            'posts_synced' => $postsSynced,
            'skipped' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function syncPosts(Location $location, array $options = []): int
    {
        if ($options['dry_run'] ?? false) {
            return 0;
        }

        $identity = $this->identity($location);
        $pendingTask = LocationSeoProviderTask::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('provider', 'dataforseo')
            ->where('source_type', 'business_updates')
            ->where('status', 'pending')
            ->latest('created_at')
            ->first();

        if ($pendingTask !== null) {
            $options['task_id'] = $pendingTask->task_id;
        }

        $posts = $this->businessUpdatesProvider->fetchPosts($location, $identity, $options);

        $pendingTask?->update([
            'status' => 'completed',
            'last_checked_at' => now(),
        ]);

        $count = 0;

        foreach ($posts as $post) {
            LocationBusinessPost::query()->updateOrCreate([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'provider_post_hash' => $post['provider_post_hash'],
            ], [
                'source' => 'dataforseo',
                'post_text' => $post['post_text'] ?? null,
                'post_date' => $post['post_date'] ?? null,
                'post_url' => $post['post_url'] ?? null,
                'image_count' => (int) ($post['image_count'] ?? 0),
                'post_type' => $post['post_type'] ?? null,
                'source_synced_at' => $post['source_synced_at'] ?? now(),
                'metadata' => Arr::only($post['metadata'] ?? [], ['has_image']),
            ]);

            $count++;
        }

        return $count;
    }

    public function buildSnapshot(Location $location): LocationSeoSnapshot
    {
        $profile = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();
        $latestPostAt = LocationBusinessPost::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->max('post_date');
        $categories = array_values(array_filter([
            $profile?->primary_category,
            ...($profile?->additional_categories ?? []),
        ]));
        $missing = $this->missingProfileFields($location, $profile);
        $totalFields = 8;
        $score = (int) round((($totalFields - count($missing)) / $totalFields) * 100);

        return LocationSeoSnapshot::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_profile_snapshot_id' => $profile?->id,
            'source' => 'dataforseo',
            'posts_count' => LocationBusinessPost::query()->where('tenant_id', $location->tenant_id)->where('location_id', $location->id)->count(),
            'latest_post_at' => $latestPostAt,
            'days_since_latest_post' => $latestPostAt === null ? null : now()->diffInDays($latestPostAt),
            'main_image_present' => $profile === null ? null : filled($profile->main_image_url),
            'logo_present' => (bool) data_get($profile?->raw_payload, 'logo'),
            'total_photos' => $profile?->total_photos,
            'rating' => $profile?->rating,
            'review_count' => $profile?->review_count,
            'categories' => $categories,
            'profile_completeness_score' => max(0, min(100, $score)),
            'missing_profile_fields' => $missing,
            'synced_at' => now(),
            'metadata' => [
                'business_name_present' => filled($profile?->business_name ?: $location->name),
                'safe_photo_signals_only' => true,
            ],
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function missingProfileFields(Location $location, ?BusinessProfileSnapshot $profile): array
    {
        return collect([
            'business_description' => static::profileFieldPresent($profile, 'description', $location, 'description'),
            'business_categories' => static::profileFieldPresent($profile, 'primary_category', $location, 'primary_category'),
            'website' => static::profileFieldPresent($profile, 'website', $location, 'website'),
            'phone' => static::profileFieldPresent($profile, 'phone', $location, 'phone'),
            'address' => static::profileFieldPresent($profile, 'address', $location, 'address'),
            'hours' => static::hoursArePresent($profile),
            'main_image' => static::profileFieldPresent($profile, 'main_image_url', $location, 'main_image_url'),
            'photos' => static::profileFieldPresent($profile, 'total_photos', $location, 'total_photos'),
        ])
            ->filter(fn (bool $present): bool => ! $present)
            ->keys()
            ->values()
            ->all();
    }

    private static function profileFieldPresent(?BusinessProfileSnapshot $profile, string $field, ?Location $location, string $locationField): bool
    {
        if ($profile !== null && filled($profile->{$field})) {
            return true;
        }

        if ($location !== null && filled($location->{$locationField})) {
            return true;
        }

        // Fallback: check raw_payload for the field
        if ($profile !== null && filled(data_get($profile->raw_payload, $field))) {
            return true;
        }

        return false;
    }

    /**
     * Check for business hours across multiple possible storage locations.
     */
    private static function hoursArePresent(?BusinessProfileSnapshot $profile): bool
    {
        // 1. Direct work_hours column
        if ($profile !== null && filled($profile->work_hours)) {
            return true;
        }

        // 2. DataForSEO raw_payload work_time.work_hours (nested)
        if ($profile !== null && filled(data_get($profile->raw_payload, 'work_time.work_hours'))) {
            return true;
        }

        // 3. Direct raw_payload work_hours
        if ($profile !== null && filled(data_get($profile->raw_payload, 'work_hours'))) {
            return true;
        }

        // 4. Raw payload popular_times indicates known schedule
        if ($profile !== null && filled(data_get($profile->raw_payload, 'popular_times'))) {
            return true;
        }

        return false;
    }

    private function identity(Location $location): ?ExternalLocationIdentity
    {
        return ExternalLocationIdentity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByRaw('case when cid is not null then 0 when place_id is not null then 1 else 2 end')
            ->first();
    }

    private function safeExceptionMessage(string $message): string
    {
        foreach (collect(Arr::dot(config('services')))->filter(fn (mixed $value, string $key): bool => is_string($value) && filled($value) && str($key)->contains(['key', 'secret', 'password', 'token', 'login'])) as $secret) {
            $message = str_replace((string) $secret, '[redacted]', $message);
        }

        return $message;
    }

    private function storePendingTask(Location $location, string $taskId): void
    {
        LocationSeoProviderTask::query()->updateOrCreate([
            'provider' => 'dataforseo',
            'task_id' => $taskId,
        ], [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source_type' => 'business_updates',
            'status' => 'pending',
            'last_checked_at' => now(),
            'metadata' => [
                'safe_note' => 'DataForSEO Business Profile updates task pending.',
            ],
        ]);
    }
}
