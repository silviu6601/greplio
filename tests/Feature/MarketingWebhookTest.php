<?php

namespace Tests\Feature;

use App\Constants\MarketingPostStatus;
use App\Models\MarketingPost;
use App\Models\MarketingPostVariant;
use App\Models\MarketingPublishEvent;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Testing\TestResponse;

class MarketingWebhookTest extends MarketingTestCase
{
    private const SECRET = 'test-webhook-secret';

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sendWebhook(?array $payload, ?string $signature, ?string $rawBody = null): TestResponse
    {
        $body = $rawBody ?? (string) json_encode($payload);
        $headers = ['CONTENT_TYPE' => 'application/json'];

        if ($signature !== null) {
            $headers['HTTP_X_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/webhooks/bundle-social', [], [], [], $headers, $body);
    }

    private function signature(string $body, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    /**
     * @return array<string, mixed>
     */
    private function publishedEvent(string $remoteId, string $referenceKey): array
    {
        return [
            'type' => 'post.published',
            'data' => [
                'id' => $remoteId,
                'status' => 'POSTED',
                'referenceKey' => $referenceKey,
                'updatedAt' => '2026-09-30T10:00:00.000Z',
                'externalData' => [
                    'LINKEDIN' => ['id' => 'li_1', 'permalink' => 'https://linkedin.example/p/1'],
                ],
            ],
        ];
    }

    public function test_valid_signature_updates_the_local_post_and_stores_per_platform_result(): void
    {
        $post = $this->marketingPost([
            'internal_title' => 'Webhook publish target',
            'status' => MarketingPostStatus::SCHEDULED->value,
            'bundle_post_id' => 'post_hook_1',
            'target_platforms' => ['LINKEDIN'],
        ]);

        MarketingPostVariant::query()->create([
            'marketing_post_id' => $post->getKey(),
            'platform' => 'LINKEDIN',
            'text' => 'copy',
            'status' => 'scheduled',
        ]);

        $body = (string) json_encode($this->publishedEvent('post_hook_1', $post->referenceKey()));

        $this->sendWebhook(json_decode($body, true), $this->signature($body))->assertStatus(200);

        $post->refresh();
        $this->assertSame(MarketingPostStatus::PUBLISHED->value, $post->status);
        $this->assertNotNull($post->published_at);

        $this->assertDatabaseHas('marketing_post_variants', [
            'marketing_post_id' => $post->getKey(),
            'platform' => 'LINKEDIN',
            'status' => 'published',
            'remote_url' => 'https://linkedin.example/p/1',
        ]);

        $this->assertDatabaseHas('marketing_publish_events', [
            'event_type' => 'post.published',
            'remote_status' => 'POSTED',
            'signature_valid' => 1,
        ]);
    }

    public function test_error_status_is_recorded_truthfully(): void
    {
        $post = $this->marketingPost([
            'internal_title' => 'Webhook error target',
            'status' => MarketingPostStatus::SCHEDULED->value,
            'bundle_post_id' => 'post_hook_err',
            'target_platforms' => ['LINKEDIN'],
        ]);

        $event = [
            'type' => 'post.published',
            'data' => [
                'id' => 'post_hook_err',
                'status' => 'ERROR',
                'referenceKey' => $post->referenceKey(),
                'updatedAt' => '2026-09-30T11:00:00.000Z',
                'errorsVerbose' => ['LinkedIn rejected the post: token expired'],
            ],
        ];

        $body = (string) json_encode($event);
        $this->sendWebhook($event, $this->signature($body))->assertStatus(200);

        $post->refresh();
        $this->assertSame(MarketingPostStatus::FAILED->value, $post->status);
        $this->assertNotNull($post->failed_at);
        $this->assertStringContainsString('token expired', (string) $post->failure_reason);
    }

    public function test_invalid_signature_is_rejected_and_nothing_is_persisted(): void
    {
        $body = (string) json_encode($this->publishedEvent('post_bad', 'greplio-marketing:missing'));

        $this->sendWebhook(json_decode($body, true), 'deadbeef')->assertStatus(401);

        $this->assertFalse(MarketingPublishEvent::query()->where('remote_post_id', 'post_bad')->exists());
    }

    public function test_missing_signature_is_rejected(): void
    {
        $this->sendWebhook($this->publishedEvent('post_missing', 'greplio-marketing:x'), null)->assertStatus(401);

        $this->assertFalse(MarketingPublishEvent::query()->where('remote_post_id', 'post_missing')->exists());
    }

    public function test_modified_body_invalidates_a_previously_valid_signature(): void
    {
        $original = (string) json_encode($this->publishedEvent('post_mod', 'greplio-marketing:y'));
        $signature = $this->signature($original);

        $this->sendWebhook(null, $signature, str_replace('post_mod', 'post_mod_x', $original))->assertStatus(401);

        $this->assertFalse(MarketingPublishEvent::query()->where('remote_post_id', 'post_mod')->exists());
    }

    public function test_replayed_event_is_idempotent(): void
    {
        $post = $this->marketingPost([
            'internal_title' => 'Replay target',
            'status' => MarketingPostStatus::SCHEDULED->value,
            'bundle_post_id' => 'post_replay',
            'target_platforms' => ['LINKEDIN'],
        ]);

        $event = $this->publishedEvent('post_replay', $post->referenceKey());
        $body = (string) json_encode($event);
        $signature = $this->signature($body);

        $this->sendWebhook($event, $signature)->assertStatus(200);
        $this->sendWebhook($event, $signature)->assertStatus(200);

        $this->assertSame(1, MarketingPublishEvent::query()->where('remote_post_id', 'post_replay')->count());
    }

    public function test_unknown_remote_post_is_handled_without_error(): void
    {
        $event = $this->publishedEvent('post_unknown', 'greplio-marketing:unknown');
        $body = (string) json_encode($event);

        $this->sendWebhook($event, $this->signature($body))->assertStatus(200);

        $this->assertDatabaseHas('marketing_publish_events', [
            'remote_post_id' => 'post_unknown',
            'marketing_post_id' => null,
        ]);
    }

    public function test_social_account_events_update_the_account_mirror(): void
    {
        $event = [
            'type' => 'social-account.created',
            'data' => [
                'id' => 'sa_hook',
                'type' => 'LINKEDIN',
                'teamId' => 'team_greplio',
                'username' => 'greplio',
                'displayName' => 'Greplio',
                'accessToken' => 'should-never-be-stored',
            ],
        ];

        $body = (string) json_encode($event);
        $this->sendWebhook($event, $this->signature($body))->assertStatus(200);

        $this->assertDatabaseHas('marketing_social_accounts', [
            'remote_id' => 'sa_hook',
            'platform' => 'LINKEDIN',
            'status' => 'connected',
        ]);

        $this->assertStringNotContainsString(
            'should-never-be-stored',
            (string) json_encode(MarketingPublishEvent::query()->first()?->payload),
        );
    }

    public function test_webhook_secret_is_never_returned_or_persisted(): void
    {
        $body = (string) json_encode($this->publishedEvent('post_secret', 'greplio-marketing:secret'));

        $response = $this->sendWebhook(json_decode($body, true), $this->signature($body));

        $this->assertStringNotContainsString(self::SECRET, $response->getContent() ?: '');
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode(MarketingPost::query()->pluck('failure_reason')->all()));
    }

    /**
     * Regression: the framework web group applies PreventRequestForgery (the
     * base class), so excluding only VerifyCsrfToken (a subclass) left the
     * live endpoint returning HTTP 419 instead of signature-verified 401/200.
     */
    public function test_route_excludes_the_csrf_middleware_the_app_actually_applies(): void
    {
        $router = app('router');

        $route = collect($router->getRoutes())->first(
            static fn ($route): bool => $route->uri() === 'webhooks/bundle-social',
        );

        $this->assertNotNull($route);
        $this->assertContains(PreventRequestForgery::class, $router->getMiddlewareGroups()['web']);
        $this->assertNotContains(PreventRequestForgery::class, $router->gatherRouteMiddleware($route));
    }
}
