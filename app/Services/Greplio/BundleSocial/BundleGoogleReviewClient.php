<?php

namespace App\Services\Greplio\BundleSocial;

use Illuminate\Support\Facades\Http;
use Throwable;

class BundleGoogleReviewClient
{
    private function baseUrl(): string
    {
        return rtrim((string) config('services.bundle_social.base_url'), '/');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function startImport(array $payload): array
    {
        return $this->request(
            'post',
            '/api/v1/misc/google-business/reviews/import',
            $payload,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function import(string $importId): array
    {
        return $this->request(
            'get',
            '/api/v1/misc/google-business/reviews/import/'.$importId,
        );
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function reviews(array $query): array
    {
        return $this->request(
            'get',
            '/api/v1/misc/google-business/reviews',
            $query,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $data = []): array
    {
        try {
            $request = Http::acceptJson()
                ->withHeaders([
                    'x-api-key' => (string) config('services.bundle_social.api_key'),
                ]);

            $response = $method === 'get'
                ? $request->get($this->baseUrl().$path, $data)
                : $request->post($this->baseUrl().$path, $data);
        } catch (Throwable $exception) {
            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            throw new BundleSocialClientException('Bundle.social request failed with status '.$response->status());
        }

        return $response->json() ?? [];
    }
}
