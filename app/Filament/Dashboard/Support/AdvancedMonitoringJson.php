<?php

namespace App\Filament\Dashboard\Support;

use App\Filament\Dashboard\Resources\BusinessProfileSyncRuns\BusinessProfileSyncRunResource;
use App\Filament\Dashboard\Resources\GoogleLiveChecks\GoogleLiveCheckResource;
use App\Filament\Dashboard\Resources\ReviewSyncRuns\ReviewSyncRunResource;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\ProviderRawPayload;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

class AdvancedMonitoringJson
{
    private const NO_STORED_RESPONSE_MESSAGE = 'No stored full response JSON found for this record.';

    /**
     * @return array<string, mixed>
     */
    public static function reviewSyncRun(ReviewSyncRun $record): array
    {
        $record->loadMissing('location');
        $payloads = self::providerPayloadsForSource($record, [
            'reviews_task_get_response',
            'reviews_result_summary',
            'review_item',
        ]);
        $reviews = self::reviewsForSyncRun($record, $payloads);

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
            'parent_record' => $record->attributesToArray(),
            'related_records' => [
                'location' => self::locationSummary($record->location),
                'provider_payload_records' => self::payloadRecordSummaries($payloads),
                'imported_reviews' => [
                    'count' => $reviews->count(),
                    'ids' => $reviews->pluck('id')->values()->all(),
                    'external_review_ids' => $reviews->pluck('external_review_id')->values()->all(),
                    'source_payload_hashes' => $reviews->pluck('source_payload_hash')->filter()->values()->all(),
                ],
                'metadata' => $record->metadata,
            ],
            'response_json' => self::responseJson($payloads),
            'response_data' => self::responseData($payloads),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function businessProfileSyncRun(BusinessProfileSyncRun $record): array
    {
        $record->loadMissing(['location', 'businessProfileSnapshot']);
        $snapshot = $record->businessProfileSnapshot;
        $payloads = self::providerPayloadsForSource($record, [
            'business_profile_task_get_response',
            'business_profile_result',
        ]);

        if ($snapshot instanceof BusinessProfileSnapshot) {
            $payloads = $payloads
                ->merge(self::providerPayloadsForSource($snapshot, ['business_profile_result']))
                ->unique('id')
                ->values();
        }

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
            'parent_record' => $record->attributesToArray(),
            'related_records' => [
                'location' => self::locationSummary($record->location),
                'profile_snapshot' => $snapshot instanceof BusinessProfileSnapshot
                    ? $snapshot->attributesToArray()
                    : 'No related profile snapshot found for this run.',
                'provider_payload_records' => self::payloadRecordSummaries($payloads),
            ],
            'response_json' => self::responseJson($payloads, $snapshot instanceof BusinessProfileSnapshot ? [
                'profile_snapshot_raw_payload' => $snapshot->raw_payload,
            ] : []),
            'response_data' => self::responseData($payloads, $snapshot instanceof BusinessProfileSnapshot ? [
                'profile_snapshot_raw_payload' => self::extractNestedData($snapshot->raw_payload),
                'stored_profile_fields' => [
                    'business_name' => $snapshot->business_name,
                    'rating' => $snapshot->rating,
                    'total_reviews' => $snapshot->review_count,
                    'address' => $snapshot->address,
                    'website' => $snapshot->website,
                    'domain' => $snapshot->domain,
                    'phone' => $snapshot->phone,
                    'primary_category' => $snapshot->primary_category,
                    'additional_categories' => $snapshot->additional_categories,
                    'photos' => $snapshot->total_photos,
                    'opening_hours' => $snapshot->work_hours,
                    'profile_completeness' => BusinessProfileSyncRunResource::profileCompletenessLabel($snapshot),
                ],
            ] : []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function googleLiveCheck(LocationSeoProviderTask $record): array
    {
        $record->loadMissing('location');
        $payloads = self::providerPayloadsForLiveCheck($record);

        return [
            'type' => 'google_live_check',
            'summary' => [
                'location' => $record->location?->name,
                'status' => GoogleLiveCheckResource::statusLabel($record->status),
                'result_summary' => GoogleLiveCheckResource::resultSummary($record),
                'finished_at' => self::dateTime($record->last_checked_at ?? $record->updated_at),
            ],
            'parent_record' => $record->attributesToArray(),
            'related_records' => [
                'location' => self::locationSummary($record->location),
                'provider_payload_records' => self::payloadRecordSummaries($payloads),
                'metadata' => $record->metadata,
            ],
            'response_json' => self::responseJson($payloads),
            'response_data' => self::responseData($payloads, [
                'stored_result_summary' => [
                    'source_type' => $record->source_type,
                    'status' => GoogleLiveCheckResource::statusLabel($record->status),
                    'result_summary' => GoogleLiveCheckResource::resultSummary($record),
                    'metadata' => $record->metadata,
                ],
            ]),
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
     * @param  array<int, string>  $payloadTypes
     * @return EloquentCollection<int, ProviderRawPayload>
     */
    private static function providerPayloadsForSource(Model $source, array $payloadTypes): EloquentCollection
    {
        $query = ProviderRawPayload::query()
            ->where('tenant_id', $source->getAttribute('tenant_id'))
            ->whereIn('payload_type', $payloadTypes)
            ->where(function ($query) use ($source): void {
                $query->where(function ($query) use ($source): void {
                    $query->where('source_type', class_basename($source))
                        ->where('source_id', $source->getKey());
                });

                $taskId = $source->getAttribute('raw_task_id') ?? $source->getAttribute('task_id');

                if (filled($taskId)) {
                    $query->orWhere('external_task_id', (string) $taskId);
                }
            });

        if ($source->getAttribute('location_id') !== null) {
            $query->where('location_id', $source->getAttribute('location_id'));
        }

        return $query->latest('received_at')->limit(25)->get();
    }

    /**
     * @return EloquentCollection<int, ProviderRawPayload>
     */
    private static function providerPayloadsForLiveCheck(LocationSeoProviderTask $record): EloquentCollection
    {
        $payloadTypes = match ($record->source_type) {
            'business_updates' => ['business_updates_task_get_response'],
            'local_event_search' => ['location_seo_event_search_task_get_response'],
            default => [
                'business_updates_task_get_response',
                'location_seo_event_search_task_get_response',
            ],
        };

        return self::providerPayloadsForSource($record, $payloadTypes);
    }

    /**
     * @param  EloquentCollection<int, ProviderRawPayload>  $payloads
     * @return EloquentCollection<int, Review>
     */
    private static function reviewsForSyncRun(ReviewSyncRun $record, EloquentCollection $payloads): EloquentCollection
    {
        $hashes = $payloads
            ->where('payload_type', 'review_item')
            ->pluck('payload_hash')
            ->filter()
            ->values();

        $query = Review::query()
            ->where('tenant_id', $record->tenant_id)
            ->where('location_id', $record->location_id);

        if ($hashes->isNotEmpty()) {
            $query->whereIn('source_payload_hash', $hashes);
        } else {
            $query->whereRaw('1 = 0');
        }

        return $query->latest('source_synced_at')->limit(50)->get();
    }

    /**
     * @param  EloquentCollection<int, ProviderRawPayload>  $payloads
     * @return array<int, array<string, mixed>>
     */
    private static function payloadRecordSummaries(EloquentCollection $payloads): array
    {
        return $payloads
            ->map(fn (ProviderRawPayload $payload): array => [
                'id' => $payload->id,
                'payload_type' => $payload->payload_type,
                'source_type' => $payload->source_type,
                'source_id' => $payload->source_id,
                'external_task_id' => $payload->external_task_id,
                'external_object_id' => $payload->external_object_id,
                'payload_hash' => $payload->payload_hash,
                'received_at' => self::dateTime($payload->received_at),
                'expires_at' => self::dateTime($payload->expires_at),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  EloquentCollection<int, ProviderRawPayload>  $payloads
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>|string
     */
    private static function responseJson(EloquentCollection $payloads, array $extra = []): array|string
    {
        $responses = $payloads
            ->mapWithKeys(fn (ProviderRawPayload $payload): array => [
                $payload->payload_type.'#'.$payload->id => $payload->payload_json,
            ])
            ->all();

        $responses = array_merge($responses, array_filter($extra, fn (mixed $value): bool => filled($value)));

        return $responses === [] ? self::NO_STORED_RESPONSE_MESSAGE : $responses;
    }

    /**
     * @param  EloquentCollection<int, ProviderRawPayload>  $payloads
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>|string
     */
    private static function responseData(EloquentCollection $payloads, array $extra = []): array|string
    {
        $data = $payloads
            ->mapWithKeys(fn (ProviderRawPayload $payload): array => [
                $payload->payload_type.'#'.$payload->id => self::extractNestedData($payload->payload_json),
            ])
            ->all();

        $data = array_merge($data, array_filter($extra, fn (mixed $value): bool => filled($value)));

        return $data === [] ? self::NO_STORED_RESPONSE_MESSAGE : $data;
    }

    private static function extractNestedData(mixed $payload): mixed
    {
        if (! is_array($payload)) {
            return $payload;
        }

        return [
            'data' => data_get($payload, 'data'),
            'tasks_data' => collect((array) data_get($payload, 'tasks', []))
                ->map(fn (mixed $task): mixed => is_array($task) ? data_get($task, 'data') : null)
                ->filter(fn (mixed $value): bool => filled($value))
                ->values()
                ->all(),
            'result' => data_get($payload, 'tasks.0.result') ?? data_get($payload, 'result'),
            'items' => data_get($payload, 'tasks.0.result.0.items') ?? data_get($payload, 'items'),
            'payload' => $payload,
        ];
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
