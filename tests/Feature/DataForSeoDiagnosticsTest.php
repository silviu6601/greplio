<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\DataForSeoReviewSyncJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\BusinessProfileSyncService;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;

class DataForSeoDiagnosticsTest extends FeatureTest
{
    /**
     * @var array<int, array{level: string, message: string, context: array<string, mixed>}>
     */
    private array $diagnosticLogRecords = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'diagnostic-login');
        config()->set('services.dataforseo.password', 'diagnostic-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        config()->set('services.dataforseo.pingback_base_url', 'https://dev.greplio.com');
        config()->set('services.dataforseo.debug', false);
        config()->set('services.dataforseo.log_channel', 'greplio_dataforseo');
        $this->diagnosticLogRecords = [];

        Http::preventStrayRequests();
    }

    public function test_diagnostics_logger_redacts_data_for_seo_credentials(): void
    {
        $context = app(DataForSeoDiagnosticsLogger::class)->sanitizeContext([
            'message' => 'diagnostic-login diagnostic-password',
        ]);

        $this->assertSame('[redacted] [redacted]', $context['message']);
    }

    public function test_diagnostics_logger_redacts_authorization_header(): void
    {
        $context = app(DataForSeoDiagnosticsLogger::class)->sanitizeContext([
            'Authorization' => 'Basic '.base64_encode('diagnostic-login:diagnostic-password'),
        ]);

        $this->assertSame('[redacted]', $context['Authorization']);
    }

    public function test_diagnostics_logger_redacts_token_query_params(): void
    {
        $context = app(DataForSeoDiagnosticsLogger::class)->sanitizeContext([
            'url' => 'https://dev.greplio.com/api/greplio/dataforseo/reviews/pingback?token=secret-token&id=$id',
        ]);

        $this->assertStringContainsString('token=%5Bredacted%5D', $context['url']);
        $this->assertStringContainsString('id=%24id', $context['url']);
        $this->assertStringNotContainsString('secret-token', $context['url']);
    }

    public function test_pingback_summary_preserves_placeholder_presence_without_secret_url(): void
    {
        $summary = app(DataForSeoDiagnosticsLogger::class)->pingbackUrlSummary(
            'https://dev.greplio.com/api/greplio/dataforseo/reviews/pingback?token=secret-token&id=$id'
        );

        $this->assertTrue($summary['configured']);
        $this->assertSame('dev.greplio.com', $summary['host']);
        $this->assertSame('/api/greplio/dataforseo/reviews/pingback', $summary['path']);
        $this->assertTrue($summary['id_placeholder_present']);
        $this->assertTrue($summary['token_redacted']);
        $this->assertArrayNotHasKey('url', $summary);
    }

    public function test_debug_location_command_prints_safe_summary_without_secrets(): void
    {
        config()->set('app.url', 'http://localhost');
        config()->set('services.dataforseo.login', 'location-login');
        config()->set('services.dataforseo.password', 'location-password');

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop Bars NYC',
            'formatted_address' => '1150 Broadway Entrance, New York, NY 10001, USA',
        ]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
            'provider_location_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        $this->artisan('greplio:debug-dataforseo-location', [
            '--tenant-id' => $tenant->id,
            '--location-id' => $location->id,
        ])
            ->expectsOutputToContain('Rooftop Bars NYC')
            ->expectsOutputToContain('2758874712241637663')
            ->expectsOutputToContain('ChIJ1YtnRfxZwokRH4n4Au99SSY')
            ->expectsOutputToContain('http://localhost')
            ->expectsOutputToContain('id_placeholder_present')
            ->doesntExpectOutputToContain('location-login')
            ->doesntExpectOutputToContain('location-password')
            ->doesntExpectOutputToContain('secret-token')
            ->assertSuccessful();
    }

    public function test_debug_task_command_is_blocked_unless_debug_or_local_testing(): void
    {
        config()->set('app.env', 'production');
        config()->set('services.dataforseo.debug', false);
        Http::fake();

        $this->artisan('greplio:debug-dataforseo-task', [
            '--type' => 'reviews',
            '--task-id' => 'task-123',
        ])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_tasks_ready_debug_reports_matched_and_unmatched_ids_safely(): void
    {
        config()->set('app.env', 'production');
        config()->set('services.dataforseo.debug', true);

        $location = Location::factory()->create();
        ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'ready-matched',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/tasks_ready' => Http::response($this->tasksReadyResponse(['ready-matched', 'ready-unmatched'])),
        ]);

        $this->artisan('greplio:debug-dataforseo-ready', [
            '--type' => 'reviews',
        ])
            ->expectsOutputToContain('ready-matched')
            ->expectsOutputToContain('ready-unmatched')
            ->doesntExpectOutputToContain('diagnostic-login')
            ->doesntExpectOutputToContain('diagnostic-password')
            ->assertSuccessful();
    }

    public function test_review_tasks_ready_command_logs_counts_fingerprints_and_unmatched_reasons(): void
    {
        config()->set('services.dataforseo.debug', true);
        $this->fakeDiagnosticLogChannel();
        Bus::fake();

        $location = Location::factory()->create();
        $foreignLocation = Location::factory()->create();
        $matchingRun = ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'ready-matched',
            'started_at' => now()->subMinutes(5),
        ]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'raw_task_id' => 'ready-completed',
            'started_at' => now()->subMinutes(5),
        ]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'ready-too-young',
            'started_at' => now(),
        ]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $foreignLocation->tenant_id,
            'location_id' => $foreignLocation->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'ready-foreign',
            'started_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/tasks_ready' => Http::response($this->tasksReadyResponse([
                'ready-matched',
                'ready-completed',
                'ready-too-young',
                'ready-foreign',
                'ready-untracked',
            ])),
        ]);

        $this->artisan('greplio:check-dataforseo-review-tasks', [
            '--tenant-id' => $location->tenant_id,
            '--location-id' => $location->id,
        ])->assertSuccessful();

        Bus::assertDispatched(DataForSeoReviewSyncJob::class, fn (DataForSeoReviewSyncJob $job): bool => $job->reviewSyncRunId === $matchingRun->id);

        $record = collect($this->diagnosticLogRecords)->firstWhere('message', 'dataforseo.reviews.tasks_ready.checked');
        $this->assertNotNull($record);

        $context = $record['context'];
        $this->assertSame(5, $context['returned_task_ids_count']);
        $this->assertSame(3, $context['local_candidate_count']);
        $this->assertSame(1, $context['local_candidate_dispatchable_count']);
        $this->assertSame(1, $context['matched_task_ids_count']);
        $this->assertSame(4, $context['unmatched_task_ids_count']);
        $this->assertSame(1, $context['unmatched_reason_counts']['local_terminal']);
        $this->assertSame(1, $context['unmatched_reason_counts']['local_too_young']);
        $this->assertSame(1, $context['unmatched_reason_counts']['out_of_scope']);
        $this->assertSame(1, $context['unmatched_reason_counts']['untracked']);
        $this->assertContains(substr(hash('sha256', 'ready-matched'), 0, 12), $context['matched_task_fingerprints']);

        $encoded = json_encode($record);
        $this->assertStringNotContainsString('ready-matched', $encoded);
        $this->assertStringNotContainsString('ready-completed', $encoded);
        $this->assertStringNotContainsString('ready-too-young', $encoded);
        $this->assertStringNotContainsString('ready-foreign', $encoded);
        $this->assertStringNotContainsString('ready-untracked', $encoded);
    }

    public function test_review_task_post_logs_safe_context_when_debug_enabled(): void
    {
        config()->set('services.dataforseo.debug', true);
        $this->fakeDiagnosticLogChannel();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse('review-debug-task')),
        ]);

        app(ReviewSyncService::class)->sync($location, app(DataForSeoReviewProvider::class), $identity);

        $taskPostRequest = collect($this->diagnosticLogRecords)->firstWhere('message', 'dataforseo.reviews.task_post.request');
        $taskPostResponse = collect($this->diagnosticLogRecords)->firstWhere('message', 'dataforseo.reviews.task_post.response');

        $this->assertNotNull($taskPostRequest);
        $this->assertNotNull($taskPostResponse);
        $this->assertSame('cid', $taskPostRequest['context']['identifier_type']);
        $this->assertTrue($taskPostRequest['context']['pingback_url']['id_placeholder_present']);
        $this->assertSame('review-debug-task', $taskPostResponse['context']['response_summary']['extracted_task_id']);
        $this->assertSame('tasks.0.id', $taskPostResponse['context']['response_summary']['extracted_task_id_source']);
        $this->assertSame([[
            'id' => 'review-debug-task',
            'status_code' => 20100,
            'status_message' => 'Task Created.',
        ]], $taskPostResponse['context']['response_summary']['tasks']);
        $this->assertStringNotContainsString('diagnostic-login', json_encode($this->diagnosticLogRecords));
        $this->assertStringNotContainsString('diagnostic-password', json_encode($this->diagnosticLogRecords));
    }

    public function test_business_profile_task_post_logs_safe_context_when_debug_enabled(): void
    {
        config()->set('services.dataforseo.debug', true);
        $this->fakeDiagnosticLogChannel();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('profile-debug-task')),
        ]);

        app(BusinessProfileSyncService::class)->sync($location, app(DataForSeoBusinessProfileProvider::class), $identity);

        $taskPostRequest = collect($this->diagnosticLogRecords)->firstWhere('message', 'dataforseo.business_profile.task_post.request');
        $taskPostResponse = collect($this->diagnosticLogRecords)->firstWhere('message', 'dataforseo.business_profile.task_post.response');

        $this->assertNotNull($taskPostRequest);
        $this->assertNotNull($taskPostResponse);
        $this->assertSame('cid', $taskPostRequest['context']['identifier_type']);
        $this->assertTrue($taskPostRequest['context']['pingback_url']['id_placeholder_present']);
        $this->assertSame('profile-debug-task', $taskPostResponse['context']['response_summary']['extracted_task_id']);
        $this->assertSame('tasks.0.id', $taskPostResponse['context']['response_summary']['extracted_task_id_source']);
        $this->assertSame([[
            'id' => 'profile-debug-task',
            'status_code' => 20100,
            'status_message' => 'Task Created.',
        ]], $taskPostResponse['context']['response_summary']['tasks']);
        $this->assertStringNotContainsString('diagnostic-login', json_encode($this->diagnosticLogRecords));
        $this->assertStringNotContainsString('diagnostic-password', json_encode($this->diagnosticLogRecords));
    }

    private function fakeDiagnosticLogChannel(): void
    {
        $logger = Mockery::mock();
        $logger->shouldReceive('debug')
            ->zeroOrMoreTimes()
            ->andReturnUsing(function (string $message, array $context = []): void {
                $this->diagnosticLogRecords[] = [
                    'level' => 'debug',
                    'message' => $message,
                    'context' => $context,
                ];
            });
        $logger->shouldReceive('warning')
            ->zeroOrMoreTimes()
            ->andReturnUsing(function (string $message, array $context = []): void {
                $this->diagnosticLogRecords[] = [
                    'level' => 'warning',
                    'message' => $message,
                    'context' => $context,
                ];
            });

        Log::shouldReceive('channel')
            ->zeroOrMoreTimes()
            ->with('greplio_dataforseo')
            ->andReturn($logger);
    }

    /**
     * @param  array<int, string>  $taskIds
     * @return array<string, mixed>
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
                            'endpoint' => '/v3/business_data/google/reviews/task_get/'.$taskId,
                        ])
                        ->all(),
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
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
                    'result' => null,
                ],
            ],
        ];
    }
}
