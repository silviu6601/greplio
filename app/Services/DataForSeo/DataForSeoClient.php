<?php

namespace App\Services\DataForSeo;

use App\Services\ProfileOptimization\ProfileOptimizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class DataForSeoClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.dataforseo.login'))
            && filled(config('services.dataforseo.password'));
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    public function businessInfoLive(string $keyword, string $locationName, string $languageCode = 'en'): array
    {
        $locationCode = $this->resolveGoogleLocationCode($locationName);

        if ($locationCode === null) {
            throw new ProfileOptimizationException(
                'location_unresolved',
                'A DataForSEO location code could not be resolved for the authorized address.',
            );
        }

        $payload = [[
            'keyword' => $keyword,
            'location_code' => $locationCode,
            'language_code' => $languageCode,
        ]];

        return $this->post('v3/business_data/google/my_business_info/live', $payload);
    }

    private function resolveGoogleLocationCode(string $locationName): ?int
    {
        return Cache::remember('dataforseo:google-location:'.hash('sha256', mb_strtolower($locationName)), now()->addDays(30), function () use ($locationName): ?int {
            $response = $this->get('v3/serp/google/locations');
            $normalized = mb_strtolower(trim($locationName));

            foreach ((array) data_get($response, 'tasks.0.result', []) as $location) {
                if (mb_strtolower(trim((string) ($location['location_name'] ?? ''))) === $normalized
                    && is_numeric($location['location_code'] ?? null)) {
                    return (int) $location['location_code'];
                }
            }

            return null;
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $payload
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status: int}
     */
    private function post(string $path, array $payload): array
    {
        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException(
                'provider_not_configured',
                'Public business observation is not configured.',
            );
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                ->withBasicAuth(
                    (string) config('services.dataforseo.login'),
                    (string) config('services.dataforseo.password'),
                )
                ->acceptJson()
                ->asJson()
                ->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                ->connectTimeout(max(1, (int) config('services.dataforseo.connect_timeout', 5)))
                ->retry(2, 300, throw: false)
                ->post($path, $payload);
        } catch (ConnectionException) {
            throw new ProfileOptimizationException(
                'provider_unavailable',
                'Public business observation is temporarily unavailable.',
            );
        } catch (Throwable) {
            throw new ProfileOptimizationException(
                'provider_unavailable',
                'Public business observation is temporarily unavailable.',
            );
        }

        $json = $response->json();

        if (! is_array($json) || (int) ($json['status_code'] ?? 0) !== 20000) {
            throw new ProfileOptimizationException(
                'provider_error',
                'Public business observation could not be completed: '.mb_substr((string) ($json['status_message'] ?? 'Unknown provider response'), 0, 300),
                $response->status(),
            );
        }

        $task = (array) data_get($json, 'tasks.0', []);

        if ((int) ($task['status_code'] ?? 0) !== 20000) {
            throw new ProfileOptimizationException(
                'provider_task_error',
                'Public business observation could not be completed: '.mb_substr((string) ($task['status_message'] ?? 'Unknown task response'), 0, 300),
                $response->status(),
            );
        }

        return [
            'items' => array_values((array) ($task['result'] ?? [])),
            'cost_usd' => is_numeric($task['cost'] ?? null) ? (float) $task['cost'] : null,
            'raw_status' => $response->status(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        if (! $this->isConfigured()) {
            throw new ProfileOptimizationException(
                'provider_not_configured',
                'Public business observation is not configured.',
            );
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.dataforseo.base_url'), '/'))
                ->withBasicAuth(
                    (string) config('services.dataforseo.login'),
                    (string) config('services.dataforseo.password'),
                )
                ->acceptJson()
                ->timeout(max(1, (int) config('services.dataforseo.timeout', 30)))
                ->connectTimeout(max(1, (int) config('services.dataforseo.connect_timeout', 5)))
                ->retry(2, 300, throw: false)
                ->get($path);
        } catch (Throwable) {
            throw new ProfileOptimizationException('provider_unavailable', 'Public business observation is temporarily unavailable.');
        }

        $json = $response->json();

        if (! is_array($json) || (int) ($json['status_code'] ?? 0) !== 20000) {
            throw new ProfileOptimizationException(
                'provider_error',
                'Public business observation could not resolve its location: '.mb_substr((string) ($json['status_message'] ?? 'Unknown provider response'), 0, 300),
                $response->status(),
            );
        }

        return $json;
    }
}
