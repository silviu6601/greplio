<?php

namespace Tests\Feature;

use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\GreplioAlertService;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Support\Facades\Http;

class GreplioAlertServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        GreplioAlert::query()->delete();
        BusinessProfileSyncRun::query()->delete();
        ReviewSyncRun::query()->delete();
        ReviewReplyDraft::query()->delete();
        ReputationTask::query()->delete();
        BusinessProfileSnapshot::query()->delete();
        Review::query()->delete();
        LocationMonitoringSetting::query()->delete();
        ExternalLocationIdentity::query()->delete();
        Location::query()->delete();

        Http::preventStrayRequests();
    }

    public function test_new_review_created_by_review_sync_creates_alert_once(): void
    {
        $location = $this->location();
        $identity = $this->googleIdentity($location);
        $provider = $this->fakeReviewProvider('review-123', 5, false);

        app(ReviewSyncService::class)->sync($location, $provider, $identity);
        app(ReviewSyncService::class)->sync($location, $provider, $identity);

        $this->assertSame(1, GreplioAlert::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('alert_type', GreplioAlertType::NEW_REVIEW_DETECTED)
            ->count());
    }

    public function test_positive_new_review_creates_only_new_review_alert(): void
    {
        $review = Review::factory()->create([
            'location_id' => $this->location()->id,
            'rating' => 5,
            'is_risky' => false,
        ]);

        app(GreplioAlertService::class)->generateAlertsFromReview($review);

        $this->assertSame([GreplioAlertType::NEW_REVIEW_DETECTED], GreplioAlert::query()->pluck('alert_type')->all());
    }

    public function test_one_to_two_star_review_creates_negative_review_alert(): void
    {
        $review = Review::factory()->create([
            'location_id' => $this->location()->id,
            'rating' => 2,
            'is_risky' => false,
        ]);

        app(GreplioAlertService::class)->generateAlertsFromReview($review);

        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::NEGATIVE_REVIEW_DETECTED)->count());
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::NEW_REVIEW_DETECTED)->count());
    }

    public function test_risky_review_creates_new_and_risky_alerts(): void
    {
        $review = Review::factory()->create([
            'location_id' => $this->location()->id,
            'rating' => 4,
            'is_risky' => true,
            'risk_score' => 80,
        ]);

        app(GreplioAlertService::class)->generateAlertsFromReview($review);

        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::NEW_REVIEW_DETECTED)->count());
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::RISKY_REVIEW_DETECTED)->count());
    }

    public function test_disabled_risky_alert_setting_prevents_risky_alert(): void
    {
        $location = $this->location();
        LocationMonitoringSetting::factory()->create([
            'location_id' => $location->id,
            'alert_on_new_risky_reviews_enabled' => false,
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 4,
            'is_risky' => true,
        ]);

        app(GreplioAlertService::class)->generateAlertsFromReview($review);

        $this->assertSame(0, GreplioAlert::query()->where('alert_type', GreplioAlertType::RISKY_REVIEW_DETECTED)->count());
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::NEW_REVIEW_DETECTED)->count());
    }

    public function test_reply_draft_needing_approval_creates_alert(): void
    {
        $review = Review::factory()->create([
            'location_id' => $this->location()->id,
        ]);
        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
        ]);

        app(GreplioAlertService::class)->generateAlertFromReplyDraft($draft);

        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::REPLY_DRAFT_NEEDS_APPROVAL)->count());
    }

    public function test_unanswered_threshold_creates_alert(): void
    {
        $location = $this->location();
        LocationMonitoringSetting::factory()->create([
            'location_id' => $location->id,
            'alert_on_unanswered_reviews_after_hours' => 2,
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'is_answered' => false,
            'reviewed_at' => now()->subHours(3),
        ]);

        app(GreplioAlertService::class)->generateAlertFromUnansweredReview($review);

        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::UNANSWERED_REVIEW_THRESHOLD_EXCEEDED)->count());
    }

    public function test_failed_sync_creates_safe_alert_without_leaking_credentials(): void
    {
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');

        $location = $this->location();
        $reviewSyncRun = ReviewSyncRun::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::FAILED,
            'error_message' => 'Failed for secret-login and secret-password.',
        ]);
        $profileSyncRun = BusinessProfileSyncRun::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'status' => ReviewSyncStatus::FAILED,
            'error_message' => 'Failed for secret-login and secret-password.',
        ]);

        app(GreplioAlertService::class)->generateAlertFromReviewSyncRun($reviewSyncRun);
        app(GreplioAlertService::class)->generateAlertFromBusinessProfileSyncRun($profileSyncRun);

        $messages = GreplioAlert::query()->pluck('message')->implode(' ');

        $this->assertStringNotContainsString('secret-login', $messages);
        $this->assertStringNotContainsString('secret-password', $messages);
        $this->assertStringContainsString('[redacted]', $messages);
    }

    public function test_profile_issue_creates_alert(): void
    {
        $snapshot = BusinessProfileSnapshot::factory()->create([
            'location_id' => $this->location()->id,
            'website' => null,
            'phone' => null,
            'work_hours' => null,
            'total_photos' => 1,
            'synced_at' => now()->subDays(20),
        ]);

        app(GreplioAlertService::class)->generateAlertsFromBusinessProfileSnapshot($snapshot);

        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::PROFILE_MISSING_WEBSITE)->count());
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::PROFILE_MISSING_PHONE)->count());
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::PROFILE_MISSING_HOURS)->count());
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::PROFILE_LOW_PHOTO_COUNT)->count());
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::STALE_BUSINESS_PROFILE)->count());
    }

    public function test_overdue_task_creates_alert(): void
    {
        $task = ReputationTask::factory()->create([
            'location_id' => $this->location()->id,
            'status' => ReputationTaskStatus::OVERDUE,
            'due_at' => now()->subDay(),
        ]);

        app(GreplioAlertService::class)->generateAlertFromReputationTask($task);

        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::TASK_OVERDUE)->count());
    }

    public function test_custom_alert_can_be_created_idempotently(): void
    {
        $location = $this->location();
        $service = app(GreplioAlertService::class);

        $first = $service->createCustomAlert($location->tenant, $location, 'demo-custom-key', 'Demo alert', 'Demo message');
        $second = $service->createCustomAlert($location->tenant, $location, 'demo-custom-key', 'Changed title', 'Changed message');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, GreplioAlert::query()->where('alert_type', GreplioAlertType::CUSTOM)->count());
    }

    public function test_duplicate_alert_is_not_created(): void
    {
        $location = $this->location();
        $service = app(GreplioAlertService::class);

        $service->createAlert($location->tenant, $location, GreplioAlertType::LOW_AVERAGE_RATING, 'same-alert-key', [
            'title' => 'Low rating',
        ]);
        $service->createAlert($location->tenant, $location, GreplioAlertType::LOW_AVERAGE_RATING, 'same-alert-key', [
            'title' => 'Low rating again',
        ]);

        $this->assertSame(1, GreplioAlert::query()->where('alert_key', 'same-alert-key')->count());
    }

    public function test_tenant_isolation(): void
    {
        $locationA = $this->location();
        $locationB = $this->location();

        app(GreplioAlertService::class)->createCustomAlert($locationA->tenant, $locationA, 'tenant-a-key', 'Tenant A');
        app(GreplioAlertService::class)->createCustomAlert($locationB->tenant, $locationB, 'tenant-b-key', 'Tenant B');

        $this->assertSame(1, GreplioAlert::query()->where('tenant_id', $locationA->tenant_id)->count());
        $this->assertSame(1, GreplioAlert::query()->where('tenant_id', $locationB->tenant_id)->count());
    }

    public function test_alert_lifecycle_actions(): void
    {
        $location = $this->location();
        $alert = app(GreplioAlertService::class)->createCustomAlert($location->tenant, $location, 'lifecycle', 'Lifecycle');

        $alert = app(GreplioAlertService::class)->acknowledge($location->tenant, $alert);
        $this->assertSame(GreplioAlertStatus::ACKNOWLEDGED, $alert->status);

        $alert = app(GreplioAlertService::class)->resolve($location->tenant, $alert);
        $this->assertSame(GreplioAlertStatus::RESOLVED, $alert->status);

        $alert = app(GreplioAlertService::class)->dismiss($location->tenant, $alert);
        $this->assertSame(GreplioAlertStatus::DISMISSED, $alert->status);
    }

    private function location(): Location
    {
        return Location::factory()->create([
            'tenant_id' => $this->createTenant()->id,
        ]);
    }

    private function googleIdentity(Location $location): ExternalLocationIdentity
    {
        return ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'provider_location_id' => 'ChIJAlert'.$location->id,
            'external_id_type' => 'place_id',
            'external_id_value' => 'ChIJAlert'.$location->id,
            'place_id' => 'ChIJAlert'.$location->id,
        ]);
    }

    private function fakeReviewProvider(string $externalReviewId, int $rating, bool $isRisky): ReviewProviderInterface
    {
        return new class($externalReviewId, $rating, $isRisky) implements ReviewProviderInterface
        {
            public function __construct(
                private string $externalReviewId,
                private int $rating,
                private bool $isRisky,
            ) {}

            public function providerSlug(): string
            {
                return 'fake-alert-provider';
            }

            public function supportsReplyPublishing(): bool
            {
                return false;
            }

            public function fetchReviews(Location $location, ?ExternalLocationIdentity $identity = null, array $options = []): array
            {
                return [[
                    'provider_slug' => $this->providerSlug(),
                    'external_review_id' => $this->externalReviewId,
                    'reviewer_name' => 'Casey Review',
                    'rating' => $this->rating,
                    'rating_max' => 5,
                    'review_text' => $this->isRisky ? 'Unsafe and urgent issue.' : 'Great visit.',
                    'reviewed_at' => now(),
                    'is_answered' => false,
                    'is_risky' => $this->isRisky,
                    'risk_score' => $this->isRisky ? 90 : null,
                    'synced_at' => now(),
                    'raw_payload' => [
                        'source' => 'fake-alert-provider',
                    ],
                ]];
            }
        };
    }
}
