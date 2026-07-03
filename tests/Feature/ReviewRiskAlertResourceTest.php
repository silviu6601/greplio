<?php

namespace Tests\Feature;

use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\Pages\ListReviewRiskAlerts;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use Filament\Facades\Filament;
use Livewire\Livewire;
use ReflectionClass;

class ReviewRiskAlertResourceTest extends FeatureTest
{
    public function test_risk_alerts_table_shows_one_row_per_risky_review_and_combines_issue_badges(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Unsafe billing experience and no follow-up.',
            'reviewed_at' => now()->subDay(),
        ]);

        $alerts = collect([
            ReviewRiskAlert::factory()->create([
                'review_id' => $review->id,
                'category' => ReviewRiskCategory::LOW_RATING,
                'severity' => ReviewRiskSeverity::HIGH,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]),
            ReviewRiskAlert::factory()->create([
                'review_id' => $review->id,
                'category' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
                'severity' => ReviewRiskSeverity::MEDIUM,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]),
            ReviewRiskAlert::factory()->create([
                'review_id' => $review->id,
                'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
                'severity' => ReviewRiskSeverity::CRITICAL,
                'status' => ReviewRiskAlertStatus::OPEN,
                'summary' => 'The review alleges fraud and threats.',
            ]),
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class)
            ->assertSee('Low rating')
            ->assertSee('Escalation needed')
            ->assertSee('Brand risk')
            ->assertSee('Critical')
            ->assertSee('Escalate internally')
            ->assertSee('Received')
            ->assertDontSee('Reviewed At');

        $records = $component->instance()->getTableRecords();

        $this->assertCount(1, $records);
        $this->assertSame($alerts->min('id'), $records->first()->id);
    }

    public function test_rating_only_low_review_only_shows_low_rating_issue(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => '',
            'is_answered' => false,
        ]);

        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertSee('Rating only')
            ->assertSee('Low rating')
            ->assertDontSee('Escalation needed')
            ->assertDontSee('Brand risk');
    }

    public function test_mark_handled_updates_all_related_alerts_for_the_review(): void
    {
        [$tenant, $user, $location] = $this->tenantContext(canManageReviews: true);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Needs attention.',
        ]);

        $visibleAlert = ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->callTableAction('markHandled', $visibleAlert);

        $this->assertSame(
            [ReviewRiskAlertStatus::ACKNOWLEDGED],
            ReviewRiskAlert::query()->where('review_id', $review->id)->pluck('status')->unique()->values()->all(),
        );
    }

    public function test_dismiss_updates_all_related_alerts_for_the_review(): void
    {
        [$tenant, $user, $location] = $this->tenantContext(canManageReviews: true);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Unsafe experience.',
        ]);

        $visibleAlert = ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'status' => ReviewRiskAlertStatus::ACKNOWLEDGED,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->callTableAction('dismissAlert', $visibleAlert);

        $this->assertSame(
            [ReviewRiskAlertStatus::RESOLVED],
            ReviewRiskAlert::query()->where('review_id', $review->id)->pluck('status')->unique()->values()->all(),
        );
    }

    public function test_open_original_review_action_only_shows_when_safe_url_exists(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $reviewWithUrl = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Public review with URL.',
            'review_url' => 'https://www.google.com/maps/contrib/123/reviews',
        ]);
        $reviewWithoutUrl = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'No URL here.',
            'review_url' => null,
        ]);

        $alertWithUrl = ReviewRiskAlert::factory()->create(['review_id' => $reviewWithUrl->id]);
        $alertWithoutUrl = ReviewRiskAlert::factory()->create(['review_id' => $reviewWithoutUrl->id]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertTableActionVisible('openOriginalReview', $alertWithUrl)
            ->assertTableActionHidden('openOriginalReview', $alertWithoutUrl);
    }

    public function test_navigation_badge_counts_unique_open_reviews(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
        ]);

        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame('1', ReviewRiskAlertResource::getNavigationBadge());
    }

    public function test_triage_summary_cards_and_status_labels_are_customer_facing(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();

        $criticalReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Threatening experience with the team.',
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $criticalReview->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'severity' => ReviewRiskSeverity::CRITICAL,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $highReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Very poor service.',
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $highReview->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $handledReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 3,
            'review_text' => 'Issue already handled.',
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $handledReview->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::ACKNOWLEDGED,
        ]);

        $dismissedReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4,
            'review_text' => 'No further action needed.',
        ]);
        ReviewRiskAlert::factory()->create([
            'review_id' => $dismissedReview->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::RESOLVED,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertSee('Critical open')
            ->assertSee('High open')
            ->assertSee('Needs attention')
            ->assertSee('Handled')
            ->assertSee('Open')
            ->assertSee('Handled')
            ->assertSee('Dismissed')
            ->assertSee('Reply carefully')
            ->assertSee('Marked handled')
            ->assertSee('No action');

        $this->assertSame([
            'critical_open' => 1,
            'high_open' => 1,
            'needs_attention' => 2,
            'handled' => 2,
        ], ReviewRiskAlertResource::triageSummaryStats());
    }

    public function test_risk_alert_customer_view_excludes_provider_debug_and_raw_fields(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));
        $detailsViewSource = file_get_contents(resource_path('views/filament/dashboard/review-risk-alerts/details.blade.php'));
        $source = $resourceSource.$infolistSource.$detailsViewSource;

        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
        $this->assertStringNotContainsString('DataForSEO', $source);
        $this->assertStringNotContainsString('OpenAI', $source);
        $this->assertStringNotContainsString('prompt_version', $source);
    }

    public function test_detail_view_shows_suggested_reply_when_available(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Staff was rude.',
            'review_url' => 'https://www.google.com/maps/contrib/123/reviews',
        ]);

        ReviewReplyDraft::factory()->create([
            'review_id' => $review->id,
            'draft_text' => 'Thank you for the feedback. We are reviewing this with the team.',
        ]);
        $alert = ReviewRiskAlert::factory()->create([
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'summary' => 'The review may damage brand trust.',
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->mountTableAction('viewAlertDetails', $alert)
            ->assertMountedActionModalSee('Recommended next step')
            ->assertMountedActionModalSee('Related context')
            ->assertMountedActionModalSee('Thank you for the feedback. We are reviewing this with the team.')
            ->assertMountedActionModalSee('Open Original Review');
    }

    private function tenantContext(bool $canManageReviews = false): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'North Clinic',
            'city' => 'Chicago',
            'postal_code' => '60601',
        ]);

        $permissions = [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ];

        if ($canManageReviews) {
            $permissions[] = TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS;
        }

        $user = $this->createUser($tenant, $permissions);

        return [$tenant, $user, $location];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
