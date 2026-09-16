<?php

namespace Tests\Feature;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Reviews\Pages\ListReviews;
use App\Filament\Dashboard\Resources\Reviews\Pages\ViewReview;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\BundleSocial\BundleReviewReplyPublisher;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery;
use ReflectionClass;

class ReviewsFlagshipUxStep25C1Test extends FeatureTest
{
    public function test_default_table_shows_only_the_core_customer_columns(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Downtown Office');
        $review = $this->review($tenant, $location, [
            'reviewer_name' => 'Visible Reviewer',
            'review_text' => 'Great service and friendly staff.',
            'rating' => 5,
        ]);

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
            ->assertSee('Received')
            ->assertSee('Visible Reviewer')
            ->assertSee('Great service and friendly staff.')
            ->assertDontSee('Review Origin')
            ->assertDontSee('Reply Source')
            ->assertDontSee('>Reply Status<')
            ->assertDontSee('A = AI generated')
            ->assertDontSee('Report')
            ->assertDontSee('Risky')
            ->assertDontSee('Sentiment')
            ->assertDontSee('Analyzed At')
            ->assertDontSee('dataforseo')
            ->assertSeeInOrder(['Location', 'Rating', 'Review', 'AI Suggested Reply', 'Received']);

        $source = file_get_contents((new ReflectionClass(ReviewResource::class))->getFileName());

        $this->assertStringNotContainsString("TextColumn::make('suggested_reply_source')", $source);
        $this->assertStringNotContainsString("TextColumn::make('provider_slug')", $source);
        $this->assertStringNotContainsString('A = AI generated', $source);
        $this->assertStringNotContainsString("TextColumn::make('reply_status')", $source);
        $this->assertStringContainsString("TextColumn::make('source')", $source);
        $this->assertMatchesRegularExpression(
            "/TextColumn::make\\('source'\\)[\\s\\S]*?->toggleable\\(isToggledHiddenByDefault: true\\)/",
            $source,
        );

        Http::assertNothingSent();
    }

