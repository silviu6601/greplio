<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewReportabilityService;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;

class DataForSeoReviewSyncJobTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');

        Http::preventStrayRequests();
    }

    public function test_task_is_created_and_stored(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);
        $this->fakeTaskCreatedAndNotReadyResponses('task-created');

        $this->job($location, $identity)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $syncRun = ReviewSyncRun::query()->where('tenant_id', $tenant->id)->first();

        $this->assertNotNull($syncRun);
        $this->assertSame('dataforseo', $syncRun->provider_slug);
        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->status);
        $this->assertSame('task-created', $syncRun->raw_task_id);
        $this->assertSame(0, Review::query()->where('tenant_id', $tenant->id)->count());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_post');
    }

    public function test_not_ready_task_retries_without_creating_reviews(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);
        $this->fakeTaskCreatedAndNotReadyResponses('task-not-ready');

        $this->job($location, $identity)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $syncRun = ReviewSyncRun::query()->where('tenant_id', $tenant->id)->first();

        $this->assertSame(0, Review::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->status);

        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->reviewSyncRunId === $syncRun->id);
    }

    public function test_ready_task_syncs_reviews(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-ready',
        ]);
        $this->fakeReadyTaskResponse('task-ready');

        $this->job($location, $identity, [], $syncRun)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $syncRun->refresh();
        $review = Review::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->first();

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertSame(1, $syncRun->reviews_found);
        $this->assertSame(1, $syncRun->new_reviews_count);
        $this->assertNotNull($review);
        $this->assertSame('dataforseo', $review->provider_slug);
        $this->assertSame('review-queued-123', $review->external_review_id);

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_ready_task_auto_analyzes_new_one_star_review_reportability(): void
    {
        Bus::fake();

        [$tenant, $location, $identity, $syncRun] = $this->readySyncContext('task-one-star');
        $this->fakeReadyTaskResponse('task-one-star', rating: 1, text: 'Wrong business and unrelated politics.', reviewId: 'review-one-star');

        $this->job($location, $identity, [], $syncRun)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $review = Review::query()->where('tenant_id', $tenant->id)->where('external_review_id', 'review-one-star')->firstOrFail();

        $this->assertSame(1, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_ready_task_auto_analyzes_new_two_star_review_reportability(): void
    {
        Bus::fake();

        [$tenant, $location, $identity, $syncRun] = $this->readySyncContext('task-two-star');
        $this->fakeReadyTaskResponse('task-two-star', rating: 2, text: 'I worked there and this is a former employee dispute.', reviewId: 'review-two-star');

        $this->job($location, $identity, [], $syncRun)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $review = Review::query()->where('tenant_id', $tenant->id)->where('external_review_id', 'review-two-star')->firstOrFail();

        $this->assertSame(1, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_ready_task_does_not_auto_analyze_new_three_star_review_by_default(): void
    {
        Bus::fake();

        [$tenant, $location, $identity, $syncRun] = $this->readySyncContext('task-three-star');
        $this->fakeReadyTaskResponse('task-three-star', rating: 3, text: 'Slow service and long wait.', reviewId: 'review-three-star');

        $this->job($location, $identity, [], $syncRun)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $review = Review::query()->where('tenant_id', $tenant->id)->where('external_review_id', 'review-three-star')->firstOrFail();

        $this->assertSame(0, ReviewReportabilityAnalysis::query()->where('review_id', $review->id)->count());
    }

    public function test_reportability_auto_analysis_failure_does_not_fail_sync(): void
    {
        Bus::fake();

        $service = Mockery::mock(ReviewReportabilityService::class);
        $service->shouldReceive('shouldAutoAnalyzeSyncedReview')->andReturn(true);
        $service->shouldReceive('analyzeReview')->andThrow(new RuntimeException('safe failure'));
        $this->app->instance(ReviewReportabilityService::class, $service);

        [$tenant, $location, $identity, $syncRun] = $this->readySyncContext('task-reportability-fails');
        $this->fakeReadyTaskResponse('task-reportability-fails', rating: 1, text: 'Wrong business.', reviewId: 'review-reportability-fails');

        $this->job($location, $identity, [], $syncRun)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $syncRun->refresh();

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertSame(1, Review::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_failed_provider_response_records_safe_error_metadata(): void
    {
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response([
                'status_code' => 40000,
                'status_message' => 'Invalid credentials for secret-login and secret-password.',
            ]),
        ]);

        try {
            $this->job($location, $identity)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));
            $this->fail('Expected DataForSeoException was not thrown.');
        } catch (DataForSeoException $exception) {
            $this->assertStringNotContainsString('secret-login', $exception->getMessage());
            $this->assertStringNotContainsString('secret-password', $exception->getMessage());
        }

        $syncRun = ReviewSyncRun::query()->where('tenant_id', $tenant->id)->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
        $this->assertStringNotContainsString('secret-login', $syncRun->error_message);
        $this->assertStringNotContainsString('secret-password', $syncRun->error_message);
    }

    public function test_no_cross_tenant_review_writes(): void
    {
        Bus::fake();

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);
        $identityA = ExternalLocationIdentity::factory()->create([
            'location_id' => $locationA->id,
            'place_id' => 'place-123',
        ]);
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'external_location_identity_id' => $identityA->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-ready',
        ]);
        $this->fakeReadyTaskResponse('task-ready');

        $this->job($locationA, $identityA, [], $syncRun)->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $this->assertSame(1, Review::query()->where('tenant_id', $tenantA->id)->where('location_id', $locationA->id)->count());
        $this->assertSame(0, Review::query()->where('tenant_id', $tenantB->id)->where('location_id', $locationB->id)->count());
    }

    private function job(Location $location, ExternalLocationIdentity $identity, array $options = [], ?ReviewSyncRun $syncRun = null): DataForSeoReviewSyncJob
    {
        return new DataForSeoReviewSyncJob(
            $location->id,
            $identity->id,
            $options,
            $syncRun?->id,
        );
    }

    private function fakeTaskCreatedAndNotReadyResponses(string $taskId): void
    {
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse($taskId)),
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/'.$taskId => Http::response([
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'tasks' => [
                    [
                        'id' => $taskId,
                        'status_code' => 20100,
                        'status_message' => 'Task Created.',
                    ],
                ],
            ]),
        ]);
    }

    private function fakeReadyTaskResponse(string $taskId, int $rating = 5, string $text = 'Queued sync worked.', string $reviewId = 'review-queued-123'): void
    {
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/'.$taskId => Http::response($this->taskGetResponse($taskId, $rating, $text, $reviewId)),
        ]);
    }

    private function taskPostResponse(string $taskId): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => $taskId,
                    'status_code' => 20100,
                    'status_message' => 'Task Created.',
                ],
            ],
        ];
    }

    private function taskGetResponse(string $taskId, int $rating = 5, string $text = 'Queued sync worked.', string $reviewId = 'review-queued-123'): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => $taskId,
                    'status_code' => 20000,
                    'result' => [
                        [
                            'items' => [
                                [
                                    'review_id' => $reviewId,
                                    'review_url' => 'https://example.test/reviews/'.$reviewId,
                                    'profile_name' => 'Casey Rivera',
                                    'rating' => [
                                        'value' => $rating,
                                        'max' => 5,
                                    ],
                                    'review_text' => $text,
                                    'original_language' => 'en',
                                    'timestamp' => '2026-06-01 10:00:00 +00:00',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{0: Tenant, 1: Location, 2: ExternalLocationIdentity, 3: ReviewSyncRun}
     */
    private function readySyncContext(string $taskId): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => $taskId,
        ]);

        return [$tenant, $location, $identity, $syncRun];
    }
}
