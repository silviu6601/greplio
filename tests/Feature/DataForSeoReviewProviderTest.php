<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ProviderRawPayload;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewAnalysisSource;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\DataForSeoRawPayloadSanitizer;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

class DataForSeoReviewProviderTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');

        Http::preventStrayRequests();
    }

    public function test_data_for_seo_review_provider_posts_google_reviews_task(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
            'cid' => null,
        ]);
        $this->fakeSuccessfulDataForSeoResponses();

        $this->provider()->fetchReviews($location, $identity);

        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_post'
                && $request->data()[0]['place_id'] === 'place-123'
                && $request->data()[0]['depth'] === 10
                && $request->data()[0]['sort_by'] === 'newest'
                && $request->data()[0]['language_name'] === 'English'
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('dataforseo-login:dataforseo-password'));
        });
    }

    public function test_data_for_seo_review_provider_gets_task_results(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);
        $this->fakeSuccessfulDataForSeoResponses('task-abc');

        $this->provider()->fetchReviews($location, $identity);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-abc');
    }

    public function test_review_task_creation_stores_normalized_task_id_used_by_ready_matching(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse(' TASK-ABC ')),
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-abc' => Http::response($this->taskGetResponse()),
        ]);

        $syncRun = app(ReviewSyncService::class)->sync($location, $this->provider(), $identity);

        $this->assertSame('task-abc', $syncRun->raw_task_id);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/task-abc');
    }

    public function test_provider_uses_numeric_cid_before_place_id(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'preferred-place-id',
            'cid' => '2758874712241637663',
        ]);
        $this->fakeSuccessfulDataForSeoResponses();

        $this->provider()->fetchReviews($location, $identity);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            return ($request->data()[0]['cid'] ?? null) === '2758874712241637663'
                && ! array_key_exists('place_id', $request->data()[0]);
        });
    }

    public function test_provider_falls_back_to_cid_when_place_id_is_missing(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => null,
            'cid' => '2758874712241637663',
        ]);
        $this->fakeSuccessfulDataForSeoResponses();

        $this->provider()->fetchReviews($location, $identity);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            return ($request->data()[0]['cid'] ?? null) === '2758874712241637663'
                && ! array_key_exists('place_id', $request->data()[0]);
        });
    }

    public function test_provider_uses_metadata_numeric_cid_when_identity_cid_is_missing(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'preferred-place-id',
            'cid' => null,
            'metadata' => [
                'cid' => '2758874712241637663',
            ],
        ]);
        $this->fakeSuccessfulDataForSeoResponses();

        $this->provider()->fetchReviews($location, $identity);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            return ($request->data()[0]['cid'] ?? null) === '2758874712241637663'
                && ! array_key_exists('place_id', $request->data()[0]);
        });
    }

    public function test_provider_never_sends_chij_place_id_as_cid(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
            'cid' => 'ChIJ1YtnRfxZwokRH4n4Au99SSY',
        ]);
        $this->fakeSuccessfulDataForSeoResponses();

        $this->provider()->fetchReviews($location, $identity);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST') {
                return false;
            }

            return ($request->data()[0]['place_id'] ?? null) === 'ChIJ1YtnRfxZwokRH4n4Au99SSY'
                && ! array_key_exists('cid', $request->data()[0]);
        });
    }

    public function test_provider_returns_normalized_reviews(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);
        $this->fakeSuccessfulDataForSeoResponses();

        $reviews = $this->provider()->fetchReviews($location, $identity);

        $this->assertCount(1, $reviews);
        $this->assertSame('dataforseo', $reviews[0]['provider_slug']);
        $this->assertSame('review-123', $reviews[0]['external_review_id']);
        $this->assertSame('https://example.test/reviews/review-123', $reviews[0]['review_url']);
        $this->assertSame('Taylor Quinn', $reviews[0]['reviewer_name']);
        $this->assertSame('https://example.test/users/taylor', $reviews[0]['reviewer_profile_url']);
        $this->assertSame('https://example.test/users/taylor.jpg', $reviews[0]['reviewer_profile_image_url']);
        $this->assertSame(5, $reviews[0]['rating']);
        $this->assertSame(5, $reviews[0]['rating_max']);
        $this->assertSame('Excellent visit.', $reviews[0]['review_text']);
        $this->assertSame('en', $reviews[0]['original_language']);
        $this->assertSame('Thanks for visiting.', $reviews[0]['owner_reply_text']);
        $this->assertTrue($reviews[0]['is_answered']);
        $this->assertSame('review-123', $reviews[0]['raw_payload']['review_id']);
    }

    public function test_provider_reports_reply_publishing_is_not_supported(): void
    {
        $provider = $this->provider();

        $this->assertSame('dataforseo', $provider->providerSlug());
        $this->assertFalse($provider->supportsReplyPublishing());
    }

    public function test_missing_credentials_fail_gracefully(): void
    {
        config()->set('services.dataforseo.login', null);
        config()->set('services.dataforseo.password', null);
        Http::fake();

        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-123',
        ]);

        $this->expectException(DataForSeoException::class);
        $this->expectExceptionMessage('DataForSEO credentials are not configured.');

        $this->provider()->fetchReviews($location, $identity);
    }

    public function test_review_sync_service_can_sync_data_for_seo_reviews_without_crossing_tenants(): void
    {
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
        $this->fakeSuccessfulDataForSeoResponses('task-sync');

        $syncRun = app(ReviewSyncService::class)->sync($locationA, $this->provider(), $identityA);

        $this->assertSame('dataforseo', $syncRun->provider_slug);
        $this->assertSame('task-sync', $syncRun->raw_task_id);
        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertSame(1, $syncRun->reviews_found);
        $this->assertSame(1, $syncRun->new_reviews_count);
        $this->assertSame(0, Review::query()->where('tenant_id', $tenantB->id)->where('location_id', $locationB->id)->count());

        $review = Review::query()->where('tenant_id', $tenantA->id)->where('location_id', $locationA->id)->first();

        $this->assertNotNull($review);
        $this->assertSame('dataforseo', $review->provider_slug);
        $this->assertSame('review-123', $review->external_review_id);
        $this->assertSame($identityA->id, $review->external_location_identity_id);
    }

    public function test_data_for_seo_reviews_sync_stores_canonical_fields_sanitized_payloads_and_analysis_sources(): void
    {
        config()->set('services.greplio.store_provider_raw_payloads', true);
        config()->set('services.greplio.provider_raw_payload_retention_days', 180);

        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'place_id' => 'place-fixture-1',
        ]);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse('reviews-task-fixture')),
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/reviews-task-fixture' => Http::response($this->reviewsFixture()),
        ]);

        $syncRun = app(ReviewSyncService::class)->sync($location, $this->provider(), $identity);

        $this->assertSame(ReviewSyncStatus::COMPLETED, $syncRun->status);
        $this->assertSame(2, $syncRun->reviews_found);

        $review = Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('external_review_id', 'review-fixture-1')
            ->firstOrFail();

        $this->assertSame('Synthetic Reviewer One', $review->reviewer_name);
        $this->assertSame(5, $review->rating);
        $this->assertSame('Excellent visit and quick service.', $review->review_text);
        $this->assertSame('Excellent visit and quick service.', $review->original_review_text);
        $this->assertSame('en', $review->original_language);
        $this->assertSame('Thanks for visiting us.', $review->owner_answer);
        $this->assertSame('Thanks for visiting us.', $review->original_owner_answer);
        $this->assertTrue($review->has_owner_answer);
        $this->assertSame('2026-06-04 10:00:00', $review->owner_answered_at?->format('Y-m-d H:i:s'));
        $this->assertTrue($review->local_guide);
        $this->assertSame(12, $review->reviewer_reviews_count);
        $this->assertSame(3, $review->reviewer_photos_count);
        $this->assertSame(2, $review->images_count);
        $this->assertNotNull($review->source_payload_hash);
        $this->assertNotNull($review->source_synced_at);

        $taskPayload = ProviderRawPayload::query()
            ->where('tenant_id', $tenant->id)
            ->where('payload_type', 'reviews_task_get_response')
            ->firstOrFail();
        $resultPayload = ProviderRawPayload::query()
            ->where('tenant_id', $tenant->id)
            ->where('payload_type', 'reviews_result_summary')
            ->firstOrFail();
        $itemPayload = ProviderRawPayload::query()
            ->where('tenant_id', $tenant->id)
            ->where('payload_type', 'review_item')
            ->where('external_object_id', 'review-fixture-1')
            ->firstOrFail();

        $this->assertSame('ReviewSyncRun', $taskPayload->source_type);
        $this->assertSame($syncRun->id, $taskPayload->source_id);
        $this->assertSame('reviews-task-fixture', $taskPayload->external_task_id);
        $this->assertSame('place-fixture-1', $resultPayload->external_object_id);
        $this->assertSame('Review', $itemPayload->source_type);
        $this->assertSame($review->id, $itemPayload->source_id);
        $this->assertSame($review->source_payload_hash, $itemPayload->payload_hash);
        $this->assertNotNull($itemPayload->expires_at);

        $this->assertFalse(Arr::has($taskPayload->payload_json, 'Authorization'));
        $this->assertFalse(Arr::has($taskPayload->payload_json, 'cookie'));
        $this->assertFalse(Arr::has($taskPayload->payload_json, 'csrf_token'));
        $this->assertFalse(Arr::has($taskPayload->payload_json, 'tasks.0.data.api_key'));
        $this->assertSame('https://www.google.com/search?q=Greplio+Coffee&token=[redacted]', $resultPayload->payload_json['check_url']);
        $this->assertSame('Excellent visit and quick service.', $itemPayload->payload_json['review_text']);
        $this->assertSame('Thanks for visiting us.', $itemPayload->payload_json['owner_answer']);
        $this->assertSame('place-fixture-1', $resultPayload->payload_json['place_id']);
        $this->assertSame('1234567890123456789', $resultPayload->payload_json['cid']);
        $this->assertSame('quick service', $itemPayload->payload_json['review_highlights'][0]['items'][0]);
        $this->assertSame('https://reviews.example/review-fixture-1?token=[redacted]', $itemPayload->payload_json['review_url']);

        $analysisSource = ReviewAnalysisSource::query()
            ->where('review_id', $review->id)
            ->firstOrFail();

        $this->assertSame('dataforseo', $analysisSource->source_provider_slug);
        $this->assertSame($review->source_payload_hash, $analysisSource->source_payload_hash);
        $this->assertSame('Excellent visit and quick service.', $analysisSource->input_json['review_text']);
        $this->assertSame('en', $analysisSource->input_json['original_language']);
        $this->assertSame(5, $analysisSource->input_json['rating_value']);
        $this->assertTrue($analysisSource->input_json['has_owner_answer']);
        $this->assertSame('quick service', $analysisSource->input_json['review_highlights'][0]['items'][0]);
        $this->assertSame('Greplio Coffee Downtown', $analysisSource->input_json['business_title']);
        $this->assertSame('Coffee shop in Austin, Texas', $analysisSource->input_json['business_sub_title']);
        $this->assertSame('1234567890123456789', $analysisSource->input_json['cid']);
        $this->assertSame('place-fixture-1', $analysisSource->input_json['place_id']);
        $this->assertArrayNotHasKey('profile_url', $analysisSource->input_json);
        $this->assertArrayNotHasKey('profile_image_url', $analysisSource->input_json);
        $this->assertArrayNotHasKey('images', $analysisSource->input_json);
        $this->assertArrayNotHasKey('xpath', $analysisSource->input_json);

        $analysisResult = ReviewAnalysisResult::query()
            ->where('review_id', $review->id)
            ->firstOrFail();

        $this->assertSame($analysisSource->id, $analysisResult->review_analysis_source_id);
        $this->assertSame('positive', $analysisResult->sentiment);
        $this->assertSame('none', $analysisResult->risk_level);
        $this->assertSame('quick service', $analysisResult->review_highlights[0]['items'][0]);
    }

    public function test_data_for_seo_raw_payload_sanitizer_removes_secrets_and_preserves_analysis_content(): void
    {
        $sanitized = app(DataForSeoRawPayloadSanitizer::class)->sanitize($this->reviewsFixture());

        $this->assertFalse(Arr::has($sanitized, 'Authorization'));
        $this->assertFalse(Arr::has($sanitized, 'cookie'));
        $this->assertFalse(Arr::has($sanitized, 'csrf_token'));
        $this->assertFalse(Arr::has($sanitized, 'tasks.0.data.api_key'));
        $this->assertFalse(Arr::has($sanitized, 'tasks.0.result.0.items.0.session_id'));
        $this->assertFalse(Arr::has($sanitized, 'tasks.0.result.0.items.1.credentials'));
        $this->assertSame('https://greplio.example/api/greplio/dataforseo/reviews/pingback?token=[redacted]&id=$id', $sanitized['tasks'][0]['data']['pingback_url']);
        $this->assertSame('Excellent visit and quick service.', $sanitized['tasks'][0]['result'][0]['items'][0]['review_text']);
        $this->assertSame('Thanks for visiting us.', $sanitized['tasks'][0]['result'][0]['items'][0]['owner_answer']);
        $this->assertSame('quick service', $sanitized['tasks'][0]['result'][0]['items'][0]['review_highlights'][0]['items'][0]);
        $this->assertSame('https://www.google.com/search?q=Greplio+Coffee&token=[redacted]', $sanitized['tasks'][0]['result'][0]['check_url']);
        $this->assertSame('1234567890123456789', $sanitized['tasks'][0]['result'][0]['cid']);
        $this->assertSame('place-fixture-1', $sanitized['tasks'][0]['result'][0]['place_id']);
        $this->assertSame(4.7, $sanitized['tasks'][0]['result'][0]['rating']['value']);
        $this->assertCount(2, $sanitized['tasks'][0]['result'][0]['items'][0]['images']);
    }

    public function test_prune_provider_raw_payloads_command_soft_deletes_expired_payloads(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $expired = ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'expires_at' => now()->subDay(),
        ]);
        ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'expires_at' => now()->addDay(),
        ]);

        $this->artisan('greplio:prune-provider-raw-payloads', [
            '--tenant-id' => $tenant->id,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertNull($expired->fresh()->deleted_at);

        $this->artisan('greplio:prune-provider-raw-payloads', [
            '--tenant-id' => $tenant->id,
        ])->assertSuccessful();

        $this->assertNotNull($expired->fresh()->deleted_at);
    }

    public function test_anonymize_review_personal_data_redacts_review_and_matching_raw_payloads(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'external_review_id' => 'review-anonymize-1',
            'reviewer_name' => 'Synthetic Reviewer',
            'reviewer_profile_url' => 'https://profiles.example/synthetic',
            'reviewer_profile_image_url' => 'https://images.example/synthetic.jpg',
        ]);
        ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'payload_type' => 'review_item',
            'source_type' => 'Review',
            'source_id' => $review->id,
            'external_object_id' => 'review-anonymize-1',
            'payload_json' => [
                'review_id' => 'review-anonymize-1',
                'profile_name' => 'Synthetic Reviewer',
                'profile_url' => 'https://profiles.example/synthetic',
                'profile_image_url' => 'https://images.example/synthetic.jpg',
                'review_text' => 'Keep this review text.',
                'rating' => 4,
            ],
        ]);
        ProviderRawPayload::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'payload_type' => 'reviews_task_get_response',
            'payload_json' => [
                'tasks' => [
                    [
                        'result' => [
                            [
                                'items' => [
                                    [
                                        'review_id' => 'review-anonymize-1',
                                        'profile_name' => 'Synthetic Reviewer',
                                        'profile_url' => 'https://profiles.example/synthetic',
                                        'profile_image_url' => 'https://images.example/synthetic.jpg',
                                        'review_text' => 'Keep this review text.',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->artisan('greplio:anonymize-review-personal-data', [
            '--tenant-id' => $tenant->id,
            '--review-id' => $review->id,
        ])->assertSuccessful();

        $review->refresh();
        $this->assertSame('[redacted]', $review->reviewer_name);
        $this->assertNull($review->reviewer_profile_url);
        $this->assertNull($review->reviewer_profile_image_url);

        $payloads = ProviderRawPayload::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('payload_type', ['review_item', 'reviews_task_get_response'])
            ->get();

        $this->assertCount(2, $payloads);
        $this->assertSame('[redacted]', $payloads->firstWhere('payload_type', 'review_item')->payload_json['profile_name']);
        $this->assertSame('Keep this review text.', $payloads->firstWhere('payload_type', 'review_item')->payload_json['review_text']);
        $this->assertSame('[redacted]', $payloads->firstWhere('payload_type', 'reviews_task_get_response')->payload_json['tasks'][0]['result'][0]['items'][0]['profile_url']);
    }

    public function test_raw_payload_columns_are_not_declared_on_normal_review_table_ui(): void
    {
        $resourceSource = file_get_contents((new \ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertStringNotContainsString("TextColumn::make('raw_payload')", $resourceSource);
        $this->assertStringNotContainsString('ProviderRawPayload', $resourceSource);
    }

    public function test_failed_provider_response_marks_review_sync_run_failed(): void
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
            app(ReviewSyncService::class)->sync($location, $this->provider(), $identity);
            $this->fail('Expected DataForSeoException was not thrown.');
        } catch (DataForSeoException $exception) {
            $this->assertStringNotContainsString('secret-login', $exception->getMessage());
            $this->assertStringNotContainsString('secret-password', $exception->getMessage());
        }

        $syncRun = ReviewSyncRun::query()->latest('id')->first();

        $this->assertNotNull($syncRun);
        $this->assertSame(ReviewSyncStatus::FAILED, $syncRun->status);
        $this->assertStringNotContainsString('secret-login', $syncRun->error_message);
        $this->assertStringNotContainsString('secret-password', $syncRun->error_message);
    }

    private function provider(): DataForSeoReviewProvider
    {
        return app(DataForSeoReviewProvider::class);
    }

    private function fakeSuccessfulDataForSeoResponses(string $taskId = 'task-123'): void
    {
        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_post' => Http::response($this->taskPostResponse($taskId)),
            'https://api.dataforseo.test/v3/business_data/google/reviews/task_get/'.$taskId => Http::response($this->taskGetResponse()),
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

    private function taskGetResponse(): array
    {
        return [
            'status_code' => 20000,
            'status_message' => 'Ok.',
            'tasks' => [
                [
                    'id' => 'task-123',
                    'status_code' => 20000,
                    'result' => [
                        [
                            'items' => [
                                [
                                    'review_id' => 'review-123',
                                    'review_url' => 'https://example.test/reviews/review-123',
                                    'profile_name' => 'Taylor Quinn',
                                    'profile_url' => 'https://example.test/users/taylor',
                                    'profile_image_url' => 'https://example.test/users/taylor.jpg',
                                    'rating' => [
                                        'value' => 5,
                                        'max' => 5,
                                    ],
                                    'review_text' => 'Excellent visit.',
                                    'original_review_text' => null,
                                    'original_language' => 'en',
                                    'timestamp' => '2026-06-01 10:00:00 +00:00',
                                    'owner_answer' => 'Thanks for visiting.',
                                    'owner_answer_timestamp' => '2026-06-02 10:00:00 +00:00',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function reviewsFixture(): array
    {
        return json_decode(
            file_get_contents(base_path('tests/Fixtures/dataforseo/google_reviews_task_get_response.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }
}
