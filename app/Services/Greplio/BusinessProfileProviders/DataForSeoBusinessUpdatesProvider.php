<?php

namespace App\Services\Greplio\BusinessProfileProviders;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Services\Greplio\DataForSeoLocationParameterBuilder;
use App\Services\Greplio\GoogleMapsCidService;
use App\Services\Greplio\ProviderRawPayloadService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DataForSeoBusinessUpdatesProvider
{
    private ?array $latestTaskGetResponse = null;

    public function __construct(
        private DataForSeoClient $client,
        private DataForSeoLocationParameterBuilder $locationParameterBuilder,
        private GoogleMapsCidService $googleMapsCidService,
        private ProviderRawPayloadService $providerRawPayloadService,
    ) {}

    public function providerSlug(): string
    {
        return 'dataforseo';
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    public function fetchPosts(Location $location, ?ExternalLocationIdentity $identity = null, array $options = []): array
    {
        $this->latestTaskGetResponse = null;

        if (filled($options['task_id'] ?? null)) {
            $taskId = (string) $options['task_id'];
            $response = $this->client->getGoogleMyBusinessUpdatesTask($taskId);
            $this->latestTaskGetResponse = $response;

            if (! $this->taskIsReady($response)) {
                throw new ReviewProviderNotReadyException($taskId, 'DataForSEO business updates task is not ready yet.');
            }

            $this->providerRawPayloadService->store(
                $location->tenant,
                $location,
                $this->providerSlug(),
                'business_updates_task_get_response',
                $response,
                null,
                $taskId,
            );

            return $this->normalizePosts($this->extractItems($response));
        }

        $payload = $this->taskPayload($location, $identity, $options);
        $response = $this->client->postGoogleMyBusinessUpdatesTask([$payload]);
        $taskId = data_get($response, 'tasks.0.id');

        if ((int) data_get($response, 'tasks.0.status_code', 0) !== 20100 || blank($taskId)) {
            throw new DataForSeoException('DataForSEO rejected the business updates task.');
        }

        throw new ReviewProviderNotReadyException((string) $taskId, 'DataForSEO business updates task was created and will be fetched asynchronously.');
    }

    public function latestTaskGetResponse(): ?array
    {
        return $this->latestTaskGetResponse;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function normalizePosts(array $items): array
    {
        return collect($items)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->map(function (array $item): array {
                $text = $this->firstFilled($item, ['post_text', 'text', 'snippet', 'description', 'content']);
                $url = $this->firstFilled($item, ['url', 'post_url', 'link']);
                $date = $this->dateOrNull($this->firstFilled($item, ['post_date', 'date', 'published_at', 'timestamp']));
                $hashInput = implode('|', array_filter([
                    (string) $this->firstFilled($item, ['id', 'post_id', 'cid']),
                    (string) $text,
                    $date?->toDateTimeString(),
                    (string) $url,
                ]));

                return [
                    'provider_post_hash' => hash('sha256', $hashInput !== '' ? $hashInput : json_encode($item)),
                    'author' => $this->firstFilled($item, ['author', 'author_title', 'owner']),
                    'post_text' => is_string($text) ? str($text)->limit(2000, '')->toString() : null,
                    'post_date' => $date,
                    'post_url' => $this->safeUrl($url),
                    'image_count' => $this->imageCount($item),
                    'post_type' => $this->firstFilled($item, ['post_type', 'type']),
                    'raw_safe_hash' => hash('sha256', json_encode($item)),
                    'source_synced_at' => now(),
                    'metadata' => [
                        'has_image' => $this->imageCount($item) > 0,
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function taskPayload(Location $location, ?ExternalLocationIdentity $identity, array $options): array
    {
        $payload = $this->locationParameterBuilder->payload($location, $options) + [
            'language_code' => (string) ($options['language_code'] ?? 'en'),
            'depth' => (int) ($options['depth'] ?? config('services.greplio.location_seo_post_depth', 10)),
        ];

        $cid = $identity instanceof ExternalLocationIdentity
            ? $this->googleMapsCidService->numericCidOrNull($identity->cid)
                ?? $this->googleMapsCidService->numericCidOrNull(data_get($identity->metadata, 'cid'))
            : null;

        if ($cid !== null) {
            return $payload + ['keyword' => 'cid:'.$cid];
        }

        if ($identity instanceof ExternalLocationIdentity && filled($identity->place_id)) {
            return $payload + ['keyword' => 'place_id:'.$identity->place_id];
        }

        return $payload + ['keyword' => implode(' ', array_filter([$location->name, $location->city, $location->state]))];
    }

    private function taskIsReady(array $response): bool
    {
        if ((int) data_get($response, 'status_code', 0) === 40401) {
            return false;
        }

        $statusCode = (int) data_get($response, 'tasks.0.status_code', 0);

        if ($statusCode === 20000) {
            return true;
        }

        if (in_array($statusCode, [20100, 40401, 40601, 40602], true)) {
            return false;
        }

        throw new DataForSeoException('DataForSEO business updates task failed with status code '.$statusCode.'.');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractItems(array $response): array
    {
        $items = data_get($response, 'tasks.0.result.0.items')
            ?? data_get($response, 'tasks.0.result.items')
            ?? data_get($response, 'tasks.0.result.0')
            ?? [];

        return is_array($items) && array_is_list($items) ? $items : [];
    }

    /**
     * @param  array<int, string>  $paths
     */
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

    private function dateOrNull(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function imageCount(array $item): int
    {
        $images = Arr::first([
            data_get($item, 'images'),
            data_get($item, 'images_url'),
            data_get($item, 'photos'),
        ], fn (mixed $value): bool => is_array($value));

        if (is_array($images)) {
            return count($images);
        }

        return filled($this->firstFilled($item, ['image', 'image_url'])) ? 1 : 0;
    }

    private function safeUrl(mixed $value): ?string
    {
        if (! is_string($value) || blank($value)) {
            return null;
        }

        return Str::of($value)->startsWith(['https://', 'http://']) ? $value : null;
    }
}
