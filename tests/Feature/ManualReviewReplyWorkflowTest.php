<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewOriginalUrlService;
use App\Services\Greplio\ReviewReplyDraftService;
use App\Services\Greplio\ReviewReplyManualPublishService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use ReflectionClass;

class ManualReviewReplyWorkflowTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_safe_review_url_helper_accepts_google_https_review_url(): void
    {
        $review = Review::factory()->create([
            'review_url' => 'https://www.google.com/maps/contrib/123/reviews',
        ]);

        $this->assertSame(
            'https://www.google.com/maps/contrib/123/reviews',
            app(ReviewOriginalUrlService::class)->safeUrlForReview($review),
        );
    }

    public function test_safe_review_url_helper_rejects_unsafe_urls(): void
    {
        $service = app(ReviewOriginalUrlService::class);

        foreach ([
            'http://www.google.com/maps/contrib/123/reviews',
            'javascript:alert(1)',
            'https://evil.example/review',
            'https://profiles.example/private',
        ] as $url) {
            $review = Review::factory()->create([
                'review_url' => $url,
            ]);

            $this->assertNull($service->safeUrlForReview($review));
        }
    }

    public function test_safe_review_url_helper_falls_back_to_google_maps_business_url(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => null,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_url' => null,
        ]);
        ExternalLocationIdentity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'google',
            'cid' => '12345678901234567890',
            'place_id' => null,
            'maps_url' => null,
            'metadata' => [],
        ]);

        $this->assertSame(
            'https://www.google.com/maps?cid=12345678901234567890',
            app(ReviewOriginalUrlService::class)->safeUrlForReview($review),
        );
    }

    public function test_reviews_ui_does_not_expose_profile_urls_images_or_raw_payloads(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertStringContainsString('Open Original Review', $source);
        $this->assertStringContainsString('View Reply Drafts', $source);
        $this->assertStringNotContainsString('reviewer_profile_url', $source);
        $this->assertStringNotContainsString('reviewer_profile_image_url', $source);
        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
    }

    public function test_reply_draft_full_text_is_available_in_modal_source(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        $this->assertStringContainsString('View Full Draft', $source);
        $this->assertStringContainsString('Reply Draft', $source);
        $this->assertStringContainsString('Manual Steps', $source);
        $this->assertStringNotContainsString('Copyable Draft', $source);
        $this->assertStringNotContainsString('copyableState', $source);
        $this->assertStringContainsString('Draft copied. Open the original review and paste it manually.', $source);
        $this->assertStringContainsString('Greplio does not post this reply to Google. You stay in control.', $source);
    }

    public function test_manual_steps_are_rendered_as_separate_readable_steps(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        $this->assertStringContainsString('1. Copy the approved draft.', $source);
        $this->assertStringContainsString('2. Open the original review in Google.', $source);
        $this->assertStringContainsString('3. Paste the reply manually.', $source);
        $this->assertStringContainsString('4. Return to Greplio and mark it manually published.', $source);
        $this->assertStringNotContainsString('1. Copy the draft. 2. Open the original review.', $source);
    }

    public function test_reply_draft_row_actions_are_prominent_and_iconed(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        foreach ([
            'viewFullDraft',
            'copyDraft',
            'openOriginalReview',
            'editDraft',
            'markManuallyPublished',
            'ActionGroup::make',
            'heroicon-o-eye',
            'heroicon-o-clipboard-document',
            'heroicon-o-arrow-top-right-on-square',
            'heroicon-o-pencil-square',
            'heroicon-o-check-circle',
            'copyDraftFromManualReply',
            'openOriginalReviewFromManualReply',
            'editDraftFromManualReply',
            'markManuallyPublishedFromManualReply',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }
    }

    public function test_source_column_is_hidden_by_default(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        $this->assertStringContainsString("TextColumn::make('source')", $source);
        $this->assertStringContainsString("TextColumn::make('updated_at')", $source);
        $this->assertStringContainsString("TextColumn::make('created_at')", $source);
        $this->assertStringContainsString('toggleable(isToggledHiddenByDefault: true)', $source);
    }

    public function test_leading_and_trailing_kebab_menus_are_compact_and_consistent(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());
        $menuSource = file_get_contents(resource_path('views/filament/dashboard/review-reply-drafts/quick-actions.blade.php'));

        $this->assertStringContainsString("ViewColumn::make('quick_actions')", $resourceSource);
        $this->assertStringContainsString("->view('filament.dashboard.review-reply-drafts.quick-actions')", $resourceSource);
        $this->assertStringNotContainsString('RecordActionsPosition::BeforeColumns', $resourceSource);

        $this->assertStringContainsString('data-reply-draft-leading-menu', $menuSource);
        $this->assertStringContainsString('<x-filament::dropdown', $menuSource);
        $this->assertStringContainsString('<x-filament::icon-button', $menuSource);
        $this->assertStringContainsString('icon="heroicon-o-ellipsis-vertical"', $menuSource);
        $this->assertStringContainsString('label="{{ __(\'Reply draft quick actions\') }}"', $menuSource);
        $this->assertStringContainsString('leadingQuickActionItems($record)', $menuSource);

        $this->assertStringContainsString("mountTableAction('{{ \$item['name'] }}'", $menuSource);

        $this->assertStringContainsString('<x-filament::dropdown.list.item', $menuSource);
        $this->assertStringContainsString('window.greplioCopyReviewReplyDraft', $menuSource);
        $this->assertStringContainsString('Select the text and press Ctrl+C / Cmd+C', $menuSource);

        $this->assertStringContainsString('...self::primaryRowActions()', $resourceSource);
        $this->assertStringContainsString('self::secondaryRowActionGroup()', $resourceSource);
        $this->assertStringContainsString('private static function primaryRowActions(): array', $resourceSource);
        $this->assertStringContainsString('private static function secondaryRowActionGroup(): ActionGroup', $resourceSource);
        $this->assertStringContainsString('private static function secondaryRowActions(): array', $resourceSource);
        $this->assertStringContainsString('->icon(\'heroicon-o-ellipsis-vertical\')', $resourceSource);
        $this->assertStringContainsString('->iconButton()', $resourceSource);
        $this->assertStringNotContainsString("->recordActions([\n                Action::make", $resourceSource);

        foreach ([
            'self::viewFullDraftAction()',
            "self::copyDraftAction('copyDraft')",
            'self::openOriginalReviewAction()',
            'self::editDraftAction()',
        ] as $expected) {
            $this->assertStringContainsString($expected, $resourceSource);
        }

        $this->assertStringContainsString("Action::make('viewFullDraft')", $resourceSource);
        $this->assertStringContainsString('private static function copyDraftAction(string $name): Action', $resourceSource);
        $this->assertStringContainsString("Action::make('openOriginalReview')", $resourceSource);
        $this->assertStringContainsString("Action::make('editDraft')", $resourceSource);
        $this->assertStringContainsString("Action::make('markManuallyPublished')", $resourceSource);
        $this->assertStringContainsString("Action::make('markReadyToPublish')", $resourceSource);
        $this->assertStringContainsString("Action::make('unmarkReadyToPublish')", $resourceSource);
        $this->assertStringContainsString("Action::make('blockPublish')", $resourceSource);
        $this->assertStringContainsString("Action::make('needsChanges')", $resourceSource);
        $this->assertStringContainsString("Action::make('regenerate')", $resourceSource);
        $this->assertStringContainsString("Action::make('archive')", $resourceSource);
        $this->assertStringContainsString("Action::make('viewEventHistory')", $resourceSource);
    }

    public function test_bulk_actions_are_available_for_manual_workflow(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        foreach ([
            'BulkActionGroup::make',
            'bulkMarkReadyToPublish',
            'bulkMarkManuallyPublished',
            'bulkNeedsChanges',
            'bulkArchive',
            'ReviewReplyPublishPreparationService::class',
            'ReviewReplyManualPublishService::class',
            'Confirm these replies were already pasted manually in Google. Greplio will only mark them as published locally.',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }
    }

    public function test_copy_draft_action_creates_safe_event(): void
    {
        [, $user, $draft] = $this->approvedDraft([
            'draft_text' => 'Thank you for sharing your experience.',
        ], [
            'review_url' => 'https://www.google.com/maps/contrib/123/reviews',
            'raw_payload' => ['Authorization' => 'Bearer secret'],
        ]);

        app(ReviewReplyManualPublishService::class)->markCopied($draft, $user);

        $event = ReviewReplyDraftEvent::query()->where('review_reply_draft_id', $draft->id)->first();

        $this->assertSame(ReviewReplyDraftEventType::DRAFT_COPIED, $event->event_type);
        $this->assertTrue($event->metadata['has_original_review_url']);
        $this->assertSame('manual', $event->metadata['method']);
        $this->assertStringNotContainsString('google.com', json_encode($event->metadata, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Bearer secret', json_encode($event->metadata, JSON_THROW_ON_ERROR));
    }

    public function test_open_original_review_link_uses_new_tab_and_noopener_noreferrer(): void
    {
        $reviewSource = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());
        $draftSource = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());
        $source = $reviewSource.$draftSource;

        $this->assertStringContainsString('openUrlInNewTab', $source);
        $this->assertStringContainsString('noopener noreferrer', $source);
    }

    public function test_unsafe_review_url_does_not_render_as_external_link(): void
    {
        $review = Review::factory()->create([
            'review_url' => 'https://evil.example/review',
        ]);

        $this->assertNull(app(ReviewOriginalUrlService::class)->safeUrlForReview($review));
    }

    public function test_edit_draft_records_event_and_resets_ready_publish_status(): void
    {
        [$tenant, $user, $draft] = $this->approvedDraft([
            'publish_status' => ReviewReplyPublishStatus::READY_TO_PUBLISH,
            'approved_for_publish_at' => now(),
            'approved_for_publish_by' => null,
        ]);

        app(ReviewReplyDraftService::class)->updateDraftText($draft, $user, $tenant, 'Updated manual reply draft.');

        $draft->refresh();

        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $draft->publish_status);
        $this->assertSame(ReviewReplyDraftEventType::DRAFT_EDITED, ReviewReplyDraftEvent::query()
            ->where('review_reply_draft_id', $draft->id)
            ->latest('id')
            ->value('event_type'));
    }

    public function test_view_full_draft_uses_updated_draft_text_after_edit(): void
    {
        [$tenant, $user, $draft] = $this->approvedDraft([
            'draft_text' => 'Old draft text.',
        ]);

        app(ReviewReplyDraftService::class)->updateDraftText($draft, $user, $tenant, 'Updated draft text for manual reply.');

        $this->assertSame('Updated draft text for manual reply.', $draft->refresh()->draft_text);
    }

    public function test_manual_publish_sets_publish_fields(): void
    {
        [, $user, $draft] = $this->approvedDraft([], [
            'review_url' => 'https://www.google.com/maps/contrib/123/reviews',
        ]);

        $draft = app(ReviewReplyManualPublishService::class)->markManuallyPublished($draft, $user);

        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $draft->publish_status);
        $this->assertNotNull($draft->published_at);
        $this->assertSame($user->id, $draft->published_by);
        $this->assertSame('manual', $draft->external_publish_reference);
        $this->assertSame('manual', $draft->publish_metadata['method']);
        $this->assertTrue($draft->publish_metadata['original_review_url_present']);
        $this->assertFalse($draft->publish_metadata['external_publish_attempted']);
    }

    public function test_manual_publish_creates_event(): void
    {
        [, $user, $draft] = $this->approvedDraft();

        app(ReviewReplyManualPublishService::class)->markManuallyPublished($draft, $user);

        $event = ReviewReplyDraftEvent::query()
            ->where('review_reply_draft_id', $draft->id)
            ->where('event_type', ReviewReplyDraftEventType::MANUALLY_PUBLISHED)
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('manual', $event->metadata['method']);
        $this->assertArrayHasKey('has_original_review_url', $event->metadata);
    }

    public function test_manual_publish_confirmation_text_says_greplio_does_not_post_to_google(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());

        $this->assertStringContainsString('Confirm you already pasted this reply manually in Google. Greplio will only mark it as published locally.', $source);
    }

    public function test_unapproved_draft_cannot_be_manually_published_unless_forced(): void
    {
        [, $user, $draft] = $this->draft([
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
        ]);
        $service = app(ReviewReplyManualPublishService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->markManuallyPublished($draft, $user);
    }

    public function test_unapproved_draft_can_be_manually_published_when_forced(): void
    {
        [, $user, $draft] = $this->draft([
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'approved_at' => now(),
        ]);
        $draft->update(['approved_by_user_id' => $user->id]);

        $draft = app(ReviewReplyManualPublishService::class)->markManuallyPublished($draft, $user, ['force' => true]);

        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $draft->publish_status);
    }

    public function test_rejected_or_archived_draft_cannot_be_manually_published(): void
    {
        [, $user, $rejectedDraft] = $this->draft([
            'status' => ReviewReplyDraftStatus::REJECTED,
        ]);
        [, , $archivedDraft] = $this->draft([
            'status' => ReviewReplyDraftStatus::ARCHIVED,
        ], $rejectedDraft->tenant, $user);
        $service = app(ReviewReplyManualPublishService::class);

        try {
            $service->markManuallyPublished($rejectedDraft, $user, ['force' => true]);
            $this->fail('Rejected draft was manually published.');
        } catch (InvalidArgumentException) {
            $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $rejectedDraft->refresh()->publish_status);
        }

        $this->expectException(InvalidArgumentException::class);
        $service->markManuallyPublished($archivedDraft, $user, ['force' => true]);
    }

    public function test_command_dry_run_writes_nothing(): void
    {
        [$tenant, , $draft] = $this->approvedDraft();

        $this->artisan('greplio:mark-review-reply-manually-published', [
            '--tenant-id' => $tenant->id,
            '--draft-id' => $draft->id,
            '--dry-run' => true,
        ])
            ->expectsOutput('draft_id: '.$draft->id)
            ->expectsOutput('review_id: '.$draft->review_id)
            ->expectsOutput('status: dry_run')
            ->expectsOutput('publish_status: not_ready')
            ->assertSuccessful();

        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $draft->refresh()->publish_status);
        $this->assertSame(0, ReviewReplyDraftEvent::query()->where('review_reply_draft_id', $draft->id)->count());
    }

    public function test_command_respects_tenant_and_draft_review_filters(): void
    {
        [$tenant, , $matchingDraft] = $this->approvedDraft();
        [, , $otherDraft] = $this->approvedDraft([], [], $tenant);
        [$otherTenant, , $crossTenantDraft] = $this->approvedDraft();

        $this->artisan('greplio:mark-review-reply-manually-published', [
            '--tenant-id' => $tenant->id,
            '--draft-id' => $matchingDraft->id,
            '--review-id' => $matchingDraft->review_id,
        ])
            ->expectsOutput('draft_id: '.$matchingDraft->id)
            ->expectsOutput('status: marked')
            ->expectsOutput('external_publish_attempted: no')
            ->assertSuccessful();

        $this->assertNotSame($tenant->id, $otherTenant->id);
        $this->assertSame(ReviewReplyPublishStatus::PUBLISHED, $matchingDraft->refresh()->publish_status);
        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $otherDraft->refresh()->publish_status);
        $this->assertSame(ReviewReplyPublishStatus::NOT_READY, $crossTenantDraft->refresh()->publish_status);
    }

    public function test_cross_tenant_draft_cannot_be_marked_published(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        [, , $draft] = $this->approvedDraft();

        $this->expectException(AuthorizationException::class);

        app(ReviewReplyManualPublishService::class)->markManuallyPublished($draft, $user);
    }

    public function test_ui_does_not_expose_secrets_profile_urls_images_or_raw_payloads(): void
    {
        $reviewSource = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());
        $draftSource = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());
        $source = $reviewSource.$draftSource;

        $this->assertStringNotContainsString('profile_url', $source);
        $this->assertStringNotContainsString('profile_image_url', $source);
        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
        $this->assertStringNotContainsString('api_key', strtolower($source));
        $this->assertStringNotContainsString('authorization', strtolower($source));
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
            'review_url' => null,
            'reviewer_profile_url' => 'https://profiles.example/private',
            'reviewer_profile_image_url' => 'https://images.example/private.jpg',
            'raw_payload' => ['secret' => 'hidden'],
        ], $reviewAttributes));
        $draft = ReviewReplyDraft::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::PENDING_REVIEW,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'draft_text' => 'Thank you for sharing your experience with us.',
            'risk_level' => 'none',
        ], $draftAttributes));

        return [$tenant, $user, $draft];
    }
}
