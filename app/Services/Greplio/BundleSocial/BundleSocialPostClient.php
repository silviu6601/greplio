<?php

namespace App\Services\Greplio\BundleSocial;

use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        app(GreplioExternalWriteGate::class)
            ->assertGloballyEnabled(GreplioExternalWriteGate::WORKFLOW_GOOGLE_POST);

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
        $startedAt = microtime(true);
        $resolvedMime = $mime ?: (is_file($absolutePath) ? (mime_content_type($absolutePath) ?: 'application/octet-stream') : 'application/octet-stream');
        $size = is_file($absolutePath) ? (filesize($absolutePath) ?: null) : null;

        if ($apiKey === '') {
            throw new BundleSocialClientException('Bundle.social API key is not configured.');
        }

        if (! is_file($absolutePath)) {
            $this->logUpload($startedAt, 'multipart', false, null, null, 'local image file is missing');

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
                    ['Content-Type' => $resolvedMime],
                )
                ->post($this->url('upload'), ['teamId' => $teamId]);
        } catch (Throwable $exception) {
            $this->logUpload($startedAt, 'multipart', false, null, null, $exception->getMessage());

            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            $this->logUpload($startedAt, 'multipart', false, $response, $resolvedMime, $size);

            throw new BundleSocialClientException(
                'Bundle.social media upload failed with status '.$response->status().$this->safeErrorSuffix($response),
            );
        }

        $upload = $response->json() ?? [];
        if (blank($upload['id'] ?? null)) {
            $this->logUpload($startedAt, 'multipart', false, $response, $resolvedMime, $size);

            throw new BundleSocialClientException('Bundle.social media upload returned no upload id.');
        }

        $this->logUpload($startedAt, 'multipart', true, $response, $resolvedMime, $size);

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
        $startedAt = microtime(true);

        try {
            $result = $this->request('post', 'upload/from-url', [
                'url' => $url,
                'teamId' => $teamId,
            ]);
        } catch (Throwable $exception) {
            Log::warning('Bundle.social upload-from-url failed.', [
                'operation' => 'google_post_media_upload',
                'upload_mode' => 'from-url',
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'success' => false,
                'provider_error' => Str::limit($exception->getMessage(), 300),
            ]);

            throw $exception;
        }

        Log::info('Bundle.social upload-from-url succeeded.', [
            'operation' => 'google_post_media_upload',
            'upload_mode' => 'from-url',
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => true,
        ]);

        return $result;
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
        $startedAt = microtime(true);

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
            $this->logRequest($method, $path, $startedAt, false, null, $exception->getMessage());

            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            $this->logRequest($method, $path, $startedAt, false, $response, null);

            throw new BundleSocialClientException(
                'Bundle.social request failed with status '.$response->status().$this->safeErrorSuffix($response),
            );
        }

        $this->logRequest($method, $path, $startedAt, true, $response, null);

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

    /**
     * @param  array<string, mixed>  $context
     */
    private function logUpload(float $startedAt, string $mode, bool $success, ?Response $response, ?string $mime, ?int $size, ?string $error = null): void
    {
        $context = [
            'operation' => 'google_post_media_upload',
            'upload_mode' => $mode,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => $success,
            'mime' => $mime,
            'size' => $size,
            'http_status' => $response?->status(),
            'provider_error' => $error ?? ($response !== null ? $this->safeErrorSuffix($response) : null),
        ];

        if ($success) {
            Log::info('Bundle.social media upload succeeded.', $context);

            return;
        }

        Log::warning('Bundle.social media upload failed.', $context);
    }

    private function logRequest(string $method, string $path, float $startedAt, bool $success, ?Response $response, ?string $error): void
    {
        $context = [
            'operation' => 'bundle_social_request',
            'endpoint' => strtoupper($method).' /api/v1/'.$path,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => $success,
            'http_status' => $response?->status(),
            'provider_error' => $error ?? ($response !== null ? $this->safeErrorSuffix($response) : null),
        ];

        if ($success) {
            Log::info('Bundle.social request succeeded.', $context);

            return;
        }

        Log::warning('Bundle.social request failed.', $context);
    }
}