    public function test_review_cell_shows_reviewer_with_stars_and_rating_only_copy(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Exchange');

        $this->review($tenant, $location, [
            'reviewer_name' => 'Maria Popescu',
            'review_text' => 'Lovely view and attentive service all evening.',
            'rating' => 4,
        ]);
        $this->review($tenant, $location, [
            'reviewer_name' => 'Silent Guest',
            'review_text' => '',
            'rating' => 5,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertSee('Maria Popescu')
            ->assertSee('Lovely view and attentive service all evening.')
            ->assertSee('Silent Guest')
            ->assertSee('5-star rating · No written comment')
            ->assertSee('4.0 out of 5 stars')
            ->assertSee('5.0 out of 5 stars')
            ->assertSee('★★★★')
            ->assertDontSee('Rating only');

        Http::assertNothingSent();
    }

    public function test_location_filter_uses_canonical_ids_and_never_leaks_other_locations(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $roofTop = $this->location($tenant, 'RoofTop at Exchange Place');
        $rooftopBars = $this->location($tenant, 'Rooftop Bars NYC');

        // Both locations carry prepared replies, which is exactly the state the
        // shipped DEV screenshot showed leaking across the location filter.
        $expected = $this->review($tenant, $roofTop, [
            'reviewer_name' => 'Exchange Guest',
            'review_text' => 'Exchange Place review body.',
            'rating' => 5,
        ]);
        $this->draft($tenant, $roofTop, $expected, 'Exchange Place suggested reply text.');

        $foreign = $this->review($tenant, $rooftopBars, [
            'reviewer_name' => 'NYC Guest',
            'review_text' => 'NYC review body.',
            'rating' => 4,
        ]);
        $this->draft($tenant, $rooftopBars, $foreign, 'NYC suggested reply text.');

        $this->assertSame(1, Review::query()->where('location_id', $roofTop->id)->count());
        $this->assertSame(1, Review::query()->where('location_id', $rooftopBars->id)->count());

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // The default tab is "Reply ready" here: the location filter must still
        // restrict the rows to the canonical location id.
        $component = Livewire::test(ListReviews::class);

        $this->assertSame('reply_ready', $component->instance()->activeTab);

        $component
            ->assertCanSeeTableRecords([$expected, $foreign])
            ->assertCountTableRecords(
                ReviewResource::scopeStatusTab(ReviewResource::statusTabQuery(), 'reply_ready')->count()
            )
            ->filterTable('location_id', $roofTop->id)
            ->assertCanSeeTableRecords([$expected])
            ->assertCanNotSeeTableRecords([$foreign])
            ->assertCountTableRecords(
                ReviewResource::scopeStatusTab(
                    Review::query()->where('location_id', $roofTop->id),
                    'reply_ready',
                )->count()
            );

        Http::assertNothingSent();
    }

    public function test_rating_filter_matches_the_database(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Filter Office');

        $oneStar = $this->review($tenant, $location, ['rating' => 1, 'review_text' => 'One star review.']);
        $fiveStar = $this->review($tenant, $location, ['rating' => 5, 'review_text' => 'Five star review.']);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->filterTable('rating', 1)
            ->assertCanSeeTableRecords([$oneStar])
            ->assertCanNotSeeTableRecords([$fiveStar])
            ->assertCountTableRecords(
                Review::query()->where('location_id', $location->id)->where('rating', 1)->count()
            );

        Http::assertNothingSent();
    }

    public function test_status_tabs_are_derived_from_persisted_state_and_match_the_database(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Tab Office');

        $needsAttention = $this->review($tenant, $location, ['review_text' => 'Needs attention review.']);

        $replyReady = $this->review($tenant, $location, ['review_text' => 'Reply ready review.']);
        $this->draft($tenant, $location, $replyReady, 'Prepared reply text.');

        $preparing = $this->review($tenant, $location, ['review_text' => 'Preparing review.']);
        $this->draft($tenant, $location, $preparing, null);

        $failed = $this->review($tenant, $location, ['review_text' => 'Failed review.']);
        $this->draft($tenant, $location, $failed, null, ['ai_failed' => true, 'failure_reason' => 'provider_rejected']);

        $published = $this->review($tenant, $location, [
            'review_text' => 'Published review.',
            'is_answered' => true,
            'has_owner_answer' => true,
            'owner_answer' => 'Thanks for your feedback.',
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $counts = ReviewResource::tabCounts();
        $allInScope = ReviewResource::scopeStatusTab(ReviewResource::statusTabQuery(), 'all')->count();

        $this->assertSame(5, $allInScope);
        $this->assertSame(3, $counts['needs_attention']);
        $this->assertSame(1, $counts['reply_ready']);
        $this->assertSame(1, $counts['published']);
        $this->assertSame(
            $counts['all'],
            $counts['needs_attention'] + $counts['reply_ready'] + $counts['published'],
            'Every review belongs to exactly one status tab.'
        );

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'needs_attention')
            ->assertCanSeeTableRecords([$needsAttention, $preparing, $failed])
            ->assertCanNotSeeTableRecords([$replyReady, $published])
            ->set('activeTab', 'reply_ready')
            ->assertCanSeeTableRecords([$replyReady])
            ->assertCanNotSeeTableRecords([$needsAttention, $preparing, $failed, $published])
            // Step 25C.1.1 — the tab is customer-facing "Answered"; the scope
            // key it queries stays 'published' (owner reply exists).
            ->set('activeTab', 'answered')
            ->assertCanSeeTableRecords([$published])
            ->assertCanNotSeeTableRecords([$needsAttention, $replyReady, $preparing, $failed])
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$needsAttention, $replyReady, $preparing, $failed, $published]);

        Http::assertNothingSent();
    }

    public function test_suggested_reply_cell_reports_preparing_failed_and_missing_states(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'State Office');

        $noReply = $this->review($tenant, $location, ['review_text' => 'No reply yet review.']);

        $preparing = $this->review($tenant, $location, ['review_text' => 'Preparing review body.']);
        $this->draft($tenant, $location, $preparing, null);

        $failed = $this->review($tenant, $location, ['review_text' => 'Failed review body.']);
        $this->draft($tenant, $location, $failed, null, ['ai_failed' => true, 'failure_reason' => 'provider_rejected']);

        $this->assertSame('none', ReviewResource::suggestedReplyState($noReply->refresh()));
        $this->assertSame('preparing', ReviewResource::suggestedReplyState($preparing->refresh()));
        $this->assertSame('failed', ReviewResource::suggestedReplyState($failed->refresh()));

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->assertSee('No reply yet')
            ->assertSee('Preparing reply…')
            ->assertSee('Reply failed · Try again');

        Http::assertNothingSent();
    }

