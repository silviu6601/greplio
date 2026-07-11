<?php

namespace App\Services\Greplio\ReviewProviders\DataForSeo;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\DataForSeoLocationParameterBuilder;
use App\Services\Greplio\DataForSeoReviewPingbackUrlService;
use App\Services\Greplio\GoogleMapsCidService;
use App\Services\Greplio\ReviewProviders\Contracts\ProvidesReviewRawPayloads;
use App\Services\Greplio\ReviewProviders\Contracts\ProvidesReviewSyncMetadata;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Throwable;

class DataForSeoReviewProvider implements ProvidesReviewRawPayloads, ProvidesReviewSyncMetadata, ReviewProviderInterface
{
    private ?string $latestTaskId = null;

    private ?string $latestPingbackUrl = null;

    private ?int $latestStatusCode = null;

    private ?string $latestIdentifierType = null;

    private ?string $latestTaskIdSource = null;

    private bool $latestTaskWasCreated = false;

    /**
     * @var array<int, string>
     */
    private array $latestTaskIds = [];

    /**
     * @var array<string, mixed>
     */
    private array $latestLocationMetadata = [];

    /**
     * @var array<string, mixed>|null
     */
    private ?array $latestTaskGetResponse = null;

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $latestResultSummaries = [];

    public function __construct(
        private DataForSeoClient $client,
        private DataForSeoReviewPingbackUrlService $pingbackUrlService,
        private GoogleMapsCidService $googleMapsCidService,
        private DataForSeoDiagnosticsLogger $diagnosticsLogger,
        private DataForSeoLocationParameterBuilder $locationParameterBuilder,
    ) {}

    public function providerSlug(): string
    {
        return 'dataforseo';
    }

