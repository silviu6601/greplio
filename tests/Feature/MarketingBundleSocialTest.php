<?php

namespace Tests\Feature;

use App\Constants\MarketingPostStatus;
use App\Models\MarketingMedia;
use App\Models\MarketingPost;
use App\Models\MarketingSocialAccount;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use App\Services\Greplio\Marketing\MarketingPlatformVariantBuilder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class MarketingBundleSocialTest extends MarketingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->connectedAccount('LINKEDIN', 'sa_linkedin');
    }

    /**
     * @return array<string, mixed>
     */
    private function readyPost(string $title = 'Bundle contract post'): MarketingPost
    {
        $post = $this->marketingPost([
            'internal_title' => $title,
            'status' => MarketingPostStatus::READY->value,
            'target_platforms' => ['LINKEDIN'],
            'core_copy' => 'Greplio helps multi-location teams spot recurring customer problems across locations.',
            'cta_url' => 'https://greplio.com',
        ]);

        app(MarketingPlatformVariantBuilder::class)->sync($post, [
            'LINKEDIN' => ['text' => 'Greplio helps multi-location teams spot recurring customer problems across locations.'],
        ]);

        return $post->refresh();
    }

    private function connectedAccount(string $platform, string $remoteId): MarketingSocialAccount
    {
        return MarketingSocialAccount::query()->updateOrCreate(['remote_id' => $remoteId], [
            'platform' => $platform,
            'team_id' => 'team_greplio',
            'name' => 'Greplio',
            'status' => 'connected',
            'publishing_enabled' => true,
        ]);
    }

    public function test_create_post_sends_api_key_team_reference_key_and_platform_mapping(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/post' => Http::response(['id' => 'post_1', 'status' => 'SCHEDULED']),
        ]);

        $post = $this->readyPost();
        $post->forceFill(['scheduled_at' => now()->addDay()])->save();
        app(MarketingPlatformVariantBuilder::class)->sync($post->refresh(), [
            'LINKEDIN' => ['text' => 'Greplio helps multi-location teams spot recurring customer problems across locations.'],
        ]);

        $post = $post->refresh();

        $result = app(MarketingBundleSocialService::class)->submit($post);

        $this->assertTrue($result['ok'], (string) $result['error']);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://bundle.test/api/v1/post'
                && $request->method() === 'POST'
                && $request->hasHeader('x-api-key', 'test-bundle-key')
                && $request['teamId'] === 'team_greplio'
                && $request['socialAccountTypes'] === ['LINKEDIN']
                && $request['status'] === 'SCHEDULED'
                && str_starts_with((string) $request['referenceKey'], 'greplio-marketing:')
                && str_ends_with((string) $request['postDate'], 'Z')
                && isset($request['data']['LINKEDIN']['text'])
                && str_contains((string) $request['data']['LINKEDIN']['link'], 'utm_source=linkedin')
                && str_contains((string) $request['data']['LINKEDIN']['link'], 'utm_medium=social');
        });

        $this->assertSame('post_1', $post->refresh()->bundle_post_id);
        $this->assertSame(MarketingPostStatus::SCHEDULED->value, $post->status);
    }

    /**
     * Regression: bundle.social validates postDate on every create, including
     * DRAFT. An empty postDate is rejected with "Invalid date, or outside the
     * 2000-2100 range", so a draft must carry a real UTC timestamp.
     */
    public function test_draft_create_sends_a_valid_utc_post_date(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/post' => Http::response(['id' => 'post_draft', 'status' => 'DRAFT']),
        ]);

        $post = $this->readyPost();

        $result = app(MarketingBundleSocialService::class)->submit($post);

        $this->assertTrue($result['ok'], (string) $result['error']);

        Http::assertSent(function (Request $request): bool {
            $postDate = (string) $request['postDate'];

            return $request->url() === 'https://bundle.test/api/v1/post'
                && $request['status'] === 'DRAFT'
                && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/', $postDate) === 1;
        });

        $this->assertSame('DRAFT', $post->refresh()->bundle_status);
    }

    public function test_reference_key_is_stable_and_prevents_duplicate_creates(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/post' => Http::response(['id' => 'post_dup', 'status' => 'DRAFT']),
        ]);

        $post = $this->readyPost();
        $referenceKey = $post->referenceKey();

        app(MarketingBundleSocialService::class)->submit($post);
        app(MarketingBundleSocialService::class)->submit($post->refresh());

        $this->assertSame($referenceKey, $post->refresh()->referenceKey());
        Http::assertSentCount(1);
    }

    public function test_media_upload_id_is_attached_to_the_post_payload(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/upload' => Http::response(['id' => 'upload_123']),
            'https://bundle.test/api/v1/post' => Http::response(['id' => 'post_media', 'status' => 'DRAFT']),
        ]);

        $post = $this->readyPost();

        MarketingMedia::query()->create([
            'marketing_post_id' => $post->getKey(),
            'type' => 'image',
            'disk' => 'public',
            'storage_path' => 'greplio/marketing/test.png',
            'mime' => 'image/png',
            'alt_text' => 'Test image',
            'provider' => 'openai',
            'model' => 'gpt-image-2',
            'status' => 'ready',
        ]);

        // Write a real file so the multipart upload path is exercised.
        Storage::disk('public')->put(
            'greplio/marketing/test.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
        );

        $result = app(MarketingBundleSocialService::class)->submit($post->refresh());

        $this->assertTrue($result['ok'], (string) $result['error']);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/post')
            && ($request['data']['LINKEDIN']['uploadIds'][0] ?? null) === 'upload_123');

        $this->assertSame('upload_123', $post->refresh()->primaryImage()?->bundle_upload_id);
    }

    public function test_first_comment_is_created_through_the_comments_api(): void
    {
        $this->connectedAccount('FACEBOOK', 'sa_facebook');

        Http::fake([
            'https://bundle.test/api/v1/post' => Http::response(['id' => 'post_fc', 'status' => 'DRAFT']),
            'https://bundle.test/api/v1/comment' => Http::response(['id' => 'comment_1', 'status' => 'POSTED']),
        ]);

        $post = $this->marketingPost([
            'internal_title' => 'First comment contract',
            'status' => MarketingPostStatus::READY->value,
            'target_platforms' => ['FACEBOOK'],
            'core_copy' => 'Greplio keeps checking important reputation signals while your team is away.',
        ]);

        app(MarketingPlatformVariantBuilder::class)->sync($post, [
            'FACEBOOK' => [
                'text' => 'Greplio keeps checking important reputation signals while your team is away.',
                'first_comment' => '#ReputationManagement #GoogleReviews',
            ],
        ]);

        app(MarketingBundleSocialService::class)->submit($post->refresh());

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/comment')
            && $request['internalPostId'] === 'post_fc'
            && str_contains((string) ($request['data']['FACEBOOK']['text'] ?? ''), '#GoogleReviews'));
    }

    public function test_unauthorized_and_rate_limited_responses_mark_the_post_needs_attention(): void
    {
        foreach ([401, 429] as $status) {
            Http::fake([
                'https://bundle.test/api/v1/post' => Http::response(['message' => 'nope'], $status),
                'https://bundle.test/api/v1/post/reference-key/*' => Http::response(['message' => 'not found'], 404),
            ]);

            $post = $this->readyPost('Failure status '.$status);
            $result = app(MarketingBundleSocialService::class)->submit($post);

            $this->assertFalse($result['ok'], 'status '.$status);
            $this->assertSame(MarketingPostStatus::NEEDS_ATTENTION->value, $post->refresh()->status);
            $this->assertNotEmpty($post->failure_reason);
        }
    }

    public function test_5xx_response_is_truthfully_reported_as_uncertain(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/post' => Http::response(['message' => 'server exploded'], 500),
            'https://bundle.test/api/v1/post/reference-key/*' => Http::response(['message' => 'not found'], 404),
        ]);

        $post = $this->readyPost('Five hundred');
        $result = app(MarketingBundleSocialService::class)->submit($post);

        $this->assertFalse($result['ok']);
        $this->assertSame('bundle_create_uncertain', $post->refresh()->failure_reason);
    }

    public function test_timeout_reconciles_by_reference_key_without_duplicate_create(): void
    {
        $createAttempts = 0;
        $lookups = 0;

        Http::fake(function (Request $request) use (&$createAttempts, &$lookups) {
            if (str_ends_with($request->url(), '/api/v1/post') && $request->method() === 'POST') {
                $createAttempts++;

                throw new ConnectionException('timeout');
            }

            if (str_contains($request->url(), '/api/v1/post/reference-key/')) {
                $lookups++;

                return Http::response(['id' => 'post_recovered', 'status' => 'SCHEDULED']);
            }

            return Http::response(['id' => 'unexpected']);
        });

        $post = $this->readyPost('Timeout reconciliation');
        $result = app(MarketingBundleSocialService::class)->submit($post);

        $this->assertTrue($result['ok'], (string) $result['error']);
        $this->assertSame('post_recovered', $post->refresh()->bundle_post_id);

        // Exactly one create attempt: the timeout is reconciled, never retried
        // blindly.
        $this->assertSame(1, $createAttempts);
        $this->assertSame(1, $lookups);
    }

    public function test_retry_uses_the_bundle_retry_endpoint(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/post/post_failed/retry' => Http::response(['id' => 'post_failed', 'status' => 'PROCESSING']),
        ]);

        $post = $this->marketingPost([
            'internal_title' => 'Retry me',
            'status' => MarketingPostStatus::FAILED->value,
            'target_platforms' => ['LINKEDIN'],
            'bundle_post_id' => 'post_failed',
        ]);

        $result = app(MarketingBundleSocialService::class)->retry($post);

        $this->assertTrue($result['ok']);
        $this->assertSame(MarketingPostStatus::PUBLISHING->value, $post->refresh()->status);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/post/post_failed/retry'));
    }

    public function test_cancel_soft_deletes_the_remote_scheduled_post(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/post/post_sched' => Http::response(['id' => 'post_sched', 'status' => 'DELETED']),
        ]);

        $post = $this->marketingPost([
            'internal_title' => 'Cancel me',
            'status' => MarketingPostStatus::SCHEDULED->value,
            'target_platforms' => ['LINKEDIN'],
            'bundle_post_id' => 'post_sched',
        ]);

        $result = app(MarketingBundleSocialService::class)->cancel($post);

        $this->assertTrue($result['ok']);
        $this->assertSame(MarketingPostStatus::CANCELLED->value, $post->refresh()->status);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE');
    }

    public function test_platforms_without_a_connected_account_are_never_targets(): void
    {
        Http::fake();

        $post = $this->marketingPost([
            'internal_title' => 'No instagram account',
            'status' => MarketingPostStatus::READY->value,
            'target_platforms' => ['INSTAGRAM'],
            'core_copy' => 'Greplio keeps checking important reputation signals.',
        ]);

        $result = app(MarketingBundleSocialService::class)->submit($post);

        $this->assertFalse($result['ok']);
        $this->assertSame('no_target_platforms', $result['error']);
        Http::assertNothingSent();
    }

    public function test_health_and_account_sync_use_the_canonical_client(): void
    {
        Http::fake([
            'https://bundle.test/api/v1/' => Http::response(['status' => 'ok']),
            'https://bundle.test/api/v1/team/team_greplio' => Http::response([
                'id' => 'team_greplio',
                'socialAccounts' => [
                    ['id' => 'sa_x', 'type' => 'TWITTER', 'username' => 'greplio', 'displayName' => 'Greplio'],
                ],
            ]),
        ]);

        $service = app(MarketingBundleSocialService::class);

        $this->assertTrue($service->health()['ok']);

        $sync = $service->syncAccounts();
        $this->assertTrue($sync['ok']);
        $this->assertSame(1, $sync['synced']);
        $this->assertDatabaseHas('marketing_social_accounts', ['remote_id' => 'sa_x', 'platform' => 'X']);
    }
}