    public function test_search_covers_customer_visible_fields_only(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Harbour Restaurant');

        $byReviewer = $this->review($tenant, $location, ['reviewer_name' => 'Andreea Ionescu', 'review_text' => 'Plain review text.']);
        $byReviewText = $this->review($tenant, $location, ['reviewer_name' => 'Review Text Person', 'review_text' => 'The risotto was unforgettable.']);
        $bySuggestedReply = $this->review($tenant, $location, ['reviewer_name' => 'Suggested Person', 'review_text' => 'Fine.']);
        $this->draft($tenant, $location, $bySuggestedReply, 'Thank you for mentioning the harbour terrace.');

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->searchTable('Andreea Ionescu')
            ->assertCanSeeTableRecords([$byReviewer])
            ->assertCanNotSeeTableRecords([$byReviewText, $bySuggestedReply])
            ->searchTable('risotto')
            ->assertCanSeeTableRecords([$byReviewText])
            ->assertCanNotSeeTableRecords([$byReviewer])
            ->searchTable('harbour terrace')
            ->assertCanSeeTableRecords([$bySuggestedReply])
            ->assertCanNotSeeTableRecords([$byReviewer, $byReviewText])
            ->searchTable('Harbour Restaurant')
            ->assertCanSeeTableRecords([$byReviewer, $byReviewText, $bySuggestedReply])
            ->searchTable('review_reply_intelligence')
            ->assertCanNotSeeTableRecords([$byReviewer, $byReviewText, $bySuggestedReply])
            ->searchTable('dataforseo')
            ->assertCanNotSeeTableRecords([$byReviewer, $byReviewText, $bySuggestedReply]);

        Http::assertNothingSent();
    }

    public function test_combined_filters_pagination_and_clearing_stay_scoped_to_the_database(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $target = $this->location($tenant, 'Combined Office');
        $other = $this->location($tenant, 'Other Office');

        $expectedIds = [];

        foreach (range(1, 7) as $index) {
            $expectedIds[] = $this->review($tenant, $target, [
                'rating' => 5,
                'review_text' => "Target five star review {$index}.",
                'reviewed_at' => now()->subDays($index),
            ])->id;
        }

        foreach (range(1, 3) as $index) {
            $this->review($tenant, $target, [
                'rating' => 2,
                'review_text' => "Target two star review {$index}.",
                'reviewed_at' => now()->subDays($index),
            ]);
        }

        foreach (range(1, 5) as $index) {
            $this->review($tenant, $other, [
                'rating' => 5,
                'review_text' => "Other five star review {$index}.",
                'reviewed_at' => now()->subDays($index),
            ]);
        }

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        // Default order is "Received" newest first, and review 1 is the newest.
        $expectedIds = collect($expectedIds)->values();

        $this->assertSame(
            $expectedIds->count(),
            Review::query()
                ->where('location_id', $target->id)
                ->where('rating', 5)
                ->count(),
        );

        $perPage = 10;

        $component = Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->filterTable('location_id', $target->id)
            ->filterTable('rating', 5)
            ->set('tableRecordsPerPage', $perPage);

        $this->assertSame($expectedIds->count(), $component->instance()->getTableRecords()->total());
        $this->assertSame(
            $expectedIds->take($perPage)->all(),
            $component->instance()->getTableRecords()->pluck('id')->all(),
        );

        $component->call('gotoPage', 2);

        $this->assertSame(
            $expectedIds->slice($perPage)->values()->all(),
            $component->instance()->getTableRecords()->pluck('id')->all(),
        );

        $component->resetTableFilters();

        $this->assertSame(
            Review::query()->whereIn('location_id', [$target->id, $other->id])->count(),
            $component->instance()->getTableRecords()->total(),
        );

        $this->assertSame(
            15,
            Review::query()->whereIn('location_id', [$target->id, $other->id])->count(),
        );

        Http::assertNothingSent();
    }

    public function test_slide_over_saves_edits_and_posts_the_saved_reply(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Slide Over Office');
        $review = $this->review($tenant, $location, ['review_text' => 'A review for the slide over.', 'rating' => 5]);
        $draft = $this->draft($tenant, $location, $review, 'Original suggested reply.');
        $this->connectVerifiedGoogleDestination($location);

        $publisher = Mockery::mock(BundleReviewReplyPublisher::class);
        $publisher->shouldReceive('publish')->once();
        $this->app->instance(BundleReviewReplyPublisher::class, $publisher);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->mountTableAction('readAndReply', $review->refresh())
            ->assertMountedActionModalSee([
                'Customer review',
                'Greplio suggested reply',
                'Full review text',
                'Post to Google',
            ])
            ->assertTableActionDataSet([
                'draft_text' => 'Original suggested reply.',
            ])
            ->setTableActionData(['draft_text' => 'Edited suggested reply before posting.'])
            ->callMountedTableAction(['post_to_google' => true])
            ->assertNotified('Reply posted to Google.');

        $this->assertSame('Edited suggested reply before posting.', $draft->refresh()->draft_text);

        Http::assertNothingSent();
    }

