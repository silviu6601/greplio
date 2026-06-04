<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\DataForSeoReviewPingbackUrlService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class DataForSeoReviewPingbackTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('services.dataforseo.pingback_base_url', null);

        Http::preventStrayRequests();
    }

    public function test_task_post_includes_pingback_url_when_configured_and_does_not_call_task_get_immediately(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'https://greplio.example.test');

        [$location, $identity] = $this->locationWithIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse('task-pingback')),
        ]);

        $syncRun = app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);

        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->status);
        $this->assertSame('task-pingback', $syncRun->raw_task_id);
        $this->assertTrue(data_get($syncRun->metadata, 'uses_pingback'));
        $this->assertSame(0, Review::query()->where('tenant_id', $location->tenant_id)->count());

        Http::assertSent(function (Request $request): bool {
            $pingbackUrl = (string) ($request->data()[0]['pingback_url'] ?? '');

            return $request->method() === 'POST'
                && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_post'
                && str_starts_with($pingbackUrl, 'https://greplio.example.test/api/greplio/dataforseo/reviews/pingback?token=')
                && str_contains($pingbackUrl, '&task_id=$id')
                && ! str_contains($pingbackUrl, 'dataforseo-login')
                && ! str_contains($pingbackUrl, 'dataforseo-password');
        });
        Http::assertSentCount(1);
    }

    public function test_pingback_endpoint_finds_sync_run_by_task_id_and_dispatches_job(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithIdentity();
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-pingback-ready',
        ]);

        $this->getJson('/api/greplio/dataforseo/reviews/pingback?token='.$this->token().'&task_id=task-pingback-ready')
            ->assertOk()
            ->assertJsonPath('message', 'Pingback accepted.');

        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->reviewSyncRunId === $syncRun->id
            && ($job->options['trigger'] ?? null) === 'dataforseo_pingback');

        Http::assertNothingSent();
    }

    public function test_invalid_pingback_token_is_rejected_without_leaking_credentials(): void
    {
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');

        $this->getJson('/api/greplio/dataforseo/reviews/pingback?token=invalid-token&task_id=task-123')
            ->assertForbidden()
            ->assertDontSee('secret-login')
            ->assertDontSee('secret-password');

        Http::assertNothingSent();
    }

    public function test_pingback_endpoint_returns_safely_for_unknown_task(): void
    {
        Bus::fake();

        $this->getJson('/api/greplio/dataforseo/reviews/pingback?token='.$this->token().'&task_id=unknown-task')
            ->assertStatus(202)
            ->assertJsonPath('message', 'Pingback accepted.');

        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_fallback_polling_still_works_when_pingback_base_url_is_missing(): void
    {
        [$location, $identity] = $this->locationWithIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse('task-fallback')),
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-fallback' => Http::response($this->taskGetResponse('task-fallback')),
        ]);

        $syncRun = app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertSame(1, Review::query()->where('tenant_id', $location->tenant_id)->count());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-fallback');
    }

    public function test_localhost_pingback_base_url_is_ignored_for_fallback_polling(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'http://localhost:8000');

        [$location, $identity] = $this->locationWithIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse('task-localhost-fallback')),
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-localhost-fallback' => Http::response($this->taskGetResponse('task-localhost-fallback')),
        ]);

        $syncRun = app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            return ! array_key_exists('pingback_url', $request->data()[0]);
        });
    }

    public function test_task_get_after_pingback_creates_reviews(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithIdentity();
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-after-pingback',
            'metadata' => [
                'uses_pingback' => true,
            ],
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-after-pingback' => Http::response($this->taskGetResponse('task-after-pingback')),
        ]);

        (new DataForSeoReviewSyncJob($location->id, $identity->id, [
            'trigger' => 'dataforseo_pingback',
        ], $syncRun->id))->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $syncRun->refresh();

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertSame(1, Review::query()->where('tenant_id', $location->tenant_id)->count());

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_task_get_not_ready_after_pingback_retries_safely(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithIdentity();
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-not-ready-after-pingback',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-not-ready-after-pingback' => Http::response([
                'status_code' => 40401,
                'status_message' => 'Task not found or not ready.',
            ]),
        ]);

        (new DataForSeoReviewSyncJob($location->id, $identity->id, [], $syncRun->id))
            ->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->refresh()->status);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->reviewSyncRunId === $syncRun->id);
    }

    /**
     * @return array{0: Location, 1: ExternalLocationIdentity}
     */
    private function locationWithIdentity(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJa147K9HX3IAR-lwiGIQv9i4',
            'cid' => null,
        ]);

        return [$location, $identity];
    }

    private function token(): string
    {
        return app(DataForSeoReviewPingbackUrlService::class)->token();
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
                                    'review_id' => 'review-pingback-123',
                                    'profile_name' => 'Jordan Lee',
                                    'rating' => [
                                        'value' => 5,
                                        'max' => 5,
                                    ],
                                    'review_text' => 'Pingback sync worked.',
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
