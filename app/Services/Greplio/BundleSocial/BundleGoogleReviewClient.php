<?php

namespace App\Services\Greplio\BundleSocial;

use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use Illuminate\Http\Client\Response;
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
     * @return array<string, mixed>
     */
    public function review(string $reviewId, string $teamId): array
    {
        return $this->request(
            'get',
            '/api/v1/misc/google-business/reviews/'.$reviewId,
            ['teamId' => $teamId],
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function reply(string $reviewId, array $payload): array
    {
        app(GreplioExternalWriteGate::class)
            ->assertGloballyEnabled(GreplioExternalWriteGate::WORKFLOW_REVIEW_REPLY);

        return $this->request(
            'put',
            '/api/v1/misc/google-business/reviews/'.$reviewId.'/reply',
            $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function deleteReply(string $reviewId, array $payload): array
    {
        app(GreplioExternalWriteGate::class)
            ->assertGloballyEnabled(GreplioExternalWriteGate::WORKFLOW_REVIEW_REPLY);

        return $this->request(
            'delete',
            '/api/v1/misc/google-business/reviews/'.$reviewId.'/reply',
            $payload,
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
                ])
                ->timeout(10)
                ->connectTimeout(5);

            $response = match ($method) {
                'get' => $request->get($this->baseUrl().$path, $data),
                'post' => $request->post($this->baseUrl().$path, $data),
                'put' => $request->put($this->baseUrl().$path, $data),
                'delete' => $request->delete($this->baseUrl().$path, $data),
                default => throw new BundleSocialClientException('Unsupported Bundle HTTP method.'),
            };
        } catch (Throwable $exception) {
            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            throw new BundleSocialClientException(
                'Bundle.social request failed with status '.$response->status().$this->safeErrorSuffix($response),
            );
        }

        return $response->json() ?? [];
    }

    private function safeErrorSuffix(Response $response): string
    {
        $payload = $response->json();

        if (! is_array($payload)) {
            return '';
        }

        $message = data_get($payload, 'message')
            ?? data_get($payload, 'userFacingMessage')
            ?? data_get($payload, 'error');

        return is_string($message) ? ': '.$message : '';
    }
}
