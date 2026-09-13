<?php

namespace Tests\Feature;

use App\Exceptions\GreplioExternalWriteBlockedException;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\SocialAuditEvent;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\BundleSocial\BundleGoogleReviewClient;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\BundleSocial\BundleSocialPostClient;
use App\Services\Greplio\Operations\GreplioExternalWriteGate;
use App\Services\Greplio\ReviewRequestEmailSender;
use App\Services\Greplio\ReviewRequestSmsSender;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class GreplioExternalWriteGateStep24ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('services.greplio.external_writes.enabled', false);
        config()->set('services.greplio.external_writes.tenant_allowlist', []);
        config()->set('services.greplio.external_writes.paused_tenants', []);
        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_pilot_write_gate_is_closed_by_default(): void
    {
        $tenant = $this->createTenant();
        $gate = app(GreplioExternalWriteGate::class);

        $this->assertFalse($gate->globallyEnabled());
        $this->assertFalse($gate->status($tenant->id)['open']);
        $this->assertStringContainsString('closed', $gate->status($tenant->id)['reason']);

        $this->expectException(GreplioExternalWriteBlockedException::class);
        $gate->assertOpen((int) $tenant->id, GreplioExternalWriteGate::WORKFLOW_GOOGLE_POST);
    }

    public function test_gate_blocks_google_post_publication_before_any_provider_call(): void
    {
        $post = LocationSeoSuggestion::factory()->create();

        try {
            app(BundleGooglePostPublisher::class)->publish($post);
            $this->fail('Expected the pilot write gate to block Google post publication.');
        } catch (GreplioExternalWriteBlockedException) {
            $this->assertTrue(true);
        }

        Http::assertNothingSent();
        $this->assertNull($post->fresh()->provider_post_id);
        $this->assertNull($post->fresh()->published_at);
    }

    public function test_gate_blocks_review_reply_publication(): void
    {
        $tenant = $this->createTenant();
        $review = Review::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant);

        $this->expectException(GreplioExternalWriteBlockedException::class);

        app(BundleReviewReplyPublisher::class)->publish($review, $user, $tenant, 'Thank you.');
    }

    public function test_gate_blocks_review_request_email_and_sms_sends(): void
    {
        $setting = ReviewRequestSendingSetting::factory()->create();
        $recipient = ReviewRequestCampaignRecipient::factory()->create();
        $gate = app(GreplioExternalWriteGate::class);

        try {
            app(ReviewRequestEmailSender::class)->send($recipient, $setting);
            $this->fail('Expected the pilot write gate to block review request email.');
        } catch (GreplioExternalWriteBlockedException) {
            $this->assertTrue(true);
        }

        try {
            app(ReviewRequestSmsSender::class)->send($recipient, $setting);
            $this->fail('Expected the pilot write gate to block review request SMS.');
        } catch (GreplioExternalWriteBlockedException) {
            $this->assertTrue(true);
        }

        $this->expectException(GreplioExternalWriteBlockedException::class);
        $gate->assertOpen((int) $setting->tenant_id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REQUEST);
    }

    public function test_transport_clients_cannot_bypass_the_global_lock(): void
    {
        $postClient = app(BundleSocialPostClient::class);
        $reviewClient = app(BundleGoogleReviewClient::class);

        foreach ([
            fn () => $postClient->createPost(['teamId' => 'team-x']),
            fn () => $reviewClient->reply('review-x', ['teamId' => 'team-x', 'comment' => 'hi']),
            fn () => $reviewClient->deleteReply('review-x', ['teamId' => 'team-x']),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected the pilot write gate to block the provider transport write.');
            } catch (GreplioExternalWriteBlockedException) {
                $this->assertTrue(true);
            }
        }

        Http::assertNothingSent();
    }

    public function test_enabled_gate_still_blocks_tenants_outside_the_allowlist(): void
    {
        config()->set('services.greplio.external_writes.enabled', true);
        config()->set('services.greplio.external_writes.tenant_allowlist', ['999999']);

        $tenant = $this->createTenant();
        $status = app(GreplioExternalWriteGate::class)->status($tenant->id);

        $this->assertFalse($status['open']);
        $this->assertFalse($status['tenant_allowed']);
    }

    public function test_paused_tenant_remains_blocked_even_when_the_gate_is_enabled(): void
    {
        $tenant = $this->createTenant();
        config()->set('services.greplio.external_writes.enabled', true);
        config()->set('services.greplio.external_writes.paused_tenants', [(string) $tenant->id]);

        $status = app(GreplioExternalWriteGate::class)->status($tenant->id);

        $this->assertTrue($status['tenant_paused']);
        $this->assertFalse($status['open']);
    }

    public function test_blocked_attempt_is_audited_without_secrets(): void
    {
        $tenant = $this->createTenant();

        try {
            app(GreplioExternalWriteGate::class)->assertOpen((int) $tenant->id, GreplioExternalWriteGate::WORKFLOW_REVIEW_REPLY);
        } catch (GreplioExternalWriteBlockedException) {
            // Expected.
        }

        $event = SocialAuditEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('event', 'external_write_blocked')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(GreplioExternalWriteGate::WORKFLOW_REVIEW_REPLY, $event->metadata['workflow']);
        $this->assertStringNotContainsString('token', strtolower(json_encode($event->metadata)));
    }

    public function test_every_canonical_external_write_boundary_uses_the_gate(): void
    {
        $boundaries = [
            app_path('Services/Greplio/BundleGooglePostPublisher.php'),
            app_path('Services/Greplio/BundleSocial/BundleReviewReplyPublisher.php'),
            app_path('Services/Greplio/BundleSocial/BundleSocialPostClient.php'),
            app_path('Services/Greplio/BundleSocial/BundleGoogleReviewClient.php'),
            app_path('Services/Greplio/ReviewRequestEmailSender.php'),
            app_path('Services/Greplio/ReviewRequestSmsSender.php'),
        ];

        foreach ($boundaries as $path) {
            $this->assertStringContainsString(
                'GreplioExternalWriteGate',
                (string) file_get_contents($path),
                basename($path).' must enforce the canonical pilot write gate.',
            );
        }

        $this->assertFileExists(base_path('app/Exceptions/GreplioExternalWriteBlockedException.php'));
    }

    public function test_tenant_identification_by_uuid_works_for_the_allowlist(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        config()->set('services.greplio.external_writes.enabled', true);
        config()->set('services.greplio.external_writes.tenant_allowlist', [(string) $tenant->uuid]);

        $this->assertTrue(app(GreplioExternalWriteGate::class)->status($tenant->id)['open']);
        $this->assertFalse(app(GreplioExternalWriteGate::class)->status($otherTenant->id)['open']);
    }
}
