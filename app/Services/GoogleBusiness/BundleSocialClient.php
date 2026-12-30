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
     * @param  array<int, string>  $fields
     * @return array<string, mixed>
     */
    public function getGoogleBusinessLocation(string $teamId, array $fields = []): array
    {
        $query = ['teamId' => $teamId];

        if ($fields !== []) {
            $query['fields'] = array_values($fields);
        }

        return $this->request('get', 'misc/google-business/location', $query);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessAvailableCategories(
        string $teamId,
        string $regionCode,
        string $languageCode,
        ?string $filter = null,
        array $names = [],
    ): array {
        // Google answers 400 to a bare word; its filter names the field it searches.
        $filter = $filter !== null && ! str_contains($filter, '=') ? 'displayName='.$filter : $filter;

        return $this->request('get', 'misc/google-business/location/categories/available', array_filter([
            'teamId' => $teamId,
            'regionCode' => $regionCode,
            'languageCode' => $languageCode,
            'filter' => $filter,
            'names' => $names !== [] ? array_values($names) : null,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessAttributes(string $teamId): array
    {
        return $this->request('get', 'misc/google-business/location/attributes', [
            'teamId' => $teamId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessAvailableAttributes(
        string $teamId,
        ?string $languageCode = null,
        ?string $regionCode = null,
        int $pageSize = 50,
        ?string $pageToken = null,
    ): array {
        return $this->request('get', 'misc/google-business/location/attributes/available', array_filter([
            'teamId' => $teamId,
            'languageCode' => $languageCode,
            'regionCode' => $regionCode,
            'pageSize' => max(1, min(100, $pageSize)),
            'pageToken' => $pageToken,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessServiceList(string $teamId): array
    {
        return $this->request('get', 'misc/google-business/location/service-list', [
            'teamId' => $teamId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessFoodMenus(string $teamId): array
    {
        return $this->request('get', 'misc/google-business/location/food-menus', [
            'teamId' => $teamId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessMedia(
        string $teamId,
        int $pageSize = 250,
        ?string $pageToken = null,
    ): array {
        return $this->request('get', 'misc/google-business/media', array_filter([
            'teamId' => $teamId,
            'pageSize' => max(1, min(250, $pageSize)),
            'pageToken' => $pageToken,
        ], static fn (mixed $value): bool => $value !== null));
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessPlaceActionLinks(string $teamId): array
    {
        return $this->request('get', 'misc/google-business/location/place-action-links', [
            'teamId' => $teamId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleBusinessSearchKeywords(
        string $teamId,
        string $startMonth,
        string $endMonth,
        int $pageSize = 100,
    ): array {
        return $this->request('get', 'misc/google-business/location/search-keywords', [
            'teamId' => $teamId,
            'startMonth' => $startMonth,
            'endMonth' => $endMonth,
            'pageSize' => max(1, min(100, $pageSize)),
        ]);
    }

    /**
     * The provider's stored Google performance payload; empty until it keeps raw analytics for the account.
     *
     * @return array<string, mixed>
     */
    public function getGoogleBusinessPerformance(string $teamId): array
    {
        return $this->request('get', 'analytics/social-account/raw', [
            'teamId' => $teamId,
            'platformType' => 'GOOGLE_BUSINESS',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public function updateGoogleBusinessLocation(string $teamId, array $fields, bool $validateOnly = false): array
    {
        return $this->request('patch', 'misc/google-business/location', [
            'teamId' => $teamId,
            'validateOnly' => $validateOnly,
            ...$fields,
        ]);
    }

    /**
     * @param  array<string, mixed>  $hours
     * @return array<string, mixed>
     */
    public function updateGoogleBusinessHours(
        string $teamId,
        array $fields,
        array $hours,
        bool $validateOnly = false,
    ): array {
        return $this->request('patch', 'misc/google-business/location/hours', [
            'teamId' => $teamId,
            'fields' => array_values($fields),
            'validateOnly' => $validateOnly,
            ...$hours,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $attributes
     * @return array<string, mixed>
     */
    public function updateGoogleBusinessAttributes(string $teamId, array $attributes): array
    {
        return $this->request('patch', 'misc/google-business/location/attributes', [
            'teamId' => $teamId,
            'attributeMask' => collect($attributes)->pluck('name')->implode(','),
            'attributes' => $attributes,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $serviceItems
     * @return array<string, mixed>
     */
    public function updateGoogleBusinessServiceList(string $teamId, array $serviceItems): array
    {
        return $this->request('patch', 'misc/google-business/location/service-list', [
            'teamId' => $teamId,
            'fields' => ['serviceItems'],
            'serviceItems' => $serviceItems,
        ]);
    }

    /**
     * Standard multipart upload; the returned id is then published to Google.
     *
     * @return array<string, mixed>
     */
    public function uploadFile(string $teamId, string $contents, string $fileName): array
    {
        if (! $this->isConfigured()) {
            throw new BundleSocialException(null, 'Google connection is not configured.');
        }

        try {
            $response = Http::baseUrl(rtrim((string) config('services.bundle_social.base_url', 'https://api.bundle.social'), '/').'/api/v1/')
                ->withHeaders(['x-api-key' => (string) config('services.bundle_social.api_key')])
                ->acceptJson()
                ->timeout(60)
                ->connectTimeout(5)
                ->attach('file', $contents, $fileName)
                ->post('upload/', ['teamId' => $teamId]);
        } catch (Throwable) {
            throw new BundleSocialException(null, 'Google connection is unavailable right now.');
        }

        if ($response->failed()) {
            throw new BundleSocialException($response->status(), 'The photo could not be uploaded.');
        }

        return (array) $response->json();
    }

    /**
     * @return array<string, mixed>
     */
    public function createGoogleBusinessMedia(string $teamId, string $uploadId, string $category, ?string $description = null): array
    {
        return $this->request('post', 'misc/google-business/media', array_filter([
            'teamId' => $teamId,
            'uploadId' => $uploadId,
            'category' => $category,
            'description' => $description,
        ], filled(...)));
    }

    /**
     * @return array<string, mixed>
     */
    public function createGoogleBusinessPlaceActionLink(string $teamId, string $uri, string $type): array
    {
        return $this->request('post', 'misc/google-business/location/place-action-links', [
            'teamId' => $teamId,
            'placeActionLink' => ['uri' => $uri, 'placeActionType' => $type],
        ]);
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
    public function unsetGoogleBusinessChannel(string $teamId): array
    {
        return $this->request('post', 'social-account/unset-channel', [
            'type' => 'GOOGLE_BUSINESS',
            'teamId' => $teamId,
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
     * Create a Google Business Profile post. topicType is one of STANDARD,
     * EVENT, OFFER or ALERT. callToActionType and callToActionUrl are the
     * provider-native button concepts, separate from descriptive post text.
     *
     * @param  array<string, mixed>  $googleBusinessData
     * @return array<string, mixed>
     */
    public function createPost(string $teamId, string $socialAccountId, array $googleBusinessData): array
    {
        return $this->request('post', 'post', [
            'socialAccountTypes' => ['GOOGLE_BUSINESS'],
            'data' => [
                'GOOGLE_BUSINESS' => [
                    'socialAccountId' => $socialAccountId,
                    ...$googleBusinessData,
                ],
            ],
        ]);
    }

    /**
     * Start an asynchronous Google review import. count is between 1 and 250.
     *
     * @return array<string, mixed>
     */
    public function startGoogleReviewsImport(string $teamId, int $count = 50): array
    {
        return $this->request('post', 'misc/google-business/reviews/import', [
            'teamId' => $teamId,
            'count' => max(1, min(250, $count)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getGoogleReviewsImportStatus(string $teamId, ?string $importId = null): array
    {
        return $importId === null
            ? $this->request('get', 'misc/google-business/reviews/import', ['teamId' => $teamId])
            : $this->request('get', 'misc/google-business/reviews/import/'.rawurlencode($importId));
    }

    /**
     * @return array<string, mixed>
     */
    public function listGoogleReviews(string $teamId, int $pageSize = 50, int $offset = 0): array
    {
        return $this->request('get', 'misc/google-business/reviews', [
            'teamId' => $teamId,
            'limit' => max(1, min(250, $pageSize)),
        ] + ($offset > 0 ? ['offset' => $offset] : []));
    }

    /**
     * @return array<string, mixed>
     */
    public function updateGoogleReviewReply(string $teamId, string $reviewId, string $reply): array
    {
        return $this->request('put', 'misc/google-business/reviews/'.rawurlencode($reviewId).'/reply', [
            'teamId' => $teamId,
            'reply' => $reply,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteGoogleReviewReply(string $teamId, string $reviewId): array
    {
        return $this->request('delete', 'misc/google-business/reviews/'.rawurlencode($reviewId).'/reply', [
            'teamId' => $teamId,
        ], allowNotFound: true);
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
