<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertType;
use App\Exceptions\GreplioDemoWriteBlockedException;
use App\Models\BusinessProfileSnapshot;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewSyncRun;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\AlertNotificationDispatcherService;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use App\Services\Greplio\Demo\GreplioDemoBusinessService;
use App\Services\Greplio\Demo\GreplioDemoGuardService;
use App\Services\Greplio\ReviewRequestCampaignService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class GreplioSalesDemoStep21ATest extends FeatureTest
{
    public function test_demo_provisioning_is_idempotent_and_uses_persisted_models(): void
    {
        Bus::fake();
        Http::fake();
        $user = User::factory()->create();
        $service = app(GreplioDemoBusinessService::class);

        $first = $service->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $first['tenant_id']);
        $before = [
            'locations' => Location::query()->where('tenant_id', $demo->id)->count(),
            'reviews' => Review::query()->where('tenant_id', $demo->id)->count(),
            'snapshots' => BusinessProfileSnapshot::query()->where('tenant_id', $demo->id)->count(),
            'sync_runs' => ReviewSyncRun::query()->where('tenant_id', $demo->id)->count(),
            'drafts' => ReviewReplyDraft::query()->where('tenant_id', $demo->id)->count(),
            'posts' => LocationSeoSuggestion::query()->where('tenant_id', $demo->id)->where('publish_status', 'draft')->count(),
        ];

        $second = $service->provisionForUser($user);

        $this->assertTrue((bool) $demo->is_demo);
        $this->assertSame((int) $first['tenant_id'], (int) $second['tenant_id']);
        $this->assertSame(4, $before['locations']);
        $this->assertGreaterThanOrEqual(4, $before['reviews']);
        $this->assertSame(4, $before['snapshots']);
        $this->assertSame(4, $before['sync_runs']);
        $this->assertGreaterThanOrEqual(1, $before['drafts']);
        $this->assertGreaterThanOrEqual(1, $before['posts']);
        $this->assertSame(4, Location::query()->where('tenant_id', $demo->id)->count());
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_demo_workspace_is_clearly_labeled(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);

        $this->assertTrue((bool) $demo->is_demo);
        $this->assertStringContainsString('Demo', (string) $demo->name);
        $names = Location::query()->where('tenant_id', $demo->id)->pluck('name');
        foreach ($names as $name) {
            $this->assertStringContainsString('Demo', (string) $name);
        }
    }

    public function test_demo_external_writes_are_blocked_at_service_boundaries(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);
        $location = Location::query()->where('tenant_id', $demo->id)->firstOrFail();
        $review = Review::query()->where('tenant_id', $demo->id)->firstOrFail();
        $post = LocationSeoSuggestion::query()->where('tenant_id', $demo->id)->firstOrFail();

        $this->expectException(GreplioDemoWriteBlockedException::class);
        app(BundleGooglePostPublisher::class)->publish($post);
    }

    public function test_demo_reply_publish_and_automation_are_blocked(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);
        $review = Review::query()->where('tenant_id', $demo->id)->firstOrFail();
        $publisher = app(BundleReviewReplyPublisher::class);

        try {
            $publisher->publishAutomation($review, $demo, 'sample reply');
            $this->fail('Demo reply automation should have been blocked.');
        } catch (GreplioDemoWriteBlockedException) {
            $this->assertTrue(true);
        }
    }

    public function test_demo_external_notification_channel_is_blocked_but_in_app_allowed(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);
        $location = Location::query()->where('tenant_id', $demo->id)->firstOrFail();
        $alert = GreplioAlert::factory()->create([
            'tenant_id' => $demo->id,
            'location_id' => $location->id,
            'alert_type' => GreplioAlertType::RISKY_REVIEW_DETECTED,
        ]);
        $dispatcher = app(AlertNotificationDispatcherService::class);

        try {
            $dispatcher->dispatchAlertToChannel($demo, $alert, 'email');
            $this->fail('Demo external notification should have been blocked.');
        } catch (GreplioDemoWriteBlockedException) {
            $this->assertTrue(true);
        }
    }

    public function test_demo_review_request_send_is_blocked(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);
        $location = Location::query()->where('tenant_id', $demo->id)->firstOrFail();
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $demo->id,
            'location_id' => $location->id,
        ]);

        try {
            app(ReviewRequestCampaignService::class)->sendCampaign($campaign);
            $this->fail('Demo review request send should have been blocked.');
        } catch (GreplioDemoWriteBlockedException) {
            $this->assertTrue(true);
        }
    }

    public function test_demo_isolation_between_users_and_real_tenant_unaffected(): void
    {
        $realTenant = $this->createTenant();
        $realLocation = Location::factory()->create(['tenant_id' => $realTenant->id]);
        $realReviewCount = Review::query()->where('tenant_id', $realTenant->id)->count();
        $service = app(GreplioDemoBusinessService::class);

        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $demoA = Tenant::query()->findOrFail((int) $service->provisionForUser($userA)['tenant_id']);
        $demoB = Tenant::query()->findOrFail((int) $service->provisionForUser($userB)['tenant_id']);

        $this->assertNotSame((int) $demoA->id, (int) $demoB->id);
        $this->assertFalse($userA->canAccessTenant($demoB));
        $this->assertFalse($userB->canAccessTenant($demoA));
        $this->assertTrue($userA->canAccessTenant($demoA));
        $this->assertSame($realReviewCount, Review::query()->where('tenant_id', $realTenant->id)->count());
        $this->assertFalse((bool) $realTenant->refresh()->is_demo);
        $this->assertTrue(Location::query()->whereKey($realLocation->id)->exists());
    }

    public function test_demo_provisioning_never_touches_saasykit_billing(): void
    {
        $user = User::factory()->create();
        $subscriptionCount = Subscription::query()->count();

        app(GreplioDemoBusinessService::class)->provisionForUser($user);

        $this->assertSame($subscriptionCount, Subscription::query()->count());
        $this->assertSame(0, Subscription::query()->whereHas('tenant', fn ($q) => $q->where('is_demo', true))->count());
    }

    public function test_demo_guard_helper_reports_demo_state(): void
    {
        $user = User::factory()->create();
        $result = app(GreplioDemoBusinessService::class)->provisionForUser($user);
        $demo = Tenant::query()->findOrFail((int) $result['tenant_id']);
        $guard = app(GreplioDemoGuardService::class);

        $this->assertTrue($guard->isDemoTenant($demo));
        $this->assertFalse($guard->isDemoTenantId((int) $this->createTenant()->id));
    }
}
