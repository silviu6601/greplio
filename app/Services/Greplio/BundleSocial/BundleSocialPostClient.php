<?php

namespace App\Services\Greplio\BundleSocial;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class BundleSocialPostClient
{
    /**
     * @return array<string, mixed>
     */
    public function getTeam(string $teamId): array
    {
        return $this->request('get', 'team/'.$teamId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSocialAccountByType(string $teamId, string $type): array
    {
        return $this->request('get', 'social-account/by-type', [
            'teamId' => $teamId,
            'type' => $type,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createPost(array $payload): array
    {
        return $this->request('post', 'post', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getPost(string $postId): array
    {
        return $this->request('get', 'post/'.$postId);
    }

    /**
     * Upload a local image to the Bundle team media library.
     *
     * Authoritative reference: https://info.bundle.social/guides/building-scheduler
     * (simple upload -> upload.create({ teamId, file }) -> upload.id, e.g. "upload_123").
     *
     * @return array<string, mixed>
     */
    public function uploadMedia(string $teamId, string $absolutePath, ?string $mime = null): array
    {
        $apiKey = (string) config('services.bundle_social.api_key');

        if ($apiKey === '') {
            throw new BundleSocialClientException('Bundle.social API key is not configured.');
        }

        if (! is_file($absolutePath)) {
            throw new BundleSocialClientException('Bundle.social upload failed: local image file is missing.');
        }

        try {
            $response = Http::acceptJson()
                ->withHeaders(['x-api-key' => $apiKey])
                ->timeout(60)
                ->connectTimeout(10)
                ->attach(
                    'file',
                    file_get_contents($absolutePath),
                    basename($absolutePath),
                    ['Content-Type' => $mime ?: mime_content_type($absolutePath) ?: 'application/octet-stream'],
                )
                ->post($this->url('upload'), ['teamId' => $teamId]);
        } catch (Throwable $exception) {
            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            throw new BundleSocialClientException(
                'Bundle.social media upload failed with status '.$response->status().$this->safeErrorSuffix($response),
            );
        }

        $upload = $response->json() ?? [];
        if (blank($upload['id'] ?? null)) {
            throw new BundleSocialClientException('Bundle.social media upload returned no upload id.');
        }

        return $upload;
    }

    /**
     * Upload media from a stable public URL (used only for Greplio-hosted media).
     *
     * Authoritative reference:
     * https://info.bundle.social/api-reference/client/upload/create-upload-from-url
     *
     * @return array<string, mixed>
     */
    public function uploadFromUrl(string $teamId, string $url): array
    {
        return $this->request('post', 'upload/from-url', [
            'url' => $url,
            'teamId' => $teamId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getUpload(string $uploadId): array
    {
        return $this->request('get', 'upload/'.$uploadId);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $payload = []): array
    {
        $apiKey = (string) config('services.bundle_social.api_key');

        if ($apiKey === '') {
            throw new BundleSocialClientException('Bundle.social API key is not configured.');
        }

        try {
            $request = Http::acceptJson()
                ->withHeaders([
                    'x-api-key' => $apiKey,
                ])
                ->timeout(10)
                ->connectTimeout(5);

            /** @var Response $response */
            $response = $method === 'get'
                ? $request->get($this->url($path), $payload)
                : $request->post($this->url($path), $payload);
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

    private function url(string $path): string
    {
        return rtrim((string) config('services.bundle_social.base_url', 'https://api.bundle.social'), '/')
            .'/api/v1/'
            .ltrim($path, '/');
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
