<?php

namespace App\Filament\Dashboard\Support;

use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\ReviewSyncRun;

class AdvancedMonitoringRecordDetails
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public static function reviewSyncRunSections(ReviewSyncRun $record): array
    {
        $record->loadMissing('location');

        return [
            [
                'heading' => __('Summary'),
                'rows' => [
                    __('Location') => $record->location?->name ?? __('Unknown location'),
                    __('Status') => ReviewSyncRunResource::statusLabel($record->status),
                    __('Reviews Found') => (string) (int) $record->reviews_found,
                    __('New') => (string) (int) $record->new_reviews_count,
                    __('Updated') => (string) (int) $record->updated_reviews_count,
                    __('Started At') => self::dateTime($record->started_at),
                    __('Finished At') => self::dateTime($record->finished_at),
                    __('Error') => filled($record->error_message) ? $record->error_message : __('None'),
                ],
            ],
            [
                'heading' => __('Parent record JSON'),
                'json' => self::prettyJson($record->attributesToArray()),
            ],
            [
                'heading' => __('Related data JSON'),
                'json' => self::prettyJson([
                    'location' => self::locationSummary($record->location),
                    'metadata' => $record->metadata,
                    'timestamps' => [
                        'created_at' => self::dateTime($record->created_at),
                        'updated_at' => self::dateTime($record->updated_at),
                    ],
                ]),
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function businessProfileSyncRunSections(BusinessProfileSyncRun $record): array
    {
        $record->loadMissing(['location', 'businessProfileSnapshot']);
        $snapshot = $record->businessProfileSnapshot;

        return [
            [
                'heading' => __('Summary'),
                'rows' => [
                    __('Location') => $record->location?->name ?? __('Unknown location'),
                    __('Status') => BusinessProfileSyncRunResource::statusLabel($record->status),
                    __('Finished At') => self::dateTime($record->finished_at),
                    __('Rating') => $snapshot instanceof BusinessProfileSnapshot && $snapshot->rating !== null ? number_format((float) $snapshot->rating, 1) : __('Not available'),
                    __('Total reviews') => $snapshot instanceof BusinessProfileSnapshot && $snapshot->review_count !== null ? number_format((int) $snapshot->review_count) : __('Not available'),
                    __('Profile completeness') => $snapshot instanceof BusinessProfileSnapshot ? BusinessProfileSyncRunResource::profileCompletenessLabel($snapshot) : __('Not available'),
                    __('Photos') => $snapshot instanceof BusinessProfileSnapshot && $snapshot->total_photos !== null ? number_format((int) $snapshot->total_photos) : __('Not available'),
                    __('Website') => $snapshot instanceof BusinessProfileSnapshot && (filled($snapshot->website) || filled($snapshot->domain)) ? __('Present') : __('Missing'),
                    __('Phone') => $snapshot instanceof BusinessProfileSnapshot && filled($snapshot->phone) ? __('Present') : __('Missing'),
                    __('Error') => filled($record->error_message) ? $record->error_message : __('None'),
                ],
            ],
            [
                'heading' => __('Parent record JSON'),
                'json' => self::prettyJson($record->attributesToArray()),
            ],
            [
                'heading' => __('Related profile data JSON'),
                'empty' => $snapshot instanceof BusinessProfileSnapshot ? null : __('No related profile snapshot found for this run.'),
                'json' => $snapshot instanceof BusinessProfileSnapshot ? self::prettyJson($snapshot->attributesToArray()) : null,
            ],
            [
                'heading' => __('Related location data'),
                'json' => self::prettyJson([
                    'location' => self::locationSummary($record->location),
                ]),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function prettyJson(array $data): string
    {
        return json_encode(self::redact($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    public static function redact(mixed $value, string $key = ''): mixed
    {
        if (self::isSensitiveKey($key)) {
            return '[redacted]';
        }

        if (is_array($value)) {
            $redacted = [];
            $count = 0;

            foreach ($value as $childKey => $childValue) {
                if ($count >= 100) {
                    $redacted['_truncated'] = true;
                    $redacted['_original_count'] = count($value);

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

        foreach (['key', 'token', 'secret', 'password', 'authorization', 'auth', 'credential', 'signature', 'webhook', 'email', 'phone', 'task', 'raw_task_id'] as $needle) {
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

    private static function dateTime(mixed $value): string
    {
        return $value?->format(config('app.datetime_format')) ?? '-';
    }
}
