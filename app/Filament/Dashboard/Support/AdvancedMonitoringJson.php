<?php

namespace App\Filament\Dashboard\Support;

use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\ReviewSyncRun;

class AdvancedMonitoringJson
{
    /**
     * @return array<string, mixed>
     */
    public static function reviewSyncRun(ReviewSyncRun $record): array
    {
        $record->loadMissing('location');

        return [
            'type' => 'review_import_history',
            'summary' => [
                'location' => $record->location?->name,
                'status' => ReviewSyncRunResource::statusLabel($record->status),
                'reviews_found' => (int) $record->reviews_found,
                'new' => (int) $record->new_reviews_count,
                'updated' => (int) $record->updated_reviews_count,
                'started_at' => self::dateTime($record->started_at),
                'finished_at' => self::dateTime($record->finished_at),
                'error_message' => $record->error_message,
            ],
            'parent' => $record->attributesToArray(),
            'related' => [
                'location' => self::locationSummary($record->location),
                'metadata' => $record->metadata,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function businessProfileSyncRun(BusinessProfileSyncRun $record): array
    {
        $record->loadMissing(['location', 'businessProfileSnapshot']);
        $snapshot = $record->businessProfileSnapshot;

        return [
            'type' => 'google_profile_data_update',
            'summary' => [
                'location' => $record->location?->name,
                'status' => BusinessProfileSyncRunResource::statusLabel($record->status),
                'finished_at' => self::dateTime($record->finished_at),
                'rating' => $snapshot instanceof BusinessProfileSnapshot ? $snapshot->rating : null,
                'total_reviews' => $snapshot instanceof BusinessProfileSnapshot ? $snapshot->review_count : null,
                'profile_completeness' => $snapshot instanceof BusinessProfileSnapshot ? BusinessProfileSyncRunResource::profileCompletenessLabel($snapshot) : null,
                'photos' => $snapshot instanceof BusinessProfileSnapshot ? $snapshot->total_photos : null,
                'website' => $snapshot instanceof BusinessProfileSnapshot && (filled($snapshot->website) || filled($snapshot->domain)) ? 'present' : 'missing',
                'phone' => $snapshot instanceof BusinessProfileSnapshot && filled($snapshot->phone) ? 'present' : 'missing',
                'error_message' => $record->error_message,
            ],
            'parent' => $record->attributesToArray(),
            'related' => [
                'location' => self::locationSummary($record->location),
                'profile_snapshot' => $snapshot instanceof BusinessProfileSnapshot
                    ? $snapshot->attributesToArray()
                    : 'No related profile snapshot found for this run.',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function googleLiveCheck(LocationSeoProviderTask $record): array
    {
        $record->loadMissing('location');

        return [
            'type' => 'google_live_check',
            'summary' => [
                'location' => $record->location?->name,
                'status' => GoogleLiveCheckResource::statusLabel($record->status),
                'result_summary' => GoogleLiveCheckResource::resultSummary($record),
                'finished_at' => self::dateTime($record->last_checked_at ?? $record->updated_at),
            ],
            'parent' => $record->attributesToArray(),
            'related' => [
                'location' => self::locationSummary($record->location),
                'metadata' => $record->metadata,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function pretty(array $payload): string
    {
        return json_encode(self::redact($payload), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    public static function redact(mixed $value, string $key = ''): mixed
    {
        if (self::isSensitiveKey($key)) {
            return '[redacted]';
        }

        if (is_array($value)) {
            $redacted = [];
            $count = 0;
            $originalCount = count($value);

            foreach ($value as $childKey => $childValue) {
                if ($count >= 100) {
                    $redacted['_truncated'] = true;
                    $redacted['_original_count'] = $originalCount;

                    break;
                }

                $redacted[$childKey] = self::redact($childValue, (string) $childKey);
                $count++;
            }

            return $redacted;
        }

        if (is_string($value) && strlen($value) > 2000) {
            return substr($value, 0, 2000).'... [truncated]';
        }

        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $key = strtolower($key);

        foreach (['key', 'token', 'secret', 'password', 'authorization', 'auth', 'credential', 'signature', 'webhook', 'bearer', 'api_key', 'access_token', 'refresh_token', 'email', 'phone'] as $needle) {
            if (str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function locationSummary(?Location $location): ?array
    {
        if ($location === null) {
            return null;
        }

        return [
            'id' => $location->id,
            'name' => $location->name,
            'city' => $location->city,
            'state' => $location->state,
            'country' => $location->country,
            'formatted_address' => $location->formatted_address,
        ];
    }

    private static function dateTime(mixed $value): ?string
    {
        return $value?->toISOString();
    }
}
