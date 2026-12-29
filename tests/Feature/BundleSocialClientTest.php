<?php

namespace Tests\Feature;

use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class BundleSocialClientTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
        config()->set('services.bundle_social.timeout', 5);
    }

    public function test_health_check_uses_the_current_base_url_and_api_key_header(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/' => Http::response(['status' => 'ok']),
        ]);

        $this->assertSame(['status' => 'ok'], app(BundleSocialClient::class)->health());

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://bundle.test/api/v1/'
            && $request->hasHeader('x-api-key', 'test-bundle-key'));
    }

    public function test_google_connection_uses_the_documented_custom_ui_contract(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/social-account/connect' => Http::response([
                'url' => 'https://accounts.google.com/o/oauth2/v2/auth?client_id=test',
            ]),
        ]);

        $authorization = app(BundleSocialClient::class)->connectGoogleBusinessAccount(
            'team_1',
            'https://dev.greplio.test/dashboard/tenant/google-callback',
        );

        $this->assertStringStartsWith('https://accounts.google.com/', $authorization['url']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://bundle.test/api/v1/social-account/connect'
            && $request['type'] === 'GOOGLE_BUSINESS'
            && $request['teamId'] === 'team_1'
            && $request['redirectUrl'] === 'https://dev.greplio.test/dashboard/tenant/google-callback');
    }

    public function test_google_disconnect_uses_the_documented_delete_contract(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/social-account/disconnect' => Http::response([
                'id' => 'account_1',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_1',
            ]),
        ]);

        app(BundleSocialClient::class)->disconnectGoogleBusinessAccount('team_1');

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'DELETE'
            && $request->url() === 'https://bundle.test/api/v1/social-account/disconnect'
            && $request['teamId'] === 'team_1'
            && $request['type'] === 'GOOGLE_BUSINESS');
    }

    public function test_google_channel_selection_uses_the_documented_set_channel_contract(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/social-account/set-channel' => Http::response([
                'id' => 'account_1',
                'type' => 'GOOGLE_BUSINESS',
                'teamId' => 'team_1',
                'externalId' => 'location_1',
                'channels' => [['id' => 'location_1', 'name' => 'Main Street']],
            ]),
        ]);

        $account = app(BundleSocialClient::class)
            ->setGoogleBusinessChannel('team_1', 'location_1');

        $this->assertSame('location_1', $account['externalId']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://bundle.test/api/v1/social-account/set-channel'
            && $request['type'] === 'GOOGLE_BUSINESS'
            && $request['teamId'] === 'team_1'
            && $request['channelId'] === 'location_1');
    }

    public function test_search_keywords_use_the_verified_query_contract(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/misc/google-business/location/search-keywords*' => Http::response([
                'location' => 'locations/123',
                'range' => ['startMonth' => '2026-10', 'endMonth' => '2026-12'],
                'searchKeywords' => [
                    ['searchKeyword' => 'coffee', 'value' => 42, 'threshold' => 15],
                ],
            ]),
        ]);

        $response = app(BundleSocialClient::class)->getGoogleBusinessSearchKeywords(
            'team_1',
            '2026-10',
            '2026-12',
            20,
        );

        $this->assertSame('coffee', $response['searchKeywords'][0]['searchKeyword']);
        $this->assertSame(42, $response['searchKeywords'][0]['value']);
        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), 'misc/google-business/location/search-keywords')
            && $request['teamId'] === 'team_1'
            && $request['startMonth'] === '2026-10'
            && $request['endMonth'] === '2026-12'
            && $request['pageSize'] === 20);
    }

    public function test_missing_google_account_and_team_are_treated_as_already_absent(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/social-account/by-type*' => Http::response([], 404),
            'https://bundle.test/api/v1/team/team_missing' => Http::response([], 404),
        ]);

        $client = app(BundleSocialClient::class);

        $this->assertNull($client->getGoogleBusinessAccount('team_missing'));
        $this->assertSame([], $client->deleteTeam('team_missing'));
    }

    public function test_provider_errors_are_typed_and_customer_safe(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/team/' => Http::response([
                'message' => 'raw provider detail',
            ], 401),
        ]);

        try {
            app(BundleSocialClient::class)->createTeam('Greplio location');
            $this->fail('Expected provider failure.');
        } catch (BundleSocialException $exception) {
            $this->assertSame(401, $exception->status);
            $this->assertStringNotContainsString('raw provider detail', $exception->getMessage());
        }
    }

    public function test_timeout_is_reported_as_an_unavailable_provider(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://bundle.test/api/v1/team/' => static fn (): never => throw new ConnectionException('timed out'),
        ]);

        $this->expectException(BundleSocialException::class);

        app(BundleSocialClient::class)->createTeam('Greplio location');
    }

    public function test_a_category_search_names_the_field_google_filters_on(): void
    {
        Http::fake(['https://bundle.test/*' => Http::response(['categories' => []])]);

        app(BundleSocialClient::class)->getGoogleBusinessAvailableCategories('team_1', 'US', 'en', 'Dentist');

        Http::assertSent(fn (Request $request): bool => ($request->data()['filter'] ?? null) === 'displayName=Dentist');
    }
}
