<?php

namespace App\Services\Greplio\CustomerIssues\Research;

use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 26A — web-search discovery for research sources.
 *
 * DeepSeek's Responses API has no native web search, so discovery is delegated
 * to Greplio's existing external search capability: the DataForSEO Google
 * organic SERP client. It is off by default (the curated allow-list is enough
 * for the playbook); when enabled, a periodic refresh can find new authoritative
 * pages without Greplio building a crawler. Only titles/urls/descriptions are
 * returned, and only for extraction — never as raw prompt content.
 */
class DataForSeoSerpResearchProvider implements CustomerRecoveryResearchProvider
{
    public function __construct(
        private readonly DataForSeoClient $client,
    ) {}

    public function name(): string
    {
        return 'dataforseo_google_organic_serp';
    }

    public function enabled(): bool
    {
        return (bool) config('services.greplio.customer_recovery.research.serp_enabled', false);
    }

    /**
     * @return array{sources: array<int, array<string, mixed>>, gaps: array<int, string>}
     */
    public function collect(): array
    {
        $sources = [];
        $gaps = [];

        foreach ((array) config('services.greplio.customer_recovery.research.serp_queries', []) as $query) {
            $query = trim((string) $query);
            if ($query === '') {
                continue;
            }

            try {
                $response = $this->client->postGoogleOrganicSerpTask([[
                    'language_code' => 'en',
                    'location_name' => (string) config('services.greplio.customer_recovery.research.serp_location', 'United States'),
                    'keyword' => $query,
                    'depth' => 10,
                ]]);

                $taskId = data_get($response, 'tasks.0.id');
                if ((int) data_get($response, 'tasks.0.status_code', 0) !== 20100 || blank($taskId)) {
                    $gaps[] = 'Search task rejected for query: '.$query;

                    continue;
                }

                $items = $this->awaitTask((string) $taskId);
            } catch (Throwable $exception) {
                Log::warning('greplio.customer_recovery.research.serp_failed', [
                    'query' => $query,
                    'exception_class' => $exception::class,
                ]);
                $gaps[] = 'Search failed for query: '.$query.' ('.$exception::class.')';

                continue;
            }

            foreach ($items as $item) {
                $url = (string) ($item['url'] ?? '');
                if ($url === '') {
                    continue;
                }

                $sources[] = [
                    'title' => (string) ($item['title'] ?? $url),
                    'url' => $url,
                    'source_type' => 'discovered_research',
                    'published_at' => $item['timestamp'] ?? null,
                    'checked_at' => now()->toISOString(),
                    'digest' => null,
                    'excerpt' => isset($item['description']) ? (string) $item['description'] : null,
                ];
            }
        }

        return ['sources' => $sources, 'gaps' => $gaps];
    }

    /**
     * Bounded polling for the asynchronous DataForSEO task.
     *
     * @return array<int, array<string, mixed>>
     */
    private function awaitTask(string $taskId): array
    {
        $attempts = max(1, (int) config('services.greplio.customer_recovery.research.serp_poll_attempts', 6));
        $delayMs = max(0, (int) config('services.greplio.customer_recovery.research.serp_poll_delay_ms', 5000));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }

            $response = $this->client->getGoogleOrganicSerpTask($taskId);
            $items = data_get($response, 'tasks.0.result.0.items');

            if (is_array($items) && $items !== []) {
                return array_values(array_filter($items, 'is_array'));
            }
        }

        return [];
    }
}
