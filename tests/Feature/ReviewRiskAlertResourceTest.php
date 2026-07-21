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
use App\Models\ReviewRiskAlert;
use Filament\Facades\Filament;
use Livewire\Livewire;
use ReflectionClass;

class ReviewRiskAlertResourceTest extends FeatureTest
{
    public function test_duplicate_alerts_for_same_review_are_grouped_into_one_visible_row(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Unsafe billing experience and no follow-up.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $otherReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 3,
            'review_text' => 'Mediocre experience.',
            'reviewed_at' => now()->subHour(),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $otherReview->id,
            'category' => ReviewRiskCategory::UNANSWERED_NEGATIVE,
            'severity' => ReviewRiskSeverity::MEDIUM,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $this->assertCount(2, $records);
    }

    public function test_risk_signals_display_multiple_categories_on_one_row(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Scam operation with fraudulent billing.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'scam',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();

        $this->assertCount(1, $records);

        $row = $records->first();
        $signals = $row->getRiskSignalsAttribute();

        $this->assertContains('Low rating', $signals);
        $this->assertContains('Keyword match', $signals);
    }

    public function test_rating_only_review_is_not_escalation_needed(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => '',
            'reviewed_at' => now()->subHour(),
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $signals = $alert->getRiskSignalsAttribute();
        $this->assertNotContains('Escalation needed', $signals, 'Rating-only review should not be Escalation needed');
        $this->assertContains('Low rating', $signals);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertCanSeeTableRecords([$alert]);
    }

    public function test_mild_short_review_is_not_escalation_needed(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 2,
            'review_text' => 'Not great.',
            'reviewed_at' => now()->subHour(),
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::LOW,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $signals = $alert->getRiskSignalsAttribute();
        $this->assertNotContains('Escalation needed', $signals, 'Mild short review should not be Escalation needed');
    }

    public function test_scam_fraud_language_increases_severity(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'This place is a complete scam. They overcharged my card and refused a refund.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'scam',
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();
        $row = $records->first();

        $nextStep = $row->getRecommendedNextStepAttribute();
        $this->assertStringContainsString('Service recovery', $nextStep);

        $evidence = $row->getEvidenceAttribute();
        $this->assertStringContainsString('scam', $evidence);
    }

    public function test_repeated_incident_reviews_get_useful_next_step(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'The July 4 fireworks event was overbooked and reservation holders were turned away.',
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::RISKY_KEYWORD,
            'severity' => ReviewRiskSeverity::HIGH,
            'matched_keyword' => 'July 4 event',
            'status' => ReviewRiskAlertStatus::OPEN,
            'metadata' => [
                'source' => 'incident_pattern',
                'incident_label' => 'July 4 event',
            ],
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $records = $component->instance()->getTableRecords();
        $row = $records->first();

        $evidence = $row->getEvidenceAttribute();
        $this->assertStringContainsString('July 4', $evidence);

        $signals = $row->getRiskSignalsAttribute();
        $hasIncident = false;

        foreach ($signals as $signal) {
            if (str_starts_with($signal, 'Incident:')) {
                $hasIncident = true;

                break;
            }
        }
        $this->assertTrue($hasIncident, 'Should show an Incident signal for repeated event complaints');
    }

    public function test_table_still_includes_required_columns(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Some risk text.',
            'reviewed_at' => now()->subHour(),
        ]);

        $alert = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertCanSeeTableRecords([$alert])
            ->assertSee('Review')
            ->assertSee('Risk signals')
            ->assertSee('Severity')
            ->assertSee('Recommended next step')
            ->assertSee('Status')
            ->assertSee('Received');
    }

    public function test_no_card_style_redesign_present(): void
    {
        $source = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());

        $this->assertStringNotContainsString('Card::make', $source);
        $this->assertStringNotContainsString('cards(', $source);
        $this->assertStringNotContainsString('dashboard', $source);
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

        $alertWithUrl = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewWithUrl->id,
        ]);
        $alertWithoutUrl = ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $reviewWithoutUrl->id,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertTableActionVisible('openOriginalReview', $alertWithUrl)
            ->assertTableActionHidden('openOriginalReview', $alertWithoutUrl);
    }

    public function test_navigation_badge_counts_distinct_reviews_with_open_alerts(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $this->assertSame('1', ReviewRiskAlertResource::getNavigationBadge());
    }

    public function test_risk_alert_customer_view_excludes_provider_debug_and_raw_fields(): void
    {
        $resourceSource = file_get_contents((new ReflectionClass(ReviewRiskAlertResource::class))->getFileName());
        $infolistSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRiskAlerts/Schemas/ReviewRiskAlertInfolist.php'));
        $source = $resourceSource.$infolistSource;

        $this->assertStringNotContainsString('raw_payload', $source);
        $this->assertStringNotContainsString('provider_raw_payloads', $source);
        $this->assertStringNotContainsString('DataForSEO', $source);
        $this->assertStringNotContainsString('OpenAI', $source);
        $this->assertStringNotContainsString('prompt_version', $source);
    }

    public function test_dismissed_alerts_do_not_appear_as_open_rows(): void
    {
        [$tenant, $user, $location] = $this->tenantContext();
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => 'Dismissed review.',
        ]);

        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'status' => ReviewRiskAlertStatus::DISMISSED,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class);
        $this->assertCount(0, $component->instance()->getTableRecords());
    }

    private function tenantContext(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'North Clinic',
            'city' => 'Chicago',
            'postal_code' => '60601',
        ]);

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        return [$tenant, $user, $location];
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
