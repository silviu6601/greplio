<?php

namespace App\Services\GoogleBusiness;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Minimal bundle.social client for Google Business Profile onboarding.
 *
 * Verified against the current bundle.social docs:
 * - POST /api/v1/team/
 * - POST /api/v1/social-account/connect
 * - GET  /api/v1/social-account/by-type?teamId&type=GOOGLE_BUSINESS
 * - POST /api/v1/social-account/set-channel
 *
 * bundle.social owns OAuth and tokens. Greplio stores only remote ids.
 */
class BundleSocialClient
{
    public function isConfigured(): bool
    {
        return (bool) config('services.bundle_social.enabled', false)
            && filled(config('services.bundle_social.api_key'));
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return $this->request('get', '');
    }

    /**
     * @return array<string, mixed>
     */
    public function createTeam(string $name): array
    {
        return $this->request('post', 'team/', ['name' => $name]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getGoogleBusinessAccount(string $teamId): ?array
    {
        try {
            return $this->request('get', 'social-account/by-type', [
                'teamId' => $teamId,
                'type' => 'GOOGLE_BUSINESS',
            ]);
        } catch (BundleSocialException $exception) {
            if ($exception->status === 404) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function connectGoogleBusinessAccount(string $teamId, string $redirectUrl): array
    {
        return $this->request('post', 'social-account/connect', [
            'type' => 'GOOGLE_BUSINESS',
            'teamId' => $teamId,
            'redirectUrl' => $redirectUrl,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function disconnectGoogleBusinessAccount(string $teamId): array
    {
        return $this->request('delete', 'social-account/disconnect', [
            'teamId' => $teamId,
            'type' => 'GOOGLE_BUSINESS',
        ], allowNotFound: true);
    }

    /**
     * @return array<string, mixed>
     */
    public function setGoogleBusinessChannel(string $teamId, string $channelId): array
    {
        return $this->request('post', 'social-account/set-channel', [
            'type' => 'GOOGLE_BUSINESS',
            'teamId' => $teamId,
            'channelId' => $channelId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteTeam(string $teamId): array
    {
        return $this->request('delete', 'team/'.rawurlencode($teamId), allowNotFound: true);
    }

    /**
     * @return array<string, mixed>
     */
    public function getTeam(string $teamId): array
    {
        return $this->request('get', 'team/'.rawurlencode($teamId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listTeams(int $offset = 0, int $limit = 10): array
    {
        return $this->request('get', 'team', [
            'offset' => max(0, $offset),
            'limit' => max(1, min(50, $limit)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $payload = [], bool $allowNotFound = false): array
    {
        if (! $this->isConfigured()) {
            throw new BundleSocialException(null, 'Google connection is not configured.');
        }

        $baseUrl = rtrim((string) config('services.bundle_social.base_url', 'https://api.bundle.social'), '/').'/api/v1/';

        try {
            /** @var Response $response */
            $response = Http::baseUrl($baseUrl)
                ->withHeaders(['x-api-key' => (string) config('services.bundle_social.api_key')])
                ->acceptJson()
                ->asJson()
                ->timeout(max(1, (int) config('services.bundle_social.timeout', 15)))
                ->connectTimeout(5)
                ->{$method}($path, $payload);
        } catch (ConnectionException $exception) {
            throw new BundleSocialException(null, 'Google connection is unavailable right now.');
        } catch (Throwable $exception) {
            throw new BundleSocialException(null, 'Google connection is unavailable right now.');
        }

        if ($allowNotFound && $response->status() === 404) {
            return [];
        }

        if ($response->failed()) {
            throw new BundleSocialException($response->status(), 'Google connection could not be completed.');
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
