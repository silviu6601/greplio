<?php

namespace App\Services\Greplio\ReviewProviders\DataForSeo;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DataForSeoClient
{
    public function postGoogleReviewsTask(array $payload): array
    {
        return $this->request('post', '/v3/business_data/google/reviews/task_post', $payload);
    }

    public function getGoogleReviewsTask(string $taskId): array
    {
        return $this->request('get', '/v3/business_data/google/reviews/task_get/'.$taskId, [], [20000, 40401]);
    }

    public function getGoogleReviewsTasksReady(): array
    {
        return $this->request('get', '/v3/business_data/google/reviews/tasks_ready');
    }

    public function postGoogleMyBusinessInfoLive(array $payload): array
    {
        return $this->request('post', '/v3/business_data/google/my_business_info/live', $payload);
    }

    public function postGoogleMyBusinessInfoTask(array $payload): array
    {
        return $this->request('post', '/v3/business_data/google/my_business_info/task_post', $payload);
    }

    public function getGoogleMyBusinessInfoTask(string $taskId): array
    {
        return $this->request('get', '/v3/business_data/google/my_business_info/task_get/'.$taskId, [], [20000, 40401]);
    }

    public function getGoogleMyBusinessInfoTasksReady(): array
    {
        return $this->request('get', '/v3/business_data/google/my_business_info/tasks_ready');
    }

    public function postGoogleMyBusinessUpdatesTask(array $payload): array
    {
        return $this->request('post', '/v3/business_data/google/my_business_updates/task_post', $payload);
    }

    public function getGoogleMyBusinessUpdatesTask(string $taskId): array
    {
        return $this->request('get', '/v3/business_data/google/my_business_updates/task_get/'.$taskId, [], [20000, 40401]);
    }

    public function postGoogleOrganicSerpTask(array $payload): array
    {
        return $this->request('post', '/v3/serp/google/organic/task_post', $payload);
    }

    public function getGoogleOrganicSerpTask(string $taskId): array
    {
        return $this->request('get', '/v3/serp/google/organic/task_get/regular/'.$taskId, [], [20000, 40401]);
    }

    /**
     * Google Maps SERP Live Advanced (Step 4A).
     *
     * One synchronous POST returns up to 100 Google Maps local results for
     * the keyword around the given location coordinate — no task polling.
     */
    public function postGoogleMapsSerpLiveAdvanced(array $payload): array
    {
        return $this->request('post', '/v3/serp/google/maps/live/advanced', $payload);
    }

    public function getUserData(): array
    {
        return $this->request('get', '/v3/appendix/user_data');
    }

    /**
     * @param  array<int, int>  $successfulStatusCodes
     */
    private function request(string $method, string $path, array $payload = [], array $successfulStatusCodes = [20000]): array
    {
        $login = config('services.dataforseo.login');
        $password = config('services.dataforseo.password');

        if (blank($login) || blank($password)) {
            throw new DataForSeoException('DataForSEO credentials are not configured.');
        }

        $response = Http::baseUrl($this->baseUrl())
            ->withBasicAuth((string) $login, (string) $password)
            ->acceptJson()
            ->asJson()
            ->timeout(30)
            ->connectTimeout(10)
            ->{$method}($path, $payload);

        return $this->normalizeResponse($response, $successfulStatusCodes);
    }

    /**
     * @param  array<int, int>  $successfulStatusCodes
     */
    private function normalizeResponse(Response $response, array $successfulStatusCodes): array
    {
        if ($response->failed()) {
            throw new DataForSeoException('DataForSEO request failed with HTTP status '.$response->status().'.');
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new DataForSeoException('DataForSEO returned an invalid JSON response.');
        }

        $statusCode = (int) ($data['status_code'] ?? 0);

        if (! in_array($statusCode, $successfulStatusCodes, true)) {
            throw new DataForSeoException($this->safeErrorMessage($data['status_message'] ?? 'DataForSEO request failed.'));
        }

        return $data;
    }

    private function baseUrl(): string
    {
        return Str::of((string) config('services.dataforseo.base_url', 'https://api.dataforseo.com'))
            ->rtrim('/')
            ->toString();
    }

    private function safeErrorMessage(string $message): string
    {
        $login = (string) config('services.dataforseo.login');
        $password = (string) config('services.dataforseo.password');

        return str($message)
            ->replace($login, '[redacted]')
            ->replace($password, '[redacted]')
            ->prepend('DataForSEO request failed: ')
            ->toString();
    }
}
