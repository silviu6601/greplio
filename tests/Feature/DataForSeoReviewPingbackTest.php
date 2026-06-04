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
        $this->assertTrue(data_get($syncRun->metadata, 'pingback_configured'));
        $this->assertSame('tasks.0.id', data_get($syncRun->metadata, 'extracted_task_id_source'));
        $this->assertSame(['task-pingback'], data_get($syncRun->metadata, 'task_ids'));
        $this->assertSame('greplio.example.test', data_get($syncRun->metadata, 'pingback_host'));
        $this->assertArrayNotHasKey('pingback_url', $syncRun->metadata);
        $this->assertSame(0, Review::query()->where('tenant_id', $location->tenant_id)->count());

        Http::assertSent(function (Request $request): bool {
            $pingbackUrl = (string) ($request->data()[0]['pingback_url'] ?? '');

            return $request->method() === 'POST'
                && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_post'
                && str_starts_with($pingbackUrl, 'https://greplio.example.test/api/greplio/dataforseo/reviews/pingback?token=')
                && str_contains($pingbackUrl, '&id=$id')
                && ! str_contains($pingbackUrl, '%24id')
                && ! str_contains($pingbackUrl, 'dataforseo-login')
                && ! str_contains($pingbackUrl, 'dataforseo-password');
        });
        Http::assertSentCount(1);
    }

    public function test_review_task_post_stores_tasks_zero_id_and_ignores_top_level_unrelated_id(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'https://greplio.example.test');

        [$location, $identity] = $this->locationWithIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse('task-from-tasks-zero', 'unrelated-top-level-id')),
        ]);

        $syncRun = app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);

        $this->assertSame('task-from-tasks-zero', $syncRun->raw_task_id);
        $this->assertSame('tasks.0.id', $syncRun->metadata['extracted_task_id_source']);
        $this->assertSame(['task-from-tasks-zero'], $syncRun->metadata['task_ids']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_post'
            && count($request->data()) === 1);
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

        $this->getJson('/api/greplio/dataforseo/reviews/pingback?token='.$this->token().'&id=task-pingback-ready')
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

    public function test_tasks_ready_command_dispatches_matching_running_sync_runs(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithIdentity();
        $matchingRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'ready-task-1',
            'started_at' => now()->subMinutes(5),
        ]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'raw_task_id' => 'ready-task-completed',
            'started_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/tasks_ready' => Http::response($this->tasksReadyResponse(['ready-task-1', 'ready-task-completed'])),
        ]);

        $this->artisan('greplio:check-dataforseo-review-tasks', [
            '--tenant-id' => $location->tenant_id,
            '--location-id' => $location->id,
        ])->assertSuccessful();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->reviewSyncRunId === $matchingRun->id
            && $job->locationId === $location->id
            && ($job->options['trigger'] ?? null) === 'dataforseo_tasks_ready');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/tasks_ready');
        Http::assertSentCount(1);
    }

    public function test_tasks_ready_command_filters_tenant_and_location_and_never_creates_tasks(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithIdentity();
        [$foreignLocation, $foreignIdentity] = $this->locationWithIdentity();
        $matchingRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'ready-task-own',
            'started_at' => now()->subMinutes(5),
        ]);
        $foreignRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $foreignLocation->tenant_id,
            'location_id' => $foreignLocation->id,
            'external_location_identity_id' => $foreignIdentity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'ready-task-foreign',
            'started_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/tasks_ready' => Http::response($this->tasksReadyResponse(['ready-task-own', 'ready-task-foreign'])),
        ]);

        $this->artisan('greplio:check-dataforseo-review-tasks', [
            '--tenant-id' => $location->tenant_id,
            '--location-id' => $location->id,
        ])->assertSuccessful();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->reviewSyncRunId === $matchingRun->id);
        Bus::assertNotDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->reviewSyncRunId === $foreignRun->id);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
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
            'started_at' => now(),
            'metadata' => [
                'uses_pingback' => true,
                'pingback_configured' => true,
            ],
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
        $this->assertTrue($syncRun->metadata['uses_pingback']);
        $this->assertTrue($syncRun->metadata['pingback_configured']);
        $this->assertSame(40401, $syncRun->metadata['last_dataforseo_status_code']);
        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->reviewSyncRunId === $syncRun->id);
    }

    public function test_persistent_task_get_40401_after_retry_window_fails_safely(): void
    {
        Bus::fake();

        [$location, $identity] = $this->locationWithIdentity();
        $syncRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'task-missing-after-wait',
            'started_at' => now()->subMinutes(31),
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-missing-after-wait' => Http::response([
                'status_code' => 40401,
                'status_message' => 'Task not found.',
            ]),
        ]);

        (new DataForSeoReviewSyncJob($location->id, $identity->id, [], $syncRun->id))
            ->handle(app(ReviewSyncService::class), app(DataForSeoReviewProvider::class));

        $syncRun->refresh();

        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
        $this->assertSame('DataForSEO could not find the review task after waiting. Check the Google Place ID/CID or try again later.', $syncRun->error_message);
        Bus::assertNothingDispatched();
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

    private function taskPostResponse(string $taskId, ?string $topLevelId = null): array
    {
        return array_filter([
            'id' => $topLevelId,
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => $taskId,
                    'status_code' => 20100,
                    'status_message' => 'Task Created.',
                ],
            ],
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<int, string>  $taskIds
     */
    private function tasksReadyResponse(array $taskIds): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => 'tasks-ready',
                    'status_code' => 20000,
                    'result' => collect($taskIds)
                        ->map(fn (string $taskId): array => [
                            'id' => $taskId,
                            'se' => 'google',
                            'endpoint' => '/v3/business_data/google/reviews/task_get/'.$taskId,
                        ])
                        ->all(),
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
