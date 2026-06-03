<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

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

    private function fakeReadyTaskResponse(string $taskId): void
    {
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/'.$taskId => Http::response($this->taskGetResponse($taskId)),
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

    private function taskGetResponse(string $taskId): array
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
                                    'review_id' => 'review-queued-123',
                                    'review_url' => 'https://example.test/reviews/review-queued-123',
                                    'profile_name' => 'Casey Rivera',
                                    'rating' => [
                                        'value' => 5,
                                        'max' => 5,
                                    ],
                                    'review_text' => 'Queued sync worked.',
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
}