    public function supportsReplyPublishing(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    public function fetchReviews(Location $location, ?ExternalLocationIdentity $identity = null, array $options = []): array
    {
        $this->latestTaskId = null;
        $this->latestPingbackUrl = null;
        $this->latestStatusCode = null;
        $this->latestIdentifierType = null;
        $this->latestTaskIdSource = null;
        $this->latestTaskWasCreated = false;
        $this->latestTaskIds = [];
        $this->latestLocationMetadata = [];
        $this->latestTaskGetResponse = null;
        $this->latestResultSummaries = [];

        if (filled($options['task_id'] ?? null)) {
            $this->latestTaskId = (string) $options['task_id'];
        } else {
            [$identifierKey, $identifierValue] = $this->resolveIdentifier($identity);
            $this->latestIdentifierType = $identifierKey;
            $locationPayload = $this->locationParameterBuilder->payload($location, $options);
            $locationMetadata = $this->locationParameterBuilder->metadata($locationPayload);
            $this->latestLocationMetadata = $locationMetadata;
            $payload = $locationPayload + [
                'language_name' => (string) ($options['language_name'] ?? $options['language'] ?? 'English'),
                'depth' => (int) ($options['depth'] ?? 10),
                'sort_by' => 'newest',
                $identifierKey => $identifierValue,
            ];

            if (filled($options['review_sync_run_id'] ?? null)) {
                $payload['tag'] = 'review_sync_run:'.$options['review_sync_run_id'];
            }

            $pingbackUrl = $this->pingbackUrlService->pingbackUrl();

            if ($pingbackUrl !== null) {
                $payload['pingback_url'] = $pingbackUrl;
                $this->latestPingbackUrl = $pingbackUrl;
            }

            $this->diagnosticsLogger->debug('dataforseo.reviews.task_post.request', [
                'provider_slug' => $this->providerSlug(),
                'endpoint' => '/v3/business_data/google/reviews/task_post',
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'identity_id' => $identity?->id,
                'identifier_type' => $identifierKey,
                'has_cid' => $identifierKey === 'cid',
                'has_place_id' => filled($identity?->place_id),
                'location_parameter_type' => $locationMetadata['location_parameter_type'],
                'location_coordinate_present' => $locationMetadata['location_coordinate_present'],
                'uses_pingback' => $pingbackUrl !== null,
                'pingback_configured' => $pingbackUrl !== null,
                'pingback_url' => $this->diagnosticsLogger->pingbackUrlSummary($pingbackUrl),
                'payload' => $this->payloadSummary($payload),
            ]);

            $taskResponse = $this->client->postGoogleReviewsTask([$payload]);

            $this->latestTaskWasCreated = true;
            $this->latestTaskIds = $this->extractTaskIds($taskResponse);
            $extractedTaskId = $this->extractTaskId($taskResponse);
            $extractedTaskIdSource = $extractedTaskId === null ? null : 'tasks.0.id';

            $this->diagnosticsLogger->debug('dataforseo.reviews.task_post.response', [
                'provider_slug' => $this->providerSlug(),
                'endpoint' => '/v3/business_data/google/reviews/task_post',
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'response_summary' => $this->diagnosticsLogger->taskPostResponseSummary(
                    $taskResponse,
                    $extractedTaskId,
                    $extractedTaskIdSource,
                ),
                'decision' => $this->taskPostAccepted($taskResponse) ? 'created' : 'rejected',
            ]);

            if (! $this->taskPostAccepted($taskResponse)) {
                $this->latestTaskId = null;
                $this->latestTaskIdSource = null;
                $this->latestStatusCode = (int) data_get($taskResponse, 'tasks.0.status_code', data_get($taskResponse, 'status_code', 0));

                throw new DataForSeoException($this->safeTaskRejectedMessage($taskResponse));
            }

            $this->latestTaskId = $extractedTaskId;
            $this->latestTaskIdSource = $extractedTaskIdSource;

            if ($this->latestTaskId === null) {
                throw new DataForSeoException('DataForSEO did not return a task id.');
            }

            if ($this->latestPingbackUrl !== null) {
                throw new ReviewProviderNotReadyException($this->latestTaskId, 'DataForSEO review task was created and will be fetched after pingback.');
            }
        }

        if ($this->latestTaskId === null) {
            throw new DataForSeoException('DataForSEO did not return a task id.');
        }

        $taskResultResponse = $this->client->getGoogleReviewsTask($this->latestTaskId);
        $this->latestTaskGetResponse = $taskResultResponse;
        $this->latestResultSummaries = $this->extractReviewResultSummaries($taskResultResponse);
        $ready = $this->taskIsReady($taskResultResponse);

        $this->diagnosticsLogger->debug('dataforseo.reviews.task_get.response', [
            'provider_slug' => $this->providerSlug(),
            'endpoint' => '/v3/business_data/google/reviews/task_get/'.$this->latestTaskId,
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'sync_run_id' => $options['review_sync_run_id'] ?? null,
            'task_id' => $this->latestTaskId,
            'status_code' => data_get($taskResultResponse, 'status_code'),
            'status_message' => data_get($taskResultResponse, 'status_message'),
            'task_status_code' => data_get($taskResultResponse, 'tasks.0.status_code'),
            'task_status_message' => data_get($taskResultResponse, 'tasks.0.status_message'),
            'result_count' => data_get($taskResultResponse, 'tasks.0.result_count') ?? count((array) data_get($taskResultResponse, 'tasks.0.result', [])),
            'decision' => $ready ? 'completed' : 'not_ready',
        ]);

        if (! $ready) {
            throw new ReviewProviderNotReadyException($this->latestTaskId, 'DataForSEO review task is not ready yet.');
        }

        $reviewItems = $this->extractReviewItemsWithResultSummaries($taskResultResponse);

        if ($reviewItems === []) {
            return [];
        }

        return collect($reviewItems)
            ->map(fn (array $reviewItem): array => $this->normalizeReview($reviewItem['item']) + [
                'source_result_summary' => $reviewItem['result_summary'],
            ])
            ->values()
            ->all();
    }

    public function latestReviewTaskGetResponse(): ?array
    {
        return $this->latestTaskGetResponse;
    }

    public function latestReviewResultSummaries(): array
    {
        return $this->latestResultSummaries;
    }

    /**
     * @return array<string, mixed>
     */
    public function syncMetadata(): array
    {
        $metadata = [
            'raw_task_id' => $this->normalizeTaskId($this->latestTaskId),
            'metadata' => [],
        ];

        if ($this->latestTaskWasCreated) {
            $metadata['metadata']['pingback_configured'] = $this->latestPingbackUrl !== null;
            $metadata['metadata']['task_ids'] = $this->latestTaskIds;
            $metadata['metadata']['extracted_task_id_source'] = $this->latestTaskIdSource;
            $metadata['metadata'] = array_merge($metadata['metadata'], $this->latestLocationMetadata);
        }

        if ($this->latestTaskWasCreated && $this->latestPingbackUrl !== null) {
            $metadata['metadata']['uses_pingback'] = true;
            $metadata['metadata']['endpoint'] = '/api/greplio/dataforseo/reviews/pingback';
            $metadata['metadata']['pingback_host'] = parse_url($this->latestPingbackUrl, PHP_URL_HOST);
        }

        if ($this->latestIdentifierType !== null) {
            $metadata['metadata']['identifier_type'] = $this->latestIdentifierType;
        }

        if ($this->latestStatusCode !== null) {
            $metadata['metadata']['last_dataforseo_status_code'] = $this->latestStatusCode;
        }

        return $metadata;
    }

    private function resolveIdentifier(?ExternalLocationIdentity $identity): array
    {
        if ($identity === null) {
            throw new DataForSeoException('DataForSEO review sync requires an external location identity.');
        }

        $cid = $this->googleMapsCidService->numericCidOrNull($identity->cid)
            ?? $this->googleMapsCidService->numericCidOrNull(data_get($identity->metadata, 'cid'));

        if ($cid !== null) {
            return ['cid', $cid];
        }

        if (filled($identity->place_id)) {
            return ['place_id', $identity->place_id];
        }

        if (filled($identity->provider_location_id)) {
            return ['place_id', $identity->provider_location_id];
        }

        throw new DataForSeoException('DataForSEO review sync requires a place_id, cid, or provider location id.');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payloadSummary(array $payload): array
    {
        return [
            'language_name' => $payload['language_name'] ?? null,
            'location_name' => $payload['location_name'] ?? null,
            'location_parameter_type' => $this->locationParameterBuilder->metadata($payload)['location_parameter_type'],
            'location_coordinate_present' => array_key_exists('location_coordinate', $payload),
            'depth' => $payload['depth'] ?? null,
            'sort_by' => $payload['sort_by'] ?? null,
            'has_cid' => array_key_exists('cid', $payload),
            'has_place_id' => array_key_exists('place_id', $payload),
            'has_pingback_url' => array_key_exists('pingback_url', $payload),
            'has_tag' => array_key_exists('tag', $payload),
        ];
    }

    private function extractTaskId(array $response): ?string
    {
        $taskId = data_get($response, 'tasks.0.id');

        return $this->normalizeTaskId($taskId);
    }

    /**
     * @return array<int, string>
     */
    private function extractTaskIds(array $response): array
    {
        return collect(data_get($response, 'tasks', []))
            ->filter(fn (mixed $task): bool => is_array($task) && filled(data_get($task, 'id')))
            ->map(fn (array $task): string => $this->normalizeTaskId(data_get($task, 'id')))
            ->filter()
            ->values()
            ->all();
    }

    private function normalizeTaskId(mixed $taskId): ?string
    {
        if (blank($taskId)) {
            return null;
        }

        $normalized = strtolower(trim((string) $taskId));

        return $normalized === '' ? null : $normalized;
    }

    private function taskIsReady(array $response): bool
    {
        $topLevelStatusCode = (int) data_get($response, 'status_code', 0);
        $this->latestStatusCode = $topLevelStatusCode;

        if ($topLevelStatusCode === 40401) {
            return false;
        }

        $taskStatusCode = (int) data_get($response, 'tasks.0.status_code', 0);
        $this->latestStatusCode = $taskStatusCode ?: $topLevelStatusCode;

        if ($taskStatusCode === 20000) {
            return true;
        }

        if (in_array($taskStatusCode, [20100, 40401, 40601, 40602], true)) {
            return false;
        }

        throw new DataForSeoException('DataForSEO task failed with status code '.$taskStatusCode.'.');
    }

    private function taskPostAccepted(array $response): bool
    {
        return (int) data_get($response, 'tasks.0.status_code', 0) === 20100;
    }

    private function safeTaskRejectedMessage(array $response): string
    {
        $statusCode = (int) data_get($response, 'tasks.0.status_code', 0);
        $statusMessage = (string) data_get($response, 'tasks.0.status_message', '');

        if ($statusCode === 40501 || str($statusMessage)->lower()->contains('location')) {
            return 'DataForSEO rejected the task: Invalid location parameter.';
        }

        return 'DataForSEO rejected the task.';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractReviewItems(array $response): array
    {
        $items = data_get($response, 'tasks.0.result.0.items')
            ?? data_get($response, 'tasks.0.result.items')
            ?? [];

        return is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
    }

    /**
     * @return array<int, array{item: array<string, mixed>, result_summary: array<string, mixed>}>
     */
    private function extractReviewItemsWithResultSummaries(array $response): array
    {
        $results = data_get($response, 'tasks.0.result', []);

        if (! is_array($results)) {
            return [];
        }

        if (! array_is_list($results)) {
            $results = [$results];
        }

        $reviewItems = [];

        foreach ($results as $result) {
            if (! is_array($result)) {
                continue;
            }

            $summary = Arr::except($result, ['items']);
            $items = data_get($result, 'items', []);

            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if (is_array($item)) {
                    $reviewItems[] = [
                        'item' => $item,
                        'result_summary' => $summary,
                    ];
                }
            }
        }

        return $reviewItems;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractReviewResultSummaries(array $response): array
    {
        $results = data_get($response, 'tasks.0.result', []);

        if (! is_array($results)) {
            return [];
        }

        if (! array_is_list($results)) {
            $results = [$results];
        }

        return collect($results)
            ->filter(fn (mixed $result): bool => is_array($result))
            ->map(fn (array $result): array => Arr::except($result, ['items']))
            ->values()
            ->all();
    }

    private function normalizeReview(array $item): array
    {
        $ownerReplyText = $this->firstFilled($item, [
            'owner_answer',
            'owner_answer_text',
            'owner_reply_text',
            'response.text',
            'owner_response.text',
        ]);
        $ownerRepliedAt = $this->parseDate($this->firstFilled($item, [
            'owner_answer_timestamp',
            'owner_timestamp',
            'owner_answer_datetime_utc',
            'owner_replied_at',
            'response.timestamp',
            'owner_response.timestamp',
        ]));

        return [
            'provider_slug' => $this->providerSlug(),
            'external_review_id' => $this->externalReviewId($item),
            'review_url' => $this->firstFilled($item, ['review_url', 'url']),
            'reviewer_name' => $this->firstFilled($item, ['profile_name', 'reviewer_name', 'user.name', 'author.name']),
            'reviewer_profile_url' => $this->firstFilled($item, ['profile_url', 'reviewer_profile_url', 'user.profile_url', 'author.profile_url']),
            'reviewer_profile_image_url' => $this->firstFilled($item, ['profile_image_url', 'reviewer_profile_image_url', 'user.image_url', 'author.image_url']),
            'rating' => $this->rating($item),
            'rating_max' => (int) (data_get($item, 'rating.max') ?? data_get($item, 'rating_max') ?? 5),
            'review_text' => $this->firstFilled($item, ['review_text', 'text', 'snippet']),
            'original_review_text' => $this->firstFilled($item, ['original_review_text', 'original_text']),
            'original_language' => $this->firstFilled($item, ['original_language', 'original_language_code']),
            'displayed_review_text_language' => $this->firstFilled($item, ['review_text_language', 'language_code', 'language']),
            'provider_review_language' => $this->firstFilled($item, ['review_language', 'language_code', 'language']),
            'provider_text_was_translated' => $this->boolOrNull(
                data_get($item, 'text_was_translated', data_get($item, 'is_translated', data_get($item, 'translated'))),
            ),
            'reviewed_at' => $this->parseDate($this->firstFilled($item, ['timestamp', 'datetime_utc', 'reviewed_at', 'time'])),
            'owner_reply_text' => $ownerReplyText,
            'owner_answer' => $ownerReplyText,
            'original_owner_answer' => $this->firstFilled($item, ['original_owner_answer', 'original_owner_reply_text']),
            'owner_replied_at' => $ownerRepliedAt,
            'owner_answered_at' => $ownerRepliedAt,
            'is_answered' => filled($ownerReplyText) || $ownerRepliedAt !== null,
            'has_owner_answer' => filled($ownerReplyText) || $ownerRepliedAt !== null,
            'local_guide' => $this->boolOrNull($this->firstFilled($item, ['local_guide', 'is_local_guide'])),
            'reviewer_reviews_count' => $this->intOrNull($this->firstFilled($item, ['reviews_count', 'reviewer_reviews_count'])),
            'reviewer_photos_count' => $this->intOrNull($this->firstFilled($item, ['photos_count', 'reviewer_photos_count'])),
            'images_count' => $this->imagesCount($item),
            'source_synced_at' => now(),
            'synced_at' => now(),
            'raw_payload' => $item,
        ];
    }

    private function externalReviewId(array $item): string
    {
        $reviewId = $this->firstFilled($item, ['review_id', 'external_review_id', 'id']);

        return filled($reviewId) ? (string) $reviewId : sha1(json_encode($item) ?: serialize($item));
    }

    private function rating(array $item): int
    {
        $rating = data_get($item, 'rating.value') ?? data_get($item, 'rating') ?? data_get($item, 'rating_value') ?? 0;

        return max(1, min(5, (int) round((float) $rating)));
    }

    private function firstFilled(array $item, array $paths): mixed
    {
        foreach ($paths as $path) {
            $value = data_get($item, $path);

            if (filled($value)) {
                return $value;
            }
        }

        return null;
    }

    private function boolOrNull(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function imagesCount(array $item): int
    {
        $images = data_get($item, 'images');

        if (is_array($images)) {
            return count($images);
        }

        return (int) ($this->intOrNull(data_get($item, 'images_count')) ?? 0);
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
