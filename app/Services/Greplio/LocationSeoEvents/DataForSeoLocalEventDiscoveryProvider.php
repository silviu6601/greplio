<?php

namespace App\Services\Greplio\LocationSeoEvents;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Services\Greplio\DataForSeoLocationParameterBuilder;
use App\Services\Greplio\ProviderRawPayloadService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DataForSeoLocalEventDiscoveryProvider implements LocalEventDiscoveryProviderInterface
{
    public function __construct(
        private DataForSeoClient $client,
        private DataForSeoLocationParameterBuilder $locationParameterBuilder,
        private ProviderRawPayloadService $providerRawPayloadService,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, array<string, mixed>>
     */
    public function discover(Location $location, array $options = []): array
    {
        if (filled($options['task_id'] ?? null)) {
            $taskId = (string) $options['task_id'];
            $response = $this->client->getGoogleOrganicSerpTask($taskId);

            if (! $this->taskIsReady($response)) {
                throw new ReviewProviderNotReadyException($taskId, 'DataForSEO local event search task is not ready yet.');
            }

            $this->providerRawPayloadService->store(
                $location->tenant,
                $location,
                'dataforseo',
                'location_seo_event_search_task_get_response',
                $response,
                null,
                $taskId,
            );

            return $this->normalizeItems($location, $this->extractItems($response));
        }

        $query = (string) ($options['query'] ?? $this->queriesForLocation($location)[0]);
        $payload = $this->locationParameterBuilder->payload($location, $options) + [
            'language_code' => (string) ($options['language_code'] ?? 'en'),
            'keyword' => $query,
            'depth' => (int) ($options['depth'] ?? config('services.greplio.location_seo_event_search_max_results', 10)),
        ];
        $response = $this->client->postGoogleOrganicSerpTask([$payload]);
        $taskId = data_get($response, 'tasks.0.id');

        if ((int) data_get($response, 'tasks.0.status_code', 0) !== 20100 || blank($taskId)) {
            throw new DataForSeoException('DataForSEO rejected the local event search task.');
        }

        throw new ReviewProviderNotReadyException((string) $taskId, 'DataForSEO local event search task was created and will be fetched asynchronously.');
    }

    /**
     * @return array<int, string>
     */
    public function queriesForLocation(Location $location): array
    {
        $month = now()->addWeeks(2)->format('F');
        $city = $location->city ?: $location->name;
        $state = $location->state;
        $category = (string) BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->value('primary_category');

        return array_values(array_filter([
            "upcoming events in {$city} {$state} {$month}",
            "{$city} family events this weekend",
            "things to do in {$city} {$month}",
            $category === '' ? null : "{$category} events near {$city}",
        ]));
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

        throw new DataForSeoException('DataForSEO local event search task failed with status code '.$statusCode.'.');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function extractItems(array $response): array
    {
        $items = data_get($response, 'tasks.0.result.0.items') ?? [];

        return is_array($items) && array_is_list($items) ? $items : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function normalizeItems(Location $location, array $items): array
    {
        return collect($items)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->filter(fn (array $item): bool => filled(data_get($item, 'title')) && filled(data_get($item, 'url')))
            ->map(function (array $item) use ($location): array {
                $url = (string) data_get($item, 'url');
                $domain = $this->domainFromUrl($url);
                $date = $this->dateFromText((string) (data_get($item, 'title').' '.data_get($item, 'description')));

                return [
                    'source_type' => 'local_event_search',
                    'title' => str((string) data_get($item, 'title'))->limit(180, '')->toString(),
                    'summary' => str((string) data_get($item, 'description', data_get($item, 'snippet', '')))->limit(500, '')->toString(),
                    'event_date' => $date?->toDateString(),
                    'start_date' => $date?->toDateString(),
                    'end_date' => null,
                    'city' => $location->city,
                    'state' => $location->state,
                    'country' => $location->country,
                    'source_url' => $url,
                    'source_domain' => $domain,
                    'relevance_score' => $this->relevanceScore($location, (string) data_get($item, 'title').' '.data_get($item, 'description')),
                    'confidence_score' => $date === null ? 45 : 75,
                    'discovered_at' => now(),
                    'metadata' => [
                        'source_title' => str((string) data_get($item, 'breadcrumb', data_get($item, 'title')))->limit(160, '')->toString(),
                    ],
                ];
            })
            ->values()
            ->all();
    }

    private function domainFromUrl(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return $host === null ? null : Str::of($host)->remove('www.')->lower()->toString();
    }

    private function dateFromText(string $text): ?Carbon
    {
        if (preg_match('/\b(20[2-9][0-9]-[01][0-9]-[0-3][0-9])\b/', $text, $matches) === 1) {
            return Carbon::parse($matches[1]);
        }

        return null;
    }

    private function relevanceScore(Location $location, string $text): int
    {
        $score = 50;
        $haystack = Str::of($text)->lower();

        if (filled($location->city) && $haystack->contains(Str::lower((string) $location->city))) {
            $score += 20;
        }

        if ($haystack->contains(['event', 'festival', 'market', 'weekend', 'things to do'])) {
            $score += 20;
        }

        return min(100, $score);
    }
}
