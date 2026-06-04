<?php

namespace App\Services\Greplio\ReviewProviders\DataForSeo;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\DataForSeoReviewPingbackUrlService;
use App\Services\Greplio\GoogleMapsCidService;
use App\Services\Greplio\ReviewProviders\Contracts\ProvidesReviewSyncMetadata;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Carbon;
use Throwable;

class DataForSeoReviewProvider implements ProvidesReviewSyncMetadata, ReviewProviderInterface
{
    private ?string $latestTaskId = null;

    private ?string $latestPingbackUrl = null;

    private ?int $latestStatusCode = null;

    private ?string $latestIdentifierType = null;

    public function __construct(
        private DataForSeoClient $client,
        private DataForSeoReviewPingbackUrlService $pingbackUrlService,
        private GoogleMapsCidService $googleMapsCidService,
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

        if (filled($options['task_id'] ?? null)) {
            $this->latestTaskId = (string) $options['task_id'];
        } else {
            [$identifierKey, $identifierValue] = $this->resolveIdentifier($identity);
            $this->latestIdentifierType = $identifierKey;
            $payload = [
                'language_name' => (string) ($options['language_name'] ?? $options['language'] ?? 'English'),
                'location_name' => (string) ($options['location_name'] ?? $this->defaultLocationName($location)),
                'depth' => (int) ($options['depth'] ?? 10),
                'sort_by' => 'newest',
                $identifierKey => $identifierValue,
            ];
            $pingbackUrl = $this->pingbackUrlService->pingbackUrl();

            if ($pingbackUrl !== null) {
                $payload['pingback_url'] = $pingbackUrl;
                $this->latestPingbackUrl = $pingbackUrl;
            }

            $taskResponse = $this->client->postGoogleReviewsTask([$payload]);

            $this->latestTaskId = $this->extractTaskId($taskResponse);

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

        if (! $this->taskIsReady($taskResultResponse)) {
            throw new ReviewProviderNotReadyException($this->latestTaskId, 'DataForSEO review task is not ready yet.');
        }

        if ($this->extractReviewItems($taskResultResponse) === []) {
            return [];
        }

        return collect($this->extractReviewItems($taskResultResponse))
            ->map(fn (array $item): array => $this->normalizeReview($item))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function syncMetadata(): array
    {
        $metadata = [
            'raw_task_id' => $this->latestTaskId,
            'metadata' => [
                'pingback_configured' => $this->latestPingbackUrl !== null,
            ],
        ];

        if ($this->latestPingbackUrl !== null) {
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

    private function defaultLocationName(Location $location): string
    {
        $parts = array_filter([
            $location->city,
            $location->state,
            $location->country,
        ]);

        return $parts === [] ? 'United States' : implode(', ', $parts);
    }

    private function extractTaskId(array $response): ?string
    {
        $taskId = data_get($response, 'tasks.0.id') ?? data_get($response, 'tasks.0.task_id');

        return filled($taskId) ? (string) $taskId : null;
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
            'original_language' => $this->firstFilled($item, ['original_language', 'language_code', 'language']),
            'reviewed_at' => $this->parseDate($this->firstFilled($item, ['timestamp', 'datetime_utc', 'reviewed_at', 'time'])),
            'owner_reply_text' => $ownerReplyText,
            'owner_replied_at' => $ownerRepliedAt,
            'is_answered' => filled($ownerReplyText) || $ownerRepliedAt !== null,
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
