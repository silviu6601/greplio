<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Models\AiReplySetting;
use App\Models\BrandVoiceSetting;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewReplyProviderCapabilityService;
use App\Services\Greplio\ReviewReplyPublishPreparationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use ReflectionClass;

class ReviewReplyPublishPreparationTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_approved_draft_can_be_marked_ready_to_publish(): void
    {
        [$tenant, $user, $draft] = $this->approvedDraft();

        $draft = app(ReviewReplyPublishPreparationService::class)->markReadyToPublish($draft, $user);

        $this->assertSame($tenant->id, $draft->tenant_id);
        $this->assertSame(ReviewReplyPublishStatus::READY_TO_PUBLISH, $draft->publish_status);
        $this->assertSame($user->id, $draft->approved_for_publish_by);
        $this->assertNotNull($draft->approved_for_publish_at);
        $this->assertFalse($draft->publish_metadata['external_publish_attempted']);
        $this->assertSame('missing_oauth_configuration', $draft->publish_metadata['provider_capability']['reason']);
    }

    public function test_unapproved_draft_cannot_be_marked_ready_to_publish(): void
    {
        [$tenant, $user, $draft] = $this->draft([
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);

        $draft = app(ReviewReplyPublishPreparationService::class)->markReadyToPublish($draft, $user);

        $this->assertSame($tenant->id, $draft->tenant_id);
        $this->assertSame(ReviewReplyPublishStatus::PUBLISH_BLOCKED, $draft->publish_status);
        $this->assertSame('draft_not_approved', $draft->publish_blocked_reason);
    }

    public function test_rejected_or_archived_draft_cannot_be_marked_ready(): void
    {
        [, $user, $rejectedDraft] = $this->draft([
            'status' => ReviewReplyDraftStatus::REJECTED,
        ]);
        [, , $archivedDraft] = $this->draft([
            'status' => ReviewReplyDraftStatus::ARCHIVED,
        ], $rejectedDraft->tenant, $user);

        $service = app(ReviewReplyPublishPreparationService::class);

        $rejectedDraft = $service->markReadyToPublish($rejectedDraft, $user);
        $archivedDraft = $service->markReadyToPublish($archivedDraft, $user);

        $this->assertSame('draft_rejected_or_archived', $rejectedDraft->publish_blocked_reason);
        $this->assertSame('draft_rejected_or_archived', $archivedDraft->publish_blocked_reason);
    }

    public function test_empty_draft_is_blocked(): void
    {
        [, $user, $draft] = $this->approvedDraft([
            'draft_text' => '   ',
        ]);

        $draft = app(ReviewReplyPublishPreparationService::class)->markReadyToPublish($draft, $user);

        $this->assertSame(ReviewReplyPublishStatus::PUBLISH_BLOCKED, $draft->publish_status);
        $this->assertSame('empty_draft_text', $draft->publish_blocked_reason);
    }

    public function test_draft_with_forbidden_phrase_is_blocked(): void
    {
        [$tenant, $user, $draft] = $this->approvedDraft([
            'draft_text' => 'Thank you for visiting. Calm down and come back soon.',
        ]);
        BrandVoiceSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'forbidden_phrases' => ['Calm down'],
        ]);

        $draft = app(ReviewReplyPublishPreparationService::class)->markReadyToPublish($draft, $user);

        $this->assertSame(ReviewReplyPublishStatus::PUBLISH_BLOCKED, $draft->publish_status);
        $this->assertSame('contains_forbidden_phrase', $draft->publish_blocked_reason);
    }

    public function test_ai_reply_setting_forbidden_phrase_is_blocked(): void
    {
        [$tenant, $user, $draft] = $this->approvedDraft([
            'draft_text' => 'Thank you for visiting. This banned sentence should not publish.',
        ]);
        AiReplySetting::factory()->create([
            'tenant_id' => $tenant->id,
            'enabled' => false,
            'forbidden_phrases' => ['banned sentence'],
        ]);

        $draft = app(ReviewReplyPublishPreparationService::class)->markReadyToPublish($draft, $user);

        $this->assertSame(ReviewReplyPublishStatus::PUBLISH_BLOCKED, $draft->publish_status);
        $this->assertSame('contains_forbidden_phrase', $draft->publish_blocked_reason);
    }

    public function test_high_or_critical_draft_requires_approval_before_ready(): void
    {
        [, $user, $draft] = $this->draft([
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'risk_level' => 'critical',
        ]);

        $draft = app(ReviewReplyPublishPreparationService::class)->markReadyToPublish($draft, $user);

        $this->assertSame(ReviewReplyPublishStatus::PUBLISH_BLOCKED, $draft->publish_status);
        $this->assertSame('high_or_critical_risk_requires_approval', $draft->publish_blocked_reason);
    }

    public function test_review_with_owner_answer_blocks_publish_unless_forced(): void
    {
        [, $user, $draft] = $this->approvedDraft([], [
            'owner_answer' => 'Already answered.',
            'owner_reply_text' => 'Already answered.',
            'is_answered' => true,
            'has_owner_answer' => true,
        ]);
        $service = app(ReviewReplyPublishPreparationService::class);

        $blocked = $service->markReadyToPublish($draft, $user);
        $this->assertSame('review_already_has_owner_answer', $blocked->publish_blocked_reason);

        $ready = $service->markReadyToPublish($blocked, $user, force: true);

        $this->assertSame(ReviewReplyPublishStatus::READY_TO_PUBLISH, $ready->publish_status);
    }

    public function test_event_log_is_created_for_ready_block_and_unmark(): void
    {
        [, $user, $draft] = $this->approvedDraft();
        $service = app(ReviewReplyPublishPreparationService::class);

        $draft = $service->markReadyToPublish($draft, $user);
        $draft = $service->unmarkReadyToPublish($draft, $user);
        $service->blockPublish($draft, 'manual_block', $user);

        $this->assertSame([
            ReviewReplyDraftEventType::READY_TO_PUBLISH,
            ReviewReplyDraftEventType::PUBLISH_UNMARKED,
            ReviewReplyDraftEventType::PUBLISH_BLOCKED,
        ], ReviewReplyDraftEvent::query()
            ->where('review_reply_draft_id', $draft->id)
            ->orderBy('id')
            ->pluck('event_type')
            ->all());
    }

    public function test_command_dry_run_writes_nothing(): void
    {
        [$tenant, , $draft] = $this->approvedDraft();

        $this->artisan('greplio:prepare-review-reply-publish', [
            '--tenant-id' => $tenant->id,
            '--dry-run' => true,
        ])
            ->expectsOutput('checked: 1')
            ->expectsOutput('ready: 1')
            ->expectsOutput('blocked: 0')
            ->expectsOutput('skipped: 0')
            ->expectsOutput('external_publish_attempted: no')
            ->assertSuccessful();

        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $draft->refresh()->publish_status);
        $this->assertSame(0, ReviewReplyDraftEvent::query()->where('review_reply_draft_id', $draft->id)->count());
    }

    public function test_command_respects_tenant_location_draft_and_review_filters(): void
    {
        [$tenant, $user, $matchingDraft] = $this->approvedDraft();
        [, , $otherDraft] = $this->approvedDraft([], [], $tenant, $user);
        $otherTenant = $this->createTenant();
        $otherUser = $this->createUser($otherTenant);
        [, , $crossTenantDraft] = $this->approvedDraft([], [], $otherTenant, $otherUser);

        $this->artisan('greplio:prepare-review-reply-publish', [
            '--tenant-id' => $tenant->id,
            '--location-id' => $matchingDraft->location_id,
            '--draft-id' => $matchingDraft->id,
            '--review-id' => $matchingDraft->review_id,
        ])
            ->expectsOutput('checked: 1')
            ->expectsOutput('ready: 1')
            ->expectsOutput('blocked: 0')
            ->assertSuccessful();

        $this->assertSame(ReviewReplyPublishStatus::READY_TO_PUBLISH, $matchingDraft->refresh()->publish_status);
        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $otherDraft->refresh()->publish_status);
        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $crossTenantDraft->refresh()->publish_status);
    }

    public function test_cross_tenant_draft_cannot_be_changed(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $user = $this->createUser($tenant);
        [, , $draft] = $this->approvedDraft([], [], $otherTenant, $this->createUser($otherTenant));

        $this->expectException(AuthorizationException::class);

        app(ReviewReplyPublishPreparationService::class)->markReadyToPublish($draft, $user);
    }

    public function test_provider_capability_says_google_publishing_is_not_configured(): void
    {
        $capability = app(ReviewReplyProviderCapabilityService::class)->capability('google');
        $dataForSeoCapability = app(ReviewReplyProviderCapabilityService::class)->capability('dataforseo');

        $this->assertSame('google', $capability['provider']);
        $this->assertFalse($capability['can_publish']);
        $this->assertSame('missing_oauth_configuration', $capability['reason']);
        $this->assertFalse($dataForSeoCapability['can_publish']);
        $this->assertSame('not_a_reply_publishing_provider', $dataForSeoCapability['reason']);
    }

    public function test_ui_does_not_expose_raw_payloads_prompts_or_secrets(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        $this->assertStringContainsString('Publishing to Google is not enabled yet', $resourceSource);
        $this->assertStringNotContainsString('provider_raw_payloads', $resourceSource);
        $this->assertStringNotContainsString('payload_json', $resourceSource);
        $this->assertStringNotContainsString('api_key', strtolower($resourceSource));
        $this->assertStringNotContainsString('authorization', strtolower($resourceSource));
        $this->assertStringNotContainsString('prompt', strtolower($resourceSource));
    }

    /**
     * @param  array<string, mixed>  $draftAttributes
     * @param  array<string, mixed>  $reviewAttributes
     * @return array{0: Tenant, 1: User, 2: ReviewReplyDraft}
     */
    private function approvedDraft(array $draftAttributes = [], array $reviewAttributes = [], ?Tenant $tenant = null, ?User $user = null): array
    {
        [$tenant, $user, $draft] = $this->draft(array_merge([
            'status' => ReviewReplyDraftStatus::APPROVED,
            'approved_by_user_id' => null,
            'approved_at' => now(),
        ], $draftAttributes), $tenant, $user, $reviewAttributes);

        $draft->update(['approved_by_user_id' => $user->id]);

        return [$tenant, $user, $draft->refresh()];
    }

    /**
     * @param  array<string, mixed>  $draftAttributes
     * @param  array<string, mixed>  $reviewAttributes
     * @return array{0: Tenant, 1: User, 2: ReviewReplyDraft}
     */
    private function draft(array $draftAttributes = [], ?Tenant $tenant = null, ?User $user = null, array $reviewAttributes = []): array
    {
        $tenant ??= $this->createTenant();
        $user ??= $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_answer' => null,
            'owner_reply_text' => null,
            'is_answered' => false,
            'has_owner_answer' => false,
        ], $reviewAttributes));
        $draft = ReviewReplyDraft::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'draft_text' => 'Thank you for sharing your experience with us.',
            'risk_level' => 'none',
        ], $draftAttributes));

        return [$tenant, $user, $draft];
    }
}
