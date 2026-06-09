<?php

namespace Tests\Feature;

use App\Constants\ReputationTaskType;
use App\Constants\ReviewSyncStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Jobs\Greplio\DataForSeoBusinessProfileSyncJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ProviderRawPayload;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\BusinessProfileSyncService;
use App\Services\Greplio\DataForSeoBusinessProfilePingbackUrlService;
use App\Services\Greplio\LocationScorecardService;
use App\Services\Greplio\ReputationReportService;
use App\Services\Greplio\ReputationTaskService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class DataForSeoBusinessProfileSyncTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');

        Http::preventStrayRequests();
    }

    public function test_profile_snapshot_is_tenant_and_location_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $snapshot = BusinessProfileSnapshot::factory()->create([
            'location_id' => $locationA->id,
        ]);

        $this->assertSame($tenantA->id, $snapshot->tenant_id);
        $this->assertSame($locationA->id, $snapshot->location_id);
        $this->assertSame(1, BusinessProfileSnapshot::query()->where('tenant_id', $tenantA->id)->where('location_id', $locationA->id)->count());
        $this->assertSame(0, BusinessProfileSnapshot::query()->where('tenant_id', $tenantB->id)->where('location_id', $locationB->id)->count());
    }

    public function test_provider_normalizes_data_for_seo_response(): void
    {
        $profile = $this->provider()->normalizeProfile($this->profileItem([
            'rating' => [
                'value' => '4.6',
                'votes_count' => '128',
                'distribution' => [
                    '5' => 90,
                    '4' => 20,
                ],
            ],
        ]));

        $this->assertSame('dataforseo', $profile['provider_slug']);
        $this->assertSame('Greplio Coffee Downtown', $profile['business_name']);
        $this->assertSame(4.6, $profile['rating']);
        $this->assertSame(128, $profile['review_count']);
        $this->assertSame(['5' => 90, '4' => 20], $profile['rating_distribution']);
        $this->assertSame('Coffee shop', $profile['primary_category']);
        $this->assertSame(['Cafe', 'Breakfast restaurant'], $profile['additional_categories']);
        $this->assertSame('100 Main St, Austin, TX', $profile['address']);
        $this->assertSame('+1 512-555-0100', $profile['phone']);
        $this->assertSame('https://www.greplio.example/downtown', $profile['website']);
        $this->assertSame('greplio.example', $profile['domain']);
        $this->assertSame(['monday' => '8:00-17:00'], $profile['work_hours']);
        $this->assertSame('Independent coffee and breakfast.', $profile['description']);
        $this->assertSame('https://images.example/main.jpg', $profile['main_image_url']);
        $this->assertSame(24, $profile['total_photos']);
        $this->assertTrue($profile['is_claimed']);
        $this->assertSame(30.2672, $profile['latitude']);
        $this->assertSame(-97.7431, $profile['longitude']);
        $this->assertSame('Greplio Coffee Downtown', $profile['raw_payload']['title']);
        $this->assertNotNull($profile['synced_at']);
    }

    public function test_sync_job_creates_snapshot_for_own_tenant_location(): void
    {
        Bus::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('profile-task-1')),
        ]);

        (new DataForSeoBusinessProfileSyncJob($location->id, $identity->id))
            ->handle(app(BusinessProfileSyncService::class), app(DataForSeoBusinessProfileProvider::class));

        $syncRun = BusinessProfileSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->status);
        $this->assertSame('profile-task-1', $syncRun->raw_task_id);
        $this->assertSame('cid', $syncRun->metadata['identifier_type']);
        $this->assertTrue($syncRun->metadata['has_cid']);
        $this->assertTrue($syncRun->metadata['has_place_id']);
        $this->assertFalse($syncRun->metadata['pingback_configured']);
        $this->assertSame('tasks.0.id', $syncRun->metadata['extracted_task_id_source']);
        $this->assertSame(['profile-task-1'], $syncRun->metadata['task_ids']);
        $this->assertSame(0, BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count());

        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->businessProfileSyncRunId === $syncRun->id);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post'
            && ($request->data()[0]['keyword'] ?? null) === 'cid:2758874712241637663'
            && ! array_key_exists('cid', $request->data()[0])
            && ! array_key_exists('place_id', $request->data()[0]));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'GET');
    }

    public function test_business_profile_payload_for_rooftop_fixture_uses_cid_keyword_and_location_coordinate(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'https://dev.greplio.com');

        [$location, $identity] = $this->rooftopFixtureLocationWithIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('rooftop-profile-task')),
        ]);

        $syncRun = app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        $this->assertSame('rooftop-profile-task', $syncRun->raw_task_id);
        $this->assertSame('location_coordinate', $syncRun->metadata['location_parameter_type']);
        $this->assertTrue($syncRun->metadata['location_coordinate_present']);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data()[0];

            return $request->method() === 'POST'
                && ($payload['keyword'] ?? null) === 'cid:2758874712241637663'
                && ($payload['location_coordinate'] ?? null) === '40.7442419,-73.9886085,200'
                && ! array_key_exists('location_name', $payload)
                && str_contains((string) $payload['pingback_url'], 'id=$id');
        });
    }

    public function test_business_profile_payload_falls_back_to_place_id_keyword_when_cid_missing(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'https://dev.greplio.com');

        [$location, $identity] = $this->rooftopFixtureLocationWithIdentity([
            'cid' => null,
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('rooftop-profile-place-task')),
        ]);

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        Http::assertSent(function (Request $request): bool {
            $payload = $request->data()[0];

            return ($payload['keyword'] ?? null) === 'place_id:ChIJ1YtnRfxZwokRH4n4Au99SSY'
                && ! array_key_exists('cid', $payload)
                && ! array_key_exists('place_id', $payload)
                && ($payload['location_coordinate'] ?? null) === '40.7442419,-73.9886085,200';
        });
    }

    public function test_business_profile_task_post_40501_fails_immediately_without_task_get_polling(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'https://dev.greplio.com');

        [$location, $identity] = $this->rooftopFixtureLocationWithIdentity();

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('invalid-profile-location-task', null, 40501, "Invalid Field: 'location_name'.")),
        ]);

        try {
            app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);
            $this->fail('Expected task rejection exception.');
        } catch (DataForSeoException $exception) {
            $this->assertSame('DataForSEO rejected the task: Invalid location parameter.', $exception->getMessage());
        }

        $syncRun = BusinessProfileSyncRun::query()->where('location_id', $location->id)->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
        $this->assertNull($syncRun->raw_task_id);
        $this->assertSame('DataForSEO rejected the task: Invalid location parameter.', $syncRun->error_message);

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'GET');
    }

    public function test_existing_raw_task_id_profile_job_calls_task_get_only_and_creates_snapshot(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);
        $syncRun = BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'profile-ready-task',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_get/profile-ready-task' => Http::response($this->taskGetResponse('profile-ready-task')),
        ]);

        (new DataForSeoBusinessProfileSyncJob($location->id, $identity->id, [], $syncRun->id))
            ->handle(app(BusinessProfileSyncService::class), app(DataForSeoBusinessProfileProvider::class));

        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->first();
        $syncRun = BusinessProfileSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->first();

        $this->assertNotNull($snapshot);
        $this->assertSame('dataforseo', $snapshot->provider_slug);
        $this->assertSame('Greplio Coffee Downtown', $snapshot->business_name);
        $this->assertSame(4.7, $snapshot->rating);
        $this->assertSame(321, $snapshot->review_count);
        $this->assertSame($identity->id, $snapshot->external_location_identity_id);
        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->refresh()->status);
        $this->assertSame('profile-ready-task', $syncRun->raw_task_id);
        $this->assertSame($snapshot->id, $syncRun->business_profile_snapshot_id);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_get/profile-ready-task');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_business_profile_sync_stores_sanitized_task_get_and_result_payloads(): void
    {
        config()->set('services.greplio.store_provider_raw_payloads', true);

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '1234567890123456789',
            'place_id' => 'place-fixture-1',
        ]);
        $syncRun = BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'business-profile-task-fixture',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_get/business-profile-task-fixture' => Http::response($this->businessProfileFixture()),
        ]);

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity, [
            'business_profile_sync_run_id' => $syncRun->id,
            'task_id' => 'business-profile-task-fixture',
        ]);

        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->firstOrFail();

        $this->assertSame('Greplio Coffee Downtown', $snapshot->business_name);
        $this->assertSame(4.7, $snapshot->rating);
        $this->assertSame(321, $snapshot->review_count);
        $this->assertSame(['Cafe'], $snapshot->additional_categories);
        $this->assertSame('100 Main St, Austin, TX', $snapshot->address);
        $this->assertSame('+1 512-555-0100', $snapshot->phone);
        $this->assertSame('https://www.greplio.example/downtown?token=website-secret', $snapshot->website);
        $this->assertSame('greplio.example', $snapshot->domain);
        $this->assertSame(['monday' => '8:00-17:00', 'tuesday' => '8:00-17:00'], $snapshot->work_hours);
        $this->assertSame(24, $snapshot->total_photos);
        $this->assertTrue($snapshot->is_claimed);
        $this->assertSame(30.2672, $snapshot->latitude);
        $this->assertSame(-97.7431, $snapshot->longitude);

        $taskPayload = ProviderRawPayload::query()
            ->where('tenant_id', $tenant->id)
            ->where('payload_type', 'business_profile_task_get_response')
            ->firstOrFail();
        $resultPayload = ProviderRawPayload::query()
            ->where('tenant_id', $tenant->id)
            ->where('payload_type', 'business_profile_result')
            ->firstOrFail();

        $this->assertSame('BusinessProfileSyncRun', $taskPayload->source_type);
        $this->assertSame($syncRun->id, $taskPayload->source_id);
        $this->assertSame('business-profile-task-fixture', $taskPayload->external_task_id);
        $this->assertSame('BusinessProfileSnapshot', $resultPayload->source_type);
        $this->assertSame($snapshot->id, $resultPayload->source_id);
        $this->assertSame('Greplio Coffee Downtown', $resultPayload->external_object_id);
        $this->assertFalse(Arr::has($taskPayload->payload_json, 'Authorization'));
        $this->assertFalse(Arr::has($taskPayload->payload_json, 'cookies'));
        $this->assertFalse(Arr::has($taskPayload->payload_json, 'tasks.0.data.access_token'));
        $this->assertFalse(Arr::has($resultPayload->payload_json, 'refresh_token'));
        $this->assertFalse(Arr::has($resultPayload->payload_json, 'csrf'));
        $this->assertSame('https://www.greplio.example/downtown?token=[redacted]', $resultPayload->payload_json['url']);
        $this->assertSame('Greplio Coffee Downtown', $resultPayload->payload_json['title']);
        $this->assertSame(4.7, $resultPayload->payload_json['rating']['value']);
    }

    public function test_task_post_includes_business_profile_pingback_url_and_does_not_call_task_get_immediately(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'https://greplio.example.test');
        Bus::fake();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('profile-pingback-task')),
        ]);

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        $syncRun = BusinessProfileSyncRun::query()->where('location_id', $location->id)->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->status);
        $this->assertSame('profile-pingback-task', $syncRun->raw_task_id);
        $this->assertTrue($syncRun->metadata['pingback_configured']);
        $this->assertTrue($syncRun->metadata['uses_pingback']);
        $this->assertSame('tasks.0.id', $syncRun->metadata['extracted_task_id_source']);
        $this->assertSame(['profile-pingback-task'], $syncRun->metadata['task_ids']);
        $this->assertSame('/api/greplio/dataforseo/business-profiles/pingback', $syncRun->metadata['endpoint']);
        $this->assertSame('greplio.example.test', $syncRun->metadata['pingback_host']);

        Http::assertSent(function (Request $request): bool {
            $pingbackUrl = (string) ($request->data()[0]['pingback_url'] ?? '');

            return $request->method() === 'POST'
                && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post'
                && str_starts_with($pingbackUrl, 'https://greplio.example.test/api/greplio/dataforseo/business-profiles/pingback?token=')
                && str_contains($pingbackUrl, '&id=$id')
                && ! str_contains($pingbackUrl, '%24id')
                && ! str_contains($pingbackUrl, 'dataforseo-login')
                && ! str_contains($pingbackUrl, 'dataforseo-password');
        });
        Http::assertSentCount(1);
    }

    public function test_business_profile_task_post_stores_tasks_zero_id_and_ignores_top_level_unrelated_id(): void
    {
        config()->set('services.dataforseo.pingback_base_url', 'https://greplio.example.test');

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('profile-task-from-tasks-zero', 'profile-unrelated-top-level-id')),
        ]);

        $syncRun = app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        $this->assertSame('profile-task-from-tasks-zero', $syncRun->raw_task_id);
        $this->assertSame('tasks.0.id', $syncRun->metadata['extracted_task_id_source']);
        $this->assertSame(['profile-task-from-tasks-zero'], $syncRun->metadata['task_ids']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post'
            && count($request->data()) === 1);
    }

    public function test_foreign_tenant_location_identity_is_rejected(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);
        $identityB = ExternalLocationIdentity::factory()->create([
            'location_id' => $locationB->id,
            'cid' => '2758874712241637663',
        ]);
        Http::fake();

        $this->expectException(ModelNotFoundException::class);

        (new DataForSeoBusinessProfileSyncJob($locationA->id, $identityB->id))
            ->handle(app(BusinessProfileSyncService::class), app(DataForSeoBusinessProfileProvider::class));
    }

    public function test_credentials_are_not_leaked_in_errors(): void
    {
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response([
                'status_code' => 40000,
                'status_message' => 'Invalid credentials for secret-login and secret-password.',
            ]),
        ]);

        try {
            app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);
            $this->fail('Expected DataForSeoException was not thrown.');
        } catch (DataForSeoException $exception) {
            $this->assertStringNotContainsString('secret-login', $exception->getMessage());
            $this->assertStringNotContainsString('secret-password', $exception->getMessage());
        }

        $syncRun = BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->refresh()->status);
        $this->assertStringNotContainsString('secret-login', $syncRun->error_message);
        $this->assertStringNotContainsString('secret-password', $syncRun->error_message);
        $this->assertStringContainsString('[redacted]', $syncRun->error_message);
    }

    public function test_scorecard_prefers_profile_snapshot_rating_and_review_count_when_available(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 1,
        ]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'rating' => 4.8,
            'review_count' => 456,
            'total_photos' => 18,
            'synced_at' => now(),
        ]);

        $scorecard = app(LocationScorecardService::class)->scorecardForLocation($location);

        $this->assertSame(4.8, $scorecard['metrics']['average_rating']);
        $this->assertSame(456, $scorecard['metrics']['review_volume']);
        $this->assertSame(4.8, $scorecard['metrics']['current_public_rating']);
        $this->assertSame(456, $scorecard['metrics']['public_review_count']);
        $this->assertSame(18, $scorecard['metrics']['total_photos']);
    }

    public function test_hq_report_includes_profile_snapshot_metrics(): void
    {
        $tenant = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Downtown',
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Northside',
        ]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $locationA->id,
            'rating' => 4.5,
            'review_count' => 100,
            'total_photos' => 3,
            'website' => null,
            'phone' => '+1 512-555-0100',
            'work_hours' => ['monday' => '8:00-17:00'],
            'synced_at' => now(),
        ]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $locationB->id,
            'rating' => 5.0,
            'review_count' => 50,
            'total_photos' => 12,
            'website' => 'https://northside.example',
            'phone' => null,
            'work_hours' => null,
            'synced_at' => now()->subDays(20),
        ]);

        $report = app(ReputationReportService::class)->generateWeeklyReport($tenant, Carbon::parse('2026-05-04'));

        $this->assertSame(4.67, $report->metrics['current_public_rating']);
        $this->assertSame(150, $report->metrics['public_review_count']);
        $this->assertSame(15, $report->metrics['total_photos']);
        $this->assertSame(1, $report->metrics['profile_completeness_signals']['missing_website']);
        $this->assertSame(1, $report->metrics['profile_completeness_signals']['missing_phone']);
        $this->assertSame(1, $report->metrics['profile_completeness_signals']['missing_hours']);
        $this->assertSame(1, $report->metrics['profile_completeness_signals']['low_photo_count']);
        $this->assertSame(1, $report->metrics['profile_completeness_signals']['stale_snapshot']);
        $this->assertStringContainsString('150 public reviews', $report->summary_text);
    }

    public function test_recommended_profile_tasks_are_generated_from_missing_weak_profile_data(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'website' => null,
            'phone' => null,
            'work_hours' => null,
            'total_photos' => 2,
            'synced_at' => now()->subDays(30),
        ]);

        $tasks = app(ReputationTaskService::class)->createRecommendedTasksForLocation($tenant, $location);
        app(ReputationTaskService::class)->createRecommendedTasksForLocation($tenant, $location);

        $sourceKeys = $tasks->pluck('source_key')->all();

        $this->assertContains('recommended:business_profile:missing_website', $sourceKeys);
        $this->assertContains('recommended:business_profile:missing_phone', $sourceKeys);
        $this->assertContains('recommended:business_profile:missing_hours', $sourceKeys);
        $this->assertContains('recommended:business_profile:low_photo_count', $sourceKeys);
        $this->assertContains('recommended:business_profile:stale_snapshot', $sourceKeys);
        $this->assertSame(1, ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('task_type', ReputationTaskType::UPLOAD_GOOGLE_PHOTOS)
            ->where('source_key', 'recommended:business_profile:low_photo_count')
            ->count());
    }

    public function test_no_real_api_calls_are_required_when_provider_is_faked(): void
    {
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('profile-created-no-real-api')),
        ]);

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        Http::assertSentCount(1);
        $this->assertSame(0, BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_business_profile_task_get_fails_safely_for_empty_response(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);
        $syncRun = BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'profile-empty',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_get/profile-empty' => Http::response([
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'tasks' => [
                    [
                        'id' => 'profile-empty',
                        'status_code' => 20000,
                        'result' => [
                            [
                                'items' => [],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        try {
            app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity, [
                'business_profile_sync_run_id' => $syncRun->id,
                'task_id' => 'profile-empty',
            ]);
            $this->fail('Expected DataForSeoException was not thrown.');
        } catch (DataForSeoException $exception) {
            $this->assertSame('DataForSEO did not return business profile data for this location. Check the Google Place ID/CID.', $exception->getMessage());
        }

        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->refresh()->status);
        $this->assertSame('DataForSEO did not return business profile data for this location. Check the Google Place ID/CID.', $syncRun->error_message);
        $this->assertSame(0, BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_business_profile_sync_prefers_numeric_cid_over_place_id(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        $this->fakeSuccessfulDataForSeoResponses();

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post'
            && ($request->data()[0]['keyword'] ?? null) === 'cid:2758874712241637663');
    }

    public function test_business_profile_sync_falls_back_to_place_id_when_cid_is_missing(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => null,
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        $this->fakeSuccessfulDataForSeoResponses();

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        $syncRun = BusinessProfileSyncRun::query()->where('location_id', $location->id)->first();

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post'
            && ($request->data()[0]['keyword'] ?? null) === 'place_id:ChIJ1YtnRfxZwokRH4n4Au99SSY'
            && ! array_key_exists('cid', $request->data()[0]));
        $this->assertSame('place_id', $syncRun?->metadata['identifier_type']);
    }

    public function test_business_profile_sync_never_sends_chij_as_cid(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);

        $this->fakeSuccessfulDataForSeoResponses();

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post'
            && ($request->data()[0]['keyword'] ?? null) === 'place_id:ChIJ1YtnRfxZwokRH4n4Au99SSY'
            && ! array_key_exists('cid', $request->data()[0]));
    }

    public function test_business_profile_pingback_endpoint_dispatches_job_by_id(): void
    {
        Bus::fake();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);
        $syncRun = BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'profile-pingback-ready',
        ]);

        $this->getJson('/api/greplio/dataforseo/business-profiles/pingback?token='.$this->businessProfilePingbackToken().'&id=profile-pingback-ready')
            ->assertOk()
            ->assertJsonPath('message', 'Pingback accepted.');

        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->locationId === $location->id
            && $job->externalLocationIdentityId === $identity->id
            && $job->businessProfileSyncRunId === $syncRun->id
            && ($job->options['trigger'] ?? null) === 'dataforseo_business_profile_pingback');

        Http::assertNothingSent();
    }

    public function test_business_profile_tasks_ready_command_dispatches_matching_running_profile_runs(): void
    {
        Bus::fake();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);
        $matchingRun = BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'profile-ready-task-1',
            'started_at' => now()->subMinutes(5),
        ]);
        BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::COMPLETED,
            'raw_task_id' => 'profile-ready-completed',
            'started_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/tasks_ready' => Http::response($this->tasksReadyResponse(['profile-ready-task-1', 'profile-ready-completed'])),
        ]);

        $this->artisan('greplio:check-dataforseo-business-profile-tasks', [
            '--tenant-id' => $location->tenant_id,
            '--location-id' => $location->id,
        ])->assertSuccessful();

        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->businessProfileSyncRunId === $matchingRun->id
            && $job->locationId === $location->id
            && ($job->options['trigger'] ?? null) === 'dataforseo_business_profile_tasks_ready');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/tasks_ready');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_business_profile_task_get_40401_remains_retryable_inside_retry_window(): void
    {
        Bus::fake();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);
        $syncRun = BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'profile-not-ready',
            'started_at' => now(),
            'metadata' => [
                'uses_pingback' => true,
                'pingback_configured' => true,
            ],
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_get/profile-not-ready' => Http::response([
                'status_code' => 40401,
                'status_message' => 'Task not found or not ready.',
            ]),
        ]);

        (new DataForSeoBusinessProfileSyncJob($location->id, $identity->id, [], $syncRun->id))
            ->handle(app(BusinessProfileSyncService::class), app(DataForSeoBusinessProfileProvider::class));

        $this->assertSame(ReviewSyncStatus::RUNNING, $syncRun->refresh()->status);
        $this->assertTrue($syncRun->metadata['uses_pingback']);
        $this->assertTrue($syncRun->metadata['pingback_configured']);
        $this->assertSame(40401, $syncRun->metadata['last_dataforseo_status_code']);
        Bus::assertDispatched(DataForSeoBusinessProfileSyncJob::class, fn (DataForSeoBusinessProfileSyncJob $job): bool => $job->businessProfileSyncRunId === $syncRun->id);
    }

    public function test_persistent_business_profile_task_get_40401_fails_safely(): void
    {
        Bus::fake();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);
        $syncRun = BusinessProfileSyncRun::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::RUNNING,
            'raw_task_id' => 'profile-missing-after-wait',
            'started_at' => now()->subMinutes(31),
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_get/profile-missing-after-wait' => Http::response([
                'status_code' => 40401,
                'status_message' => 'Task not found.',
            ]),
        ]);

        (new DataForSeoBusinessProfileSyncJob($location->id, $identity->id, [], $syncRun->id))
            ->handle(app(BusinessProfileSyncService::class), app(DataForSeoBusinessProfileProvider::class));

        $syncRun->refresh();

        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
        $this->assertSame('DataForSEO could not find the business profile task after waiting. Check the Google Place ID/CID or try again later.', $syncRun->error_message);
        Bus::assertNothingDispatched();
    }

    public function test_manual_business_profile_sync_uses_async_task_post_and_not_live_endpoint(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);

        $this->fakeSuccessfulDataForSeoResponses();

        app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/my_business_info/live'));
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'GET');
    }

    public function test_business_profile_snapshot_resource_query_is_tenant_scoped(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $locationB = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);
        $tenantASnapshot = BusinessProfileSnapshot::factory()->create([
            'location_id' => $locationA->id,
        ]);
        $tenantBSnapshot = BusinessProfileSnapshot::factory()->create([
            'location_id' => $locationB->id,
        ]);
        $user = $this->createUser($tenantA, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_SYNCS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $snapshotIds = BusinessProfileSnapshotResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($snapshotIds->contains($tenantASnapshot->id));
        $this->assertFalse($snapshotIds->contains($tenantBSnapshot->id));
    }

    private function provider(): DataForSeoBusinessProfileProvider
    {
        return app(DataForSeoBusinessProfileProvider::class);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }

    /**
     * @param  array<string, mixed>  $identityOverrides
     * @return array{0: Location, 1: ExternalLocationIdentity}
     */
    private function rooftopFixtureLocationWithIdentity(array $identityOverrides = []): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop Bars NYC',
            'city' => 'New York',
            'state' => 'NY',
            'country' => 'US',
            'formatted_address' => '1150 Broadway Entrance, New York, NY 10001, USA',
            'latitude' => 40.7442419,
            'longitude' => -73.9886085,
        ]);
        $identity = ExternalLocationIdentity::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
            'cid' => '2758874712241637663',
        ], $identityOverrides));

        return [$location, $identity];
    }

    private function fakeSuccessfulDataForSeoResponses(): void
    {
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/task_post' => Http::response($this->taskPostResponse('profile-task-created')),
        ]);
    }

    private function businessProfilePingbackToken(): string
    {
        return app(DataForSeoBusinessProfilePingbackUrlService::class)->token();
    }

    private function taskPostResponse(string $taskId, ?string $topLevelId = null, int $taskStatusCode = 20100, string $taskStatusMessage = 'Task Created.'): array
    {
        return array_filter([
            'id' => $topLevelId,
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => $taskId,
                    'status_code' => $taskStatusCode,
                    'status_message' => $taskStatusMessage,
                    'result' => null,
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
                    'id' => 'business-profile-tasks-ready',
                    'status_code' => 20000,
                    'result' => collect($taskIds)
                        ->map(fn (string $taskId): array => [
                            'id' => $taskId,
                            'se' => 'google',
                            'se_type' => 'my_business_info',
                            'endpoint' => '/v3/business_data/google/my_business_info/task_get/'.$taskId,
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
                                $this->profileItem([
                                    'rating' => [
                                        'value' => 4.7,
                                        'votes_count' => 321,
                                        'distribution' => [
                                            '5' => 250,
                                            '4' => 50,
                                            '3' => 15,
                                            '2' => 4,
                                            '1' => 2,
                                        ],
                                    ],
                                ]),
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function businessProfileFixture(): array
    {
        return json_decode(
            file_get_contents(base_path('tests/Fixtures/dataforseo/google_my_business_info_task_get_response.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function profileItem(array $overrides = []): array
    {
        return array_replace_recursive([
            'title' => 'Greplio Coffee Downtown',
            'categories' => [
                ['title' => 'Coffee shop'],
                ['title' => 'Cafe'],
                ['title' => 'Breakfast restaurant'],
            ],
            'address' => '100 Main St, Austin, TX',
            'phone' => '+1 512-555-0100',
            'url' => 'https://www.greplio.example/downtown',
            'work_hours' => [
                'monday' => '8:00-17:00',
            ],
            'description' => 'Independent coffee and breakfast.',
            'main_image' => 'https://images.example/main.jpg',
            'total_photos' => 24,
            'is_claimed' => true,
            'gps_coordinates' => [
                'latitude' => 30.2672,
                'longitude' => -97.7431,
            ],
        ], $overrides);
    }
}