    public function test_slide_over_offers_generate_connect_and_issue_primary_paths(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Primary Path Office');

        $needsReply = $this->review($tenant, $location, ['review_text' => 'Needs a reply.']);
        $ready = $this->review($tenant, $location, ['review_text' => 'Ready review.']);
        $this->draft($tenant, $location, $ready, 'Ready suggested reply.');

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $blocked = $this->review($tenant, $location, ['review_text' => 'Blocked review.', 'rating' => 1]);
        $this->draft($tenant, $location, $blocked, 'Blocked suggested reply.', [], ReviewReplyDraftStatus::REJECTED);

        // No suggested reply yet: the slide-over offers Generate reply.
        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->mountTableAction('readAndReply', $needsReply)
            ->assertMountedActionModalSee(['Generate reply'])
            ->assertMountedActionModalDontSee('Post to Google');

        // A prepared reply without a Google connection: connect is the next step.
        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->mountTableAction('readAndReply', $ready->refresh())
            ->assertMountedActionModalSee(['Connect Google Business to post replies'])
            ->assertMountedActionModalDontSee('Generate reply');

        // Blocked review: the primary path is the existing issue workflow.
        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->mountTableAction('readAndReply', $blocked->refresh())
            ->assertMountedActionModalSee(['Review issue'])
            ->assertMountedActionModalDontSee('Post to Google');

        Http::assertNothingSent();
    }

    public function test_why_this_reply_translates_persisted_metadata_without_internal_enums(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rationale Office');
        $review = $this->review($tenant, $location, ['review_text' => 'Friendly service and a rooftop view.']);

        $this->draft($tenant, $location, $review, 'Thank you for the kind words.', [
            'review_aspects_used_labels' => ['Service', 'Atmosphere'],
            'review_aspects_available_labels' => ['Service', 'Atmosphere'],
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-pro',
            'generation_attempt_count' => 3,
        ])->update(['reply_strategy' => 'thank_positive']);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->set('activeTab', 'all')
            ->mountTableAction('readAndReply', $review->refresh())
            ->assertMountedActionModalSee([
                'Why this reply',
                'Responds to',
                'Service',
                'Atmosphere',
                'Approach',
                'Thank the customer and reinforce what they valued',
            ])
            ->assertMountedActionModalDontSee('thank_positive')
            ->assertMountedActionModalDontSee('STRENGTHEN_LOYALTY')
            ->assertMountedActionModalDontSee('deepseek')
            ->assertMountedActionModalDontSee('generation_attempt_count');

        Http::assertNothingSent();
    }

    public function test_review_manager_block_is_gone_and_the_page_opens_on_the_work_queue(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'No Widget Office');
        $review = $this->review($tenant, $location, ['review_text' => 'Queue review.']);
        $this->draft($tenant, $location, $review, 'Queue suggested reply.');

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->assertDontSee('Greplio Review Manager')
            ->assertDontSee('suggested replies ready')
            ->assertSee('Needs attention')
            ->assertSee('Reply ready')
            ->assertSee('Answered')
            ->assertSee('All');

        $this->assertStringNotContainsString(
            'ReviewManagerWidget',
            file_get_contents(app_path('Filament/Dashboard/Resources/Reviews/Pages/ListReviews.php')),
        );

        Http::assertNothingSent();
    }

    public function test_full_review_detail_page_has_no_destructive_action(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Detail Office');
        $review = $this->review($tenant, $location, ['review_text' => 'Detail review.']);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ViewReview::class, ['record' => $review->id])
            ->assertSee('Detail review.')
            ->assertDontSee('Delete');

        $this->assertStringNotContainsString(
            'DeleteAction',
            file_get_contents(app_path('Filament/Dashboard/Resources/Reviews/Pages/ViewReview.php')),
        );

        Http::assertNothingSent();
    }

    public function test_reviews_page_renders_without_any_provider_call(): void
    {
        Http::preventStrayRequests();

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'No Provider Office');
        $review = $this->review($tenant, $location, ['review_text' => 'No provider call review.']);
        $this->draft($tenant, $location, $review, 'No provider call reply.');

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(ListReviews::class)
            ->mountTableAction('readAndReply', $review->refresh())
            ->unmountTableAction()
            ->assertOk();

        Livewire::test(ViewReview::class, ['record' => $review->id])->assertOk();

        Http::assertNothingSent();
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS,
        ]);

        return [$tenant, $user];
    }

    private function location($tenant, string $name): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function review($tenant, Location $location, array $attributes = []): Review
    {
        return Review::factory()->create(array_merge([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function draft(
        $tenant,
        Location $location,
        Review $review,
        ?string $text,
        array $metadata = [],
        string $status = ReviewReplyDraftStatus::PENDING_REVIEW,
    ): ReviewReplyDraft {
        return ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => $status,
            'publish_status' => ReviewReplyPublishStatus::NOT_READY,
            'draft_text' => $text ?? '',
            'metadata' => array_merge([
                'generation_source' => 'ai',
                'review_reply_intelligence' => ['engine' => 'review_reply_intelligence'],
            ], $metadata),
        ]);
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
