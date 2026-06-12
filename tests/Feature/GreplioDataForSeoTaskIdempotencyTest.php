<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\BusinessProfileSyncService;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GreplioDataForSeoTaskIdempotencyTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.reply_draft_provider', 'rule_based');
        config()->set('services.greplio.ai_reply_drafts_enabled', false);
        Http::preventStrayRequests();
    }

    public function test_same_review_task_processes_once_when_duplicate_jobs_arrive(): void
    {
        [$location, $identity] = $this->googleLocation();
        $syncRun = $this->reviewSyncRun($location, $identity, ReviewSyncStatus::RUNNING, 'task-review-race');
        $provider = $this->reviewProvider();
        $service = $this->createMock(ReviewSyncService::class);
        $service->expects($this->once())
            ->method('sync')
            ->willReturnCallback(function () use ($syncRun): ReviewSyncRun {
                $syncRun->update(['status' => ReviewSyncStatus::COMPLETED, 'finished_at' => now()]);

                return $syncRun->refresh();
            });

        $this->reviewJob($location, $identity, $syncRun)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));
        $this->reviewJob($location, $identity, $syncRun)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_same_business_profile_task_processes_once_when_duplicate_jobs_arrive(): void
    {
        [$location, $identity] = $this->googleLocation();
        $syncRun = $this->businessProfileSyncRun($location, $identity, ReviewSyncStatus::RUNNING, 'task-profile-race');
        $provider = $this->businessProfileProvider();
        $service = $this->createMock(BusinessProfileSyncService::class);
        $service->expects($this->once())
            ->method('sync')
            ->willReturnCallback(function () use ($syncRun): BusinessProfileSyncRun {
                $syncRun->update(['status' => ReviewSyncStatus::COMPLETED, 'finished_at' => now()]);

                return $syncRun->refresh();
            });

        $this->businessProfileJob($location, $identity, $syncRun)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));
        $this->businessProfileJob($location, $identity, $syncRun)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_completed_and_failed_review_sync_runs_are_skipped_without_force(): void
    {
        [$location, $identity] = $this->googleLocation();
        $provider = $this->reviewProvider();
        $service = $this->createMock(ReviewSyncService::class);
        $service->expects($this->never())->method('sync');

        $completed = $this->reviewSyncRun($location, $identity, ReviewSyncStatus::COMPLETED, 'task-review-complete');
        $failed = $this->reviewSyncRun($location, $identity, ReviewSyncStatus::FAILED, 'task-review-failed');

        $this->reviewJob($location, $identity, $completed)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));
        $this->reviewJob($location, $identity, $failed)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));

        Http::assertNothingSent();
    }

    public function test_completed_and_failed_business_profile_sync_runs_are_skipped_without_force(): void
    {
        [$location, $identity] = $this->googleLocation();
        $provider = $this->businessProfileProvider();
        $service = $this->createMock(BusinessProfileSyncService::class);
        $service->expects($this->never())->method('sync');

        $completed = $this->businessProfileSyncRun($location, $identity, ReviewSyncStatus::COMPLETED, 'task-profile-complete');
        $failed = $this->businessProfileSyncRun($location, $identity, ReviewSyncStatus::FAILED, 'task-profile-failed');

        $this->businessProfileJob($location, $identity, $completed)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));
        $this->businessProfileJob($location, $identity, $failed)->handle($service, $provider, app(DataForSeoDiagnosticsLogger::class));

        Http::assertNothingSent();
    }

    public function test_lock_contention_skips_review_task_without_failing(): void
    {
        [$location, $identity] = $this->googleLocation();
        $syncRun = $this->reviewSyncRun($location, $identity, ReviewSyncStatus::RUNNING, 'task-review-locked');
        $lock = Cache::lock('greplio:dataforseo:reviews:task:'.hash('sha256', 'task-review-locked'), 300);
        $this->assertTrue($lock->get());
        $service = $this->createMock(ReviewSyncService::class);
        $service->expects($this->never())->method('sync');

        try {
            $this->reviewJob($location, $identity, $syncRun)->handle($service, $this->reviewProvider(), app(DataForSeoDiagnosticsLogger::class));
        } finally {
            $lock->release();
        }

        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_automatic_reply_draft_generation_reuses_existing_draft_for_same_review(): void
    {
        [$location] = $this->googleLocation();
        $review = Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'rating' => 5,
            'review_text' => 'Great service and helpful staff.',
        ]);

        app(ReviewReplyDraftService::class)->createDraftForReview($review);
        app(ReviewReplyDraftService::class)->createDraftForReview($review->refresh());

        $this->assertSame(1, ReviewReplyDraft::query()->where('review_id', $review->id)->count());
        $this->assertSame(1, ReviewReplyDraftEvent::query()
            ->where('review_id', $review->id)
            ->where('event_type', ReviewReplyDraftEventType::DRAFT_CREATED)
            ->count());
        $this->assertSame(0, ReviewReplyDraftEvent::query()
            ->where('review_id', $review->id)
            ->where('event_type', ReviewReplyDraftEventType::DRAFT_REGENERATED)
            ->count());
        Http::assertNothingSent();
    }

    /**
     * @return array{0: Location, 1: ExternalLocationIdentity}
     */
    private function googleLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJIdempotency'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJIdempotency'.$location->id,
            'place_id' => 'ChIJIdempotency'.$location->id,
            'cid' => '44444444444444444'.$location->id,
        ]);

        return [$location, $identity];
    }

    private function reviewSyncRun(Location $location, ExternalLocationIdentity $identity, string $status, string $taskId): ReviewSyncRun
    {
        return ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => $status,
            'raw_task_id' => $taskId,
        ]);
    }

    private function businessProfileSyncRun(Location $location, ExternalLocationIdentity $identity, string $status, string $taskId): BusinessProfileSyncRun
    {
        return BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => $status,
            'raw_task_id' => $taskId,
        ]);
    }

    private function reviewJob(Location $location, ExternalLocationIdentity $identity, ReviewSyncRun $syncRun): DataForSeoReviewSyncJob
    {
        return new DataForSeoReviewSyncJob($location->id, $identity->id, ['trigger' => 'test'], $syncRun->id);
    }

    private function businessProfileJob(Location $location, ExternalLocationIdentity $identity, BusinessProfileSyncRun $syncRun): DataForSeoBusinessProfileSyncJob
    {
        return new DataForSeoBusinessProfileSyncJob($location->id, $identity->id, ['trigger' => 'test'], $syncRun->id);
    }

    private function reviewProvider(): DataForSeoReviewProvider
    {
        $provider = $this->createMock(DataForSeoReviewProvider::class);
        $provider->method('providerSlug')->willReturn('dataforseo');

        return $provider;
    }

    private function businessProfileProvider(): DataForSeoBusinessProfileProvider
    {
        $provider = $this->createMock(DataForSeoBusinessProfileProvider::class);
        $provider->method('providerSlug')->willReturn('dataforseo');

        return $provider;
    }
}
