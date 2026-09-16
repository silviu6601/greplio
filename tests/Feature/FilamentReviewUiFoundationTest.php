<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewReportStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages\ListReviewReplyDrafts;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\Pages\ListReviewReportabilityAnalyses;
use App\Filament\Dashboard\Resources\ReviewReportabilityAnalyses\ReviewReportabilityAnalysisResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use ReflectionClass;

class FilamentReviewUiFoundationTest extends FeatureTest
{
    public function test_reviews_table_default_view_is_a_customer_facing_review_inbox(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Downtown Office',
            'formatted_address' => '123 Long Market Street, Suite 400, Austin, TX 78701, USA',
            'city' => 'Austin',
            'postal_code' => '78701',
        ]);
        $newerReviewedAt = now()->subHour();
        $olderReview = Review::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'reviewer_name' => 'Private Reviewer',
            'review_text' => '',
            'rating' => 2,
            'reviewed_at' => now()->subDays(2),
            'is_answered' => true,
            'has_owner_answer' => true,
        ]);
        $newerReview = Review::factory()->create([
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'reviewer_name' => 'Visible Customer',
            'review_text' => 'Newest visible review text.',
            'rating' => 5,
            'reviewed_at' => $newerReviewedAt,
        ]);

        ReviewAnalysisResult::factory()->create([
            'review_id' => $newerReview->id,
            'risk_level' => 'medium',
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $olderReview->id,
            'risk_level' => 'critical',
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $newerReview->id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ]);
        $fullReviewText = 'Newest visible review text with enough extra detail to force a compact preview in the table while keeping the full review available inside the detail workflow for a human reviewer.';
        $fullSuggestedReply = 'Thank you for visiting Downtown Office. We appreciate your detailed feedback about our team and service. We are sharing your comments with the local team, and we will keep refining the customer experience at this location.';
        $reviewPreview = Str::limit(Str::squish($fullReviewText), 160);
        $suggestedReplyPreview = Str::limit(Str::squish($fullSuggestedReply), 160);

        $newerReview->update([
            'review_text' => $fullReviewText,
        ]);

        ReviewReplyDraft::factory()->create([
            'review_id' => $newerReview->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'draft_text' => $fullSuggestedReply,
        ]);

        $this->assertSame(
            '123 Long Market Street, Suite 400, Austin, TX 78701, USA',
            ReviewResource::locationTooltip($location),
        );

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertTableColumnVisible('location.name')
            ->assertTableColumnVisible('rating')
            ->assertTableColumnVisible('review_text')
            ->assertTableColumnVisible('suggested_reply')
            ->assertTableColumnVisible('reviewed_at')
            ->assertTableColumnExists('source')
            ->assertSee('Location')
            ->assertSee('Rating')
            ->assertSee('Review')
            ->assertSee('AI Suggested Reply')
            ->assertDontSee('Reply Status')
            ->assertDontSee('>Report<')
            ->assertSee('Received')
            ->assertDontSee('Source')
            ->assertDontSee('Review Origin')
            ->assertDontSee('Reviewed At')
            ->assertSee('More actions')
            ->assertSee('Needs attention')
            ->assertSee('Reply ready')
            ->assertSee('Answered')
            ->assertSee('All')
            ->assertSee('Downtown Office')
            ->assertSee('Austin 78701')
            ->assertSeeHtml('truncate text-xs text-gray-500 dark:text-gray-400')
            ->assertSeeHtml('tabindex="0"')
            ->assertSee($fullReviewText)
            ->assertSee($fullSuggestedReply)
            ->assertDontSee('No written review')
            ->assertSee($newerReviewedAt->format(config('app.datetime_format')))
            ->assertSee('Visible Customer')
            ->assertSee('5.0 out of 5 stars')
            ->assertDontSee('2.0 out of 5 stars')
            ->assertSee('Review reply')
            ->assertSeeInOrder(['Location', 'Rating', 'Review', 'AI Suggested Reply', 'Received'])
            ->assertSeeInOrder([$fullReviewText, $fullSuggestedReply])
            ->assertDontSee('Private Reviewer')
            ->assertCanNotSeeTableRecords([$olderReview])
            ->assertDontSee('dataforseo')
            ->assertDontSee('DataForSEO')
            ->assertDontSee('Provider')
            ->assertDontSee('Needs approval');

        Http::assertNothingSent();
    }

    public function test_reviews_default_view_shows_actionable_work_and_all_view_restores_everything(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Inbox Test']);
        $answered = Review::factory()->create([
            'location_id' => $location->id,
            'review_text' => 'Already answered review.',
            'rating' => 2,
            'reviewed_at' => now()->subDay(),
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thanks for your feedback.',
        ]);
        $unanswered = Review::factory()->create([
            'location_id' => $location->id,
            'review_text' => 'Needs a reply review.',
            'rating' => 4,
            'reviewed_at' => now()->subHours(2),
        ]);
        ReviewAnalysisResult::factory()->create([
            'review_id' => $unanswered->id,
            'risk_level' => 'low',
            'reply_needed' => true,
            'analyzed_at' => now(),
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertCanSeeTableRecords([$unanswered])
            ->assertCanNotSeeTableRecords([$answered])
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$unanswered, $answered]);
    }

    public function test_reviews_table_columns_badges_and_actions_are_configured_for_default_inbox(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());
        $locationColumnSource = file_get_contents(app_path('Filament/Dashboard/Support/ReviewManagementLocationColumn.php'));

        $this->assertMatchesRegularExpression(
            "/ReviewManagementLocationColumn::make\\(\\).*TextColumn::make\\('rating'\\).*TextColumn::make\\('review_text'\\).*TextColumn::make\\('suggested_reply'\\).*TextColumn::make\\('reviewed_at'\\).*TextColumn::make\\('source'\\).*ActionGroup::make/s",
            $source,
        );

        foreach ([
            "->tooltip(__('The monitored location this item belongs to.'))",
            'formatStateUsing(fn (Model $record): HtmlString => self::render',
            'tabindex="0"',
            'title="',
            'aria-label="',
            'truncate text-xs text-gray-500 dark:text-gray-400',
            'locality',
        ] as $expected) {
            $this->assertStringContainsString($expected, $locationColumnSource);
        }

        foreach ([
            "->label(__('Source'))",
            '->toggleable(isToggledHiddenByDefault: true)',
            "TextColumn::make('reviewed_at')",
            "TextColumn::make('suggested_reply')",
            "->label(__('AI Suggested Reply'))",
            'self::suggestedReplyCellHtml',
            'self::reviewCellHtml',
            'self::ratingCellHtml',
            'line-clamp-3 min-w-0 whitespace-normal break-words text-sm leading-5',
            'Preparing reply',
            'Reply failed · Try again',
            'No reply yet',
            'stackedOnMobile',
            "defaultSort('reviewed_at', 'desc')",
            "->label(__('Received'))",
            'Date the customer review was received.',
            'ActionGroup::make',
            "->label(__('More actions'))",
            "->icon('heroicon-o-ellipsis-vertical')",
            '->iconButton()',
            "->recordAction('readAndReply')",
            "Action::make('readAndReply')",
            "regenerateReplyAction('regenerateReplyFromDetails')",
            "Action::make('view')",
            "copySuggestedReplyAction('copySuggestedReplyFromDetails')",
            "openOriginalReviewAction('openOriginalReviewFromDetails')",
            'DeleteAction::make()',
            'static::canDelete($record)',
            'Greplio never posts for you: read the review, edit the suggested reply if needed, then post it to Google yourself.',
            'Why this reply',
            'Responds to',
            'Review from :reviewer · :location',
            '->slideOver()',
        ] as $expected) {
            $this->assertStringContainsString($expected, $source);
        }

        foreach ([
            "Action::make('viewReportability')",
            'Reportability: possible',
            'Possible policy issue',
            'Human review needed',
            "TextColumn::make('status')",
            "->label(__('Provider'))",
            'View Reply Drafts',
            'Needs approval',
            'No written review',
            "->label(__('Reviewed At'))",
            "Action::make('generateSuggestedReply')",
            "Action::make('blockReply')",
            "Action::make('unblockReply')",
            "Action::make('checkReportability')",
            'Force regenerate AI replies',
            "TextColumn::make('suggested_reply_source')",
            "TextColumn::make('reply_status')",
            "TextColumn::make('provider_slug')",
            'A = AI generated, F = fallback generated, M = manually edited, U = unknown/legacy',
            "->label(__('Reply Source'))",
            "TextColumn::make('reply_needed_display')",
            "TextColumn::make('reviewed_at')\n                    ->label(__('Reviewed At'))\n                    ->dateTime(config('app.datetime_format'))\n                    ->sortable()\n                    ->toggleable(isToggledHiddenByDefault: true)",
        ] as $unexpected) {
            $this->assertStringNotContainsString($unexpected, $source);
        }
    }

    public function test_suggested_reply_source_column_resolves_hidden_diagnostic_labels(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $aiReview = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $aiReview->id,
            'metadata' => ['generation_source' => 'ai'],
        ]);

        $fallbackReview = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $fallbackReview->id,
            'metadata' => ['generation_source' => 'fallback'],
        ]);

        $manualReview = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        $manualDraft = ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $manualReview->id,
            'metadata' => ['generation_source' => 'manual'],
        ]);
        ReviewReplyDraftEvent::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $manualReview->id,
            'review_reply_draft_id' => $manualDraft->id,
            'event_type' => ReviewReplyDraftEventType::DRAFT_EDITED,
        ]);

        $legacyReview = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $legacyReview->id,
            'metadata' => ['ai_attempted' => true],
        ]);

        $this->assertSame('A', ReviewResource::suggestedReplySourceLabel($aiReview));
        $this->assertSame('F', ReviewResource::suggestedReplySourceLabel($fallbackReview));
        $this->assertSame('M', ReviewResource::suggestedReplySourceLabel($manualReview));
        $this->assertSame('U', ReviewResource::suggestedReplySourceLabel($legacyReview));
    }

    public function test_reviews_table_actions_are_available_only_when_useful(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $reviewWithSuggestionAndUrl = Review::factory()->create([
            'location_id' => $location->id,
            'review_text' => 'Review with a suggested reply and original URL.',
            'review_url' => 'https://www.google.com/maps?cid=12345678901234567890',
        ]);
        $reviewWithoutSuggestionOrUrl = Review::factory()->create([
            'location_id' => $location->id,
            'review_text' => '',
            'review_url' => null,
            // Explicit rating so the rating-only copy assertion is deterministic.
            'rating' => 5,
        ]);

        $draft = ReviewReplyDraft::factory()->create([
            'review_id' => $reviewWithSuggestionAndUrl->id,
            'draft_text' => 'Suggested reply ready to copy with the full text preserved for the clipboard action.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->assertTableActionVisible('readAndReply', $reviewWithSuggestionAndUrl)
            ->assertTableActionVisible('readAndReply', $reviewWithoutSuggestionOrUrl)
            ->assertTableActionVisible('view', $reviewWithSuggestionAndUrl)
            ->assertTableActionVisible('view', $reviewWithoutSuggestionOrUrl)
            ->assertTableActionHasUrl('view', ReviewResource::getUrl('view', ['record' => $reviewWithSuggestionAndUrl]), $reviewWithSuggestionAndUrl)
            ->assertTableActionVisible('editSuggestedReply', $reviewWithSuggestionAndUrl)
            ->assertTableActionHidden('editSuggestedReply', $reviewWithoutSuggestionOrUrl)
            ->assertTableActionVisible('copySuggestedReply', $reviewWithSuggestionAndUrl)
            ->assertTableActionHidden('copySuggestedReply', $reviewWithoutSuggestionOrUrl)
            ->assertTableActionVisible('openOriginalReview', $reviewWithSuggestionAndUrl)
            ->assertTableActionHidden('openOriginalReview', $reviewWithoutSuggestionOrUrl)
            ->mountTableAction('readAndReply', $reviewWithSuggestionAndUrl)
            ->assertTableActionDataSet([
                'draft_text' => 'Suggested reply ready to copy with the full text preserved for the clipboard action.',
            ])
            ->assertMountedActionModalSee([
                'Review with a suggested reply and original URL.',
                'Greplio never posts for you: read the review, edit the suggested reply if needed, then post it to Google yourself.',
                'Reply Status',
            ])
            ->setTableActionData([
                'draft_text' => 'Edited suggested reply saved from the merged Reviews table.',
            ])
            ->callMountedTableAction()
            ->assertNotified('Suggested reply saved. Review it before posting manually.')
            ->mountTableAction('readAndReply', $reviewWithoutSuggestionOrUrl)
            ->assertMountedActionModalSee([
                '5-star rating · No written comment',
                'Full review text',
            ])
            ->assertMountedActionModalDontSee('Needs approval')
            ->unmountTableAction()
            ->callTableAction('copySuggestedReply', $reviewWithSuggestionAndUrl)
            ->assertNotified('Suggested reply copied. Review it before posting manually.')
            ->assertSee('5-star rating · No written comment')
            ->assertDontSee('No written review')
            ->assertDontSee('Needs approval');

        $this->assertSame(
            'Edited suggested reply saved from the merged Reviews table.',
            $draft->refresh()->draft_text,
        );

        Http::assertNothingSent();
    }

    public function test_review_view_page_uses_merged_review_and_suggested_reply_wording(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'South Office',
            'city' => 'Denver',
            'postal_code' => '80202',
        ]);
        $review = Review::factory()->create([
            'location_id' => $location->id,
            'reviewer_name' => 'Visible Reviewer',
            'review_text' => 'Full review text appears on the review view page.',
            'owner_reply_text' => 'Owner reply already posted manually.',
            'review_url' => 'https://www.google.com/maps?cid=12345678901234567890',
            'provider_slug' => 'dataforseo',
            'rating' => 4,
            'is_answered' => true,
            'has_owner_answer' => true,
            'sentiment' => 'positive',
            'reviewed_at' => now()->subDay()->setTime(8, 15),
        ]);

        ReviewAnalysisResult::factory()->create([
            'review_id' => $review->id,
            'risk_level' => 'medium',
            'reply_needed' => false,
            'analyzed_at' => now()->subHour(),
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::NOT_REPORTABLE,
        ]);
        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::NEEDS_APPROVAL,
            'publish_status' => ReviewReplyPublishStatus::PUBLISH_BLOCKED,
            'draft_text' => 'Suggested reply shown on the merged review page.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ViewReview::class, ['record' => $review->id])
            ->assertSee('Location')
            ->assertSee('South Office Denver 80202')
            ->assertSee('Rating')
            ->assertSee('4/5')
            ->assertSee('Reviewer')
            ->assertSee('Visible Reviewer')
            ->assertSee('Received')
            ->assertSee('Review Origin')
            ->assertSee('Google')
            ->assertSee('Original Review Link')
            ->assertSee('Answered')
            ->assertSee('Owner Reply')
            ->assertSee('Owner reply already posted manually.')
            ->assertSee('Suggested Reply')
            ->assertSee('Suggested reply shown on the merged review page.')
            ->assertSee('Reply Status')
            ->assertSee('Answered')
            ->assertSee('Reportability Status')
            ->assertSee('Not reportable')
            ->assertSee('Risk')
            ->assertSee('Medium')
            ->assertSee('Sentiment')
            ->assertSee('Positive')
            ->assertSee('Analyzed At')
            ->assertSee('Full review text appears on the review view page.')
            ->assertActionVisible('editSuggestedReply')
            ->assertActionVisible('copySuggestedReply')
            ->assertActionVisible('openOriginalReview')
            ->assertDontSee('Draft')
            ->assertDontSee('Needs approval')
            ->assertDontSee('No written review')
            ->assertDontSee('Review Date')
            ->assertDontSee('Reviewed At')
            ->assertDontSee('Published / Blocked State')
            ->assertDontSee('raw_payload')
            ->assertDontSee('DataForSEO');

        Http::assertNothingSent();
    }

    public function test_review_resource_query_is_tenant_scoped_for_ui(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantAReview = $this->createReviewForTenant($tenantA);
        $tenantBReview = $this->createReviewForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $reviewIds = ReviewResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($reviewIds->contains($tenantAReview->id));
        $this->assertFalse($reviewIds->contains($tenantBReview->id));
    }

    public function test_risk_alert_resource_query_is_tenant_scoped(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantAAlert = $this->createRiskAlertForTenant($tenantA);
        $tenantBAlert = $this->createRiskAlertForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $alertIds = ReviewRiskAlertResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($alertIds->contains($tenantAAlert->id));
        $this->assertFalse($alertIds->contains($tenantBAlert->id));
    }

    public function test_reply_draft_resource_query_is_tenant_scoped(): void
    {
        [$tenantA, $tenantB, $user] = $this->createTenantIsolationFixture([
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        $tenantADraft = $this->createReplyDraftForTenant($tenantA);
        $tenantBDraft = $this->createReplyDraftForTenant($tenantB);

        $this->actingAs($user);
        $this->setDashboardTenant($tenantA);

        $draftIds = ReviewReplyDraftResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($draftIds->contains($tenantADraft->id));
        $this->assertFalse($draftIds->contains($tenantBDraft->id));
    }

    public function test_reply_draft_resource_actions_update_statuses_without_publishing(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $draft = $this->createReplyDraftForTenant($tenant);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('approve', $draft);

        $this->assertSame(ReviewReplyDraftStatus::APPROVED, $draft->refresh()->status);
        $this->assertSame($user->id, $draft->approved_by_user_id);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('needsApproval', $draft);

        $this->assertSame(ReviewReplyDraftStatus::NEEDS_APPROVAL, $draft->refresh()->status);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('reject', $draft, [
                'rejection_reason' => 'Needs a more specific response.',
            ]);

        $this->assertSame(ReviewReplyDraftStatus::REJECTED, $draft->refresh()->status);
        $this->assertSame('Needs a more specific response.', $draft->rejection_reason);

        Livewire::test(ListReviewReplyDrafts::class)
            ->callTableAction('reset', $draft);

        $this->assertSame(ReviewReplyDraftStatus::DRAFT, $draft->refresh()->status);

        Http::assertNothingSent();
    }

    public function test_review_management_resources_have_clear_default_tables_navigation_and_grouped_actions(): void
    {
        $reviewsSource = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());
        $replyDraftsSource = file_get_contents((new ReflectionClass(ReviewReplyDraftResource::class))->getFileName());
        $riskAlertsSource = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());
        $reportabilitySource = file_get_contents((new ReflectionClass(ReviewReportabilityAnalysisResource::class))->getFileName());

        $this->assertMatchesRegularExpression('/ReviewResource.*navigationSort = 10/s', $reviewsSource);
        $this->assertMatchesRegularExpression('/ReviewReplyDraftResource.*navigationSort = 20/s', $replyDraftsSource);
        $this->assertMatchesRegularExpression('/ReviewRiskAlertResource.*navigationSort = 30/s', $riskAlertsSource);
        $this->assertMatchesRegularExpression('/ReviewReportabilityAnalysisResource.*navigationSort = 40/s', $reportabilitySource);

        $this->assertStringContainsString('protected static bool $shouldRegisterNavigation = false;', $replyDraftsSource);
        // Step 24A.1 — customer navigation language: the page itself explains
        // AI reply assistance, so the nav item is simply "Reviews".
        $this->assertStringContainsString('Reviews', ReviewResource::getNavigationLabel());
        $this->assertStringContainsString('Reportable Reviews', ReviewReportabilityAnalysisResource::getNavigationLabel());
        $this->assertStringContainsString('Risk Alerts', ReviewRiskAlertResource::getNavigationLabel());
        $this->assertSame([
            'Reviews',
            'Reportable Reviews',
            'Risk Alerts',
        ], [
            ReviewResource::getNavigationLabel(),
            ReviewReportabilityAnalysisResource::getNavigationLabel(),
            ReviewRiskAlertResource::getNavigationLabel(),
        ]);
        $this->assertSame('Reputation', ReviewResource::getNavigationGroup());
        $this->assertSame('Reputation', ReviewReportabilityAnalysisResource::getNavigationGroup());
        $this->assertSame('Reputation', ReviewRiskAlertResource::getNavigationGroup());
        $this->assertStringNotContainsString('Reply Drafts', implode(' ', [
            ReviewResource::getNavigationLabel(),
            ReviewReportabilityAnalysisResource::getNavigationLabel(),
            ReviewRiskAlertResource::getNavigationLabel(),
        ]));
        $this->assertSame('Reviews & A.I. Suggested Replies', (new ListReviews)->getTitle());

        $this->assertMatchesRegularExpression("/ReviewManagementLocationColumn::make\\(\\).*TextColumn::make\\('rating'\\).*TextColumn::make\\('review_text'\\).*TextColumn::make\\('suggested_reply'\\).*TextColumn::make\\('reviewed_at'\\).*TextColumn::make\\('source'\\).*ActionGroup::make/s", $reviewsSource);
        $this->assertStringContainsString("Review customer feedback, edit Greplio's suggested reply, and post to Google when ready.", file_get_contents(app_path('Filament/Dashboard/Resources/Reviews/Pages/ListReviews.php')));
        $this->assertStringNotContainsString('SEO-optimized drafts', file_get_contents(app_path('Filament/Dashboard/Resources/Reviews/ReviewResource.php')));
        // Step 25C.1 — the reply queue is expressed once, as status tabs.
        $listSource = file_get_contents(app_path('Filament/Dashboard/Resources/Reviews/Pages/ListReviews.php'));
        $this->assertStringContainsString("Tab::make(__('Needs attention'))", $listSource);
        $this->assertStringContainsString("Tab::make(__('Reply ready'))", $listSource);
        $this->assertStringContainsString("Tab::make(__('Answered'))", $listSource);
        $this->assertStringContainsString("Tab::make(__('All'))", $listSource);
        $this->assertStringNotContainsString('ReviewManagerWidget', $listSource);
        $this->assertStringNotContainsString('reply_status', $listSource);
        $this->assertStringContainsString('Ready', $reviewsSource);
        $this->assertStringContainsString('Needs reply', $reviewsSource);
        $this->assertStringContainsString('Blocked', $reviewsSource);
        $this->assertStringContainsString('Published', $reviewsSource);
        $this->assertStringContainsString('Not needed', $reviewsSource);
        $this->assertStringNotContainsString('Needs approval', $reviewsSource);
        $this->assertStringContainsString('Rating only', $reviewsSource);
        $this->assertStringContainsString("Action::make('view')", $reviewsSource);
        $this->assertStringContainsString("->recordAction('readAndReply')", $reviewsSource);
        $this->assertStringContainsString('copySuggestedReplyBrowserHandler($record)', $reviewsSource);

        $this->assertMatchesRegularExpression("/ReviewManagementLocationColumn::make\\(\\).*TextColumn::make\\('review\\.rating'\\).*TextColumn::make\\('review\\.review_text'\\).*TextColumn::make\\('draft_text'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('review\\.reviewed_at'\\).*ActionGroup::make/s", $replyDraftsSource);
        $this->assertStringContainsString('No written review', $replyDraftsSource);
        $this->assertStringContainsString('Shows the current review state for this AI-assisted suggested reply.', $replyDraftsSource);
        $this->assertStringNotContainsString('Needs approval', $replyDraftsSource);
        $this->assertStringContainsString('Ready', $replyDraftsSource);
        $this->assertStringContainsString('Reviewed', $replyDraftsSource);
        $this->assertStringContainsString('Needs edit', $replyDraftsSource);
        $this->assertStringContainsString("->label(__('Actions'))", $replyDraftsSource);
        $this->assertStringContainsString('Delete Suggested Reply', $replyDraftsSource);

        $this->assertMatchesRegularExpression("/ReviewManagementLocationColumn::make\\(\\).*TextColumn::make\\('review\\.review_text'\\).*TextColumn::make\\('category'\\).*TextColumn::make\\('severity'\\).*TextColumn::make\\('matched_keyword'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('created_at'\\).*TextColumn::make\\('review\\.reviewed_at'\\).*ActionGroup::make/s", $riskAlertsSource);
        $this->assertStringContainsString("Action::make('viewAlertDetails')", $riskAlertsSource);
        $this->assertStringContainsString('line-clamp-2 max-w-[24rem]', $riskAlertsSource);
        $this->assertStringContainsString('Risk alert · :location', $riskAlertsSource);
        $this->assertStringContainsString('Rating only', $riskAlertsSource);
        $this->assertStringContainsString('Severity estimates how urgently this issue may need attention.', $riskAlertsSource);
        $this->assertStringContainsString('Brand risk', $riskAlertsSource);
        $this->assertStringContainsString('Compliance concern', $riskAlertsSource);
        $this->assertStringContainsString('Keyword match', $riskAlertsSource);
        $this->assertStringContainsString("Action::make('openOriginalReview')", $riskAlertsSource);
        $this->assertStringNotContainsString("Action::make('viewReplyDrafts')", $riskAlertsSource);
        $this->assertStringContainsString("->label(__('Actions'))", $riskAlertsSource);

        $this->assertMatchesRegularExpression("/ReviewManagementLocationColumn::make\\(\\).*TextColumn::make\\('rating'\\).*TextColumn::make\\('review\\.review_text'\\).*TextColumn::make\\('status'\\).*TextColumn::make\\('recommended_policy_category'\\).*TextColumn::make\\('report_success_chance'\\).*TextColumn::make\\('recommended_google_reason'\\).*TextColumn::make\\('report_status'\\).*TextColumn::make\\('review\\.reviewed_at'\\).*ActionGroup::make/s", $reportabilitySource);
        $this->assertStringContainsString("->label(__('Report Status'))", $reportabilitySource);
        $this->assertStringContainsString('Google Report Category', $reportabilitySource);
        $this->assertStringContainsString('Category Description', $reportabilitySource);
        $this->assertStringContainsString('Report chance', $reportabilitySource);
        $this->assertStringContainsString('Manual Status', $reportabilitySource);
        $this->assertStringContainsString('Tracks whether your team has reported or resolved this item.', $reportabilitySource);
        $this->assertStringContainsString('Report now', $reportabilitySource);
        $this->assertStringContainsString('Inspect before reporting', $reportabilitySource);
        $this->assertStringContainsString('Inspect', $reportabilitySource);
        $this->assertStringContainsString('Not reported', $reportabilitySource);
        $this->assertStringContainsString('Needs follow-up', $reportabilitySource);
        $this->assertStringContainsString('reportStatusColor', $reportabilitySource);
        $this->assertStringContainsString('markRemovedResolvedAction', $reportabilitySource);
        $this->assertStringContainsString('Dismiss / resolved', $reportabilitySource);
        $this->assertStringContainsString("->label(__('Actions'))", $reportabilitySource);
        $this->assertStringContainsString('toggleable(isToggledHiddenByDefault: true)', $reportabilitySource);
    }

    public function test_review_management_navigation_badges_are_removed_in_favor_of_the_dashboard(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'is_answered' => false,
            'rating' => 1,
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'report_status' => ReviewReportStatus::NOT_REPORTED,
            'manually_reported_at' => null,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // Step 24A.1 — the Dashboard status hero is the single attention
        // surface. The underlying work still exists and is unchanged; the
        // sidebar no longer renders competing attention counters.
        $this->assertNull(ReviewResource::getNavigationBadge());
        $this->assertNull(ReviewReportabilityAnalysisResource::getNavigationBadge());
        $this->assertNull(ReviewRiskAlertResource::getNavigationBadge());
        $this->assertDatabaseHas('review_risk_alerts', ['review_id' => $review->id, 'status' => ReviewRiskAlertStatus::OPEN]);
    }

    public function test_review_management_related_tables_show_location_address_and_review_date_before_actions(): void
    {
        Http::fake();

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'North Clinic',
            'formatted_address' => '987 Long Patient Avenue, Floor 6, Chicago, IL 60601, USA',
            'city' => 'Chicago',
            'postal_code' => '60601',
        ]);
        $reviewedAt = now()->subDays(4)->setTime(9, 30);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'A review that appears across review management tables.',
            'reviewed_at' => $reviewedAt,
        ]);

        ReviewReplyDraft::factory()->create(['review_id' => $review->id]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'review_id' => $review->id,
            'rating' => 1,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        foreach ([ListReviewReplyDrafts::class, ListReviewRiskAlerts::class, ListReviewReportabilityAnalyses::class] as $listPage) {
            $dateLabel = $listPage === ListReviewReportabilityAnalyses::class ? 'Received' : 'Reviewed At';

            Livewire::test($listPage)
                ->assertSee('North Clinic')
                ->assertSee('Chicago 60601')
                ->assertDontSee('987 Long Patient Avenue, Floor 6, Chicago, IL 60601, USA')
                ->assertSeeHtml('truncate text-xs text-gray-500 dark:text-gray-400')
                ->assertSeeHtml('tabindex="0"')
                ->assertSee($dateLabel)
                ->assertSee($reviewedAt->format(config('app.datetime_format')))
                ->assertSeeInOrder([$dateLabel, 'Actions'])
                ->assertDontSee('DataForSEO')
                ->assertDontSee('Provider');
        }

        Http::assertNothingSent();
    }

    private function createTenantIsolationFixture(array $tenantPermissions): array
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA, $tenantPermissions);

        return [$tenantA, $tenantB, $user];
    }

    private function createReviewForTenant($tenant): Review
    {
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        return Review::factory()->create([
            'location_id' => $location->id,
            'risk_score' => 25,
        ]);
    }

    private function createRiskAlertForTenant($tenant): ReviewRiskAlert
    {
        $review = $this->createReviewForTenant($tenant);

        return ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
    }

    private function createReplyDraftForTenant($tenant): ReviewReplyDraft
    {
        $review = $this->createReviewForTenant($tenant);

        return ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'status' => ReviewReplyDraftStatus::DRAFT,
        ]);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
