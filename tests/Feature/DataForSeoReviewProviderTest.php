<?php

namespace Tests\Feature;

use App\Constants\ReviewSyncStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoException;
use App\Services\Greplio\ReviewProviders\DataForSeo\DataForSeoReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Http\Client\Request;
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
}
