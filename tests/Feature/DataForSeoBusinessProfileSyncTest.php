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
use App\Models\ReputationTask;
use App\Models\Review;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\BusinessProfileSyncService;
use App\Services\Greplio\LocationScorecardService;
use App\Services\Greplio\ReputationReportService;
use App\Services\Greplio\ReputationTaskService;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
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
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
            'place_id' => 'place-123',
        ]);
        $this->fakeSuccessfulDataForSeoResponses();

        (new DataForSeoBusinessProfileSyncJob($location->id, $identity->id))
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
        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertNull($syncRun->raw_task_id);
        $this->assertSame($snapshot->id, $syncRun->business_profile_snapshot_id);
        $this->assertSame('cid', $syncRun->metadata['identifier_type']);
        $this->assertTrue($syncRun->metadata['has_cid']);
        $this->assertTrue($syncRun->metadata['has_place_id']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/live'
            && ($request->data()[0]['keyword'] ?? null) === 'cid:2758874712241637663'
            && ! array_key_exists('cid', $request->data()[0])
            && ! array_key_exists('place_id', $request->data()[0]));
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
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/live' => Http::response([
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
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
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
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/live' => Http::response($this->liveResponse()),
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
        $this->assertSame(1, BusinessProfileSnapshot::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_live_business_profile_sync_fails_safely_for_empty_response(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'cid' => '2758874712241637663',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/live' => Http::response([
                'status_code' => 20000,
                'status_message' => 'Ok.',
                'tasks' => [
                    [
                        'id' => 'live-empty',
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
            app(BusinessProfileSyncService::class)->sync($location, $this->provider(), $identity);
            $this->fail('Expected DataForSeoException was not thrown.');
        } catch (DataForSeoException $exception) {
            $this->assertSame('DataForSEO did not return business profile data for this location. Check the Google Place ID/CID.', $exception->getMessage());
        }

        $syncRun = BusinessProfileSyncRun::query()->where('tenant_id', $tenant->id)->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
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

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/live'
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

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/live'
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

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.dataforseo.test/v3/business_data/google/my_business_info/live'
            && ($request->data()[0]['keyword'] ?? null) === 'place_id:ChIJ1YtnRfxZwokRH4n4Au99SSY'
            && ! array_key_exists('cid', $request->data()[0]));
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

    private function fakeSuccessfulDataForSeoResponses(): void
    {
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_info/live' => Http::response($this->liveResponse()),
        ]);
    }

    private function liveResponse(): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => 'profile-live-1',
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
