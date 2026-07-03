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
    public function test_risk_alerts_table_shows_one_row_per_alert_record(): void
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
                'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
                'severity' => ReviewRiskSeverity::CRITICAL,
                'status' => ReviewRiskAlertStatus::OPEN,
            ]),
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $component = Livewire::test(ListReviewRiskAlerts::class)
            ->assertCanSeeTableRecords($alerts)
            ->assertSee('Review')
            ->assertSee('Category')
            ->assertSee('Severity')
            ->assertSee('Status')
            ->assertSee('Reviewed At')
            ->assertSee('Low rating')
            ->assertSee('Brand risk')
            ->assertDontSee('Issues')
            ->assertDontSee('Priority')
            ->assertDontSee('Recommended Action');

        $this->assertCount(2, $component->instance()->getTableRecords());
    }

    public function test_rating_only_review_shows_rating_only_without_grouped_issue_badges(): void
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
            'review_id' => $review->id,
            'category' => ReviewRiskCategory::LOW_RATING,
            'severity' => ReviewRiskSeverity::HIGH,
            'status' => ReviewRiskAlertStatus::OPEN,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(ListReviewRiskAlerts::class)
            ->assertCanSeeTableRecords([$alert])
            ->assertSee('Rating only')
            ->assertDontSee('Brand risk ·')
            ->assertDontSee('Escalation needed ·');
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

    public function test_navigation_badge_counts_open_alert_records(): void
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

        $this->assertSame('2', ReviewRiskAlertResource::getNavigationBadge());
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
