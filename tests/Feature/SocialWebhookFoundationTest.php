<?php

namespace Tests\Feature;

use App\Models\SocialWebhookEvent;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialWebhookService;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SocialWebhookFoundationTest extends FeatureTest
{
    public function test_webhook_rejects_invalid_signature(): void
    {
        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);

        $request = Request::create('/api/greplio/bundle-social/webhook', 'POST', [], [], [], [
            'HTTP_x-signature' => 'bad-signature',
        ], '{}');

        $this->expectException(HttpException::class);

        app(SocialWebhookService::class)->handle($request);
    }

    public function test_webhook_is_idempotent(): void
    {
        $this->app->instance(BundleSocialClientInterface::class, new ArrayBundleSocialClient);

        $payload = [
            'type' => 'social-account.updated',
            'data' => [
                'id' => 'sa_123',
                'teamId' => 'team_123',
            ],
        ];

        $request = fn (): Request => Request::create('/api/greplio/bundle-social/webhook', 'POST', [], [], [], [
            'HTTP_x-signature' => 'valid-signature',
            'CONTENT_TYPE' => 'application/json',
        ], json_encode($payload));

        app(SocialWebhookService::class)->handle($request());
        app(SocialWebhookService::class)->handle($request());

        $this->assertSame(1, SocialWebhookEvent::query()->count());
    }
}
