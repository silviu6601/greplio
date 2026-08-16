<?php

namespace App\Services\Greplio\BundleSocial;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class HttpBundleSocialClient implements BundleSocialClientInterface
{
    private function request(string $method, string $path, array $payload = []): array
    {
        try {
            /** @var Response $response */
            $response = Http::acceptJson()
                ->withHeaders([
                    'x-api-key' => (string) config('services.bundle_social.api_key'),
                ])
                ->{$method}(
                    rtrim((string) config('services.bundle_social.base_url'), '/').'/api/v1/'.$path,
                    $payload,
                );
        } catch (Throwable $exception) {
            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            throw new BundleSocialClientException('Bundle.social request failed with status '.$response->status());
        }

        return $response->json() ?? [];
    }

    public function createTeam(array $payload): array
    {
        return $this->request('post', 'team', $payload);
    }

    public function getTeam(string $teamId): array
    {
        return $this->request('get', 'team/'.$teamId);
    }

    public function listTeams(): array
    {
        return $this->request('get', 'team');
    }

    public function createPortalLink(array $payload): array
    {
        return $this->request('post', 'social-account/create-portal-link', $payload);
    }

    public function copySocialAccounts(array $payload): array
    {
        return $this->request('post', 'social-account/copy', $payload);
    }

    public function setChannel(array $payload): array
    {
        return $this->request('post', 'social-account/set-channel', $payload);
    }

    public function unsetChannel(array $payload): array
    {
        return $this->request('post', 'social-account/unset-channel', $payload);
    }

    public function disconnect(array $payload): array
    {
        return $this->request('post', 'social-account/disconnect', $payload);
    }

    public function verifyWebhookSignature(string $rawPayload, string $signature): bool
    {
        $secret = (string) config('services.bundle_social.webhook_signing_secret');

        if ($secret === '') {
            return false;
        }

        return hash_equals(
            hash_hmac('sha256', $rawPayload, $secret),
            $signature,
        );
    }
}
