<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\Overview;
use ReflectionClass;

class OverviewPageTest extends FeatureTest
{
    public function test_overview_page_exposes_review_rating_sync_and_location_ranking_sections(): void
    {
        $pageSource = file_get_contents((new ReflectionClass(Overview::class))->getFileName());
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString("protected string \$view = 'filament.dashboard.pages.overview'", $pageSource);
        $this->assertStringContainsString('average_rating', $pageSource);
        $this->assertStringContainsString('total_reviews', $pageSource);
        $this->assertStringContainsString('unanswered_reviews', $pageSource);
        $this->assertStringContainsString('pending_reply_drafts', $pageSource);
        $this->assertStringContainsString('high_critical_alerts', $pageSource);
        $this->assertStringContainsString('business_profile_rating', $pageSource);
        $this->assertStringContainsString('last_review_sync', $pageSource);
        $this->assertStringContainsString('last_business_profile_sync', $pageSource);
        $this->assertStringContainsString('averageRatingOverTime', $pageSource);
        $this->assertStringContainsString('starRatingsOverTime', $pageSource);
        $this->assertStringContainsString('operationsTrend', $pageSource);
        $this->assertStringContainsString('bucketDefinitions', $pageSource);
        $this->assertStringContainsString('locationRanking', $pageSource);

        $this->assertStringContainsString('Weekly', $viewSource);
        $this->assertStringContainsString('Monthly', $viewSource);
        $this->assertStringContainsString('Custom', $viewSource);
        $this->assertStringContainsString('Average Rating Over Time', $viewSource);
        $this->assertStringContainsString('data-overview-chart="average-rating-over-time"', $viewSource);
        $this->assertStringContainsString('data-chart-legend="average-rating"', $viewSource);
        $this->assertStringContainsString('{{ __(\'Average Rating\') }}', $viewSource);
        $this->assertStringContainsString("{{ __('average rating') }} {{ number_format((float) \$row['rating'], 2) }}", $viewSource);
        $this->assertStringContainsString("{{ __('reviews') }} {{ \$row['review_count'] }}", $viewSource);
        $this->assertStringContainsString('No average rating data for this period.', $viewSource);
        $this->assertStringContainsString('Y-axis is fixed from 1 to 5.', $viewSource);
        $this->assertStringContainsString('Star Ratings Over Time', $viewSource);
        $this->assertStringContainsString('data-overview-chart="star-ratings-over-time"', $viewSource);
        $this->assertStringContainsString('data-chart-legend="star-ratings"', $viewSource);
        $this->assertStringContainsString('x-data="{ stars:', $viewSource);
        $this->assertStringContainsString('x-model="stars.{{ $state }}"', $viewSource);
        $this->assertStringContainsString("{{ \$star }} {{ __('star') }} = {{ \$row['counts'][\$star] ?? 0 }}", $viewSource);
        $this->assertStringContainsString('No star rating data for this period.', $viewSource);
        $this->assertStringContainsString('Operations Trend', $viewSource);
        $this->assertStringContainsString('data-overview-chart="operations-trend"', $viewSource);
        $this->assertStringContainsString('data-chart-legend="operations-trend"', $viewSource);
        $this->assertStringContainsString('x-data="{ ops:', $viewSource);
        $this->assertStringContainsString('x-model="ops.{{ $seriesKey }}"', $viewSource);
        $this->assertStringContainsString("{{ \$series['label'] }} = {{ \$row[\$seriesKey] ?? 0 }}", $viewSource);
        $this->assertStringContainsString('No operational trend data for this period.', $viewSource);
        $this->assertStringContainsString('No chart data for the selected filters.', $viewSource);
        $this->assertStringContainsString('Star Distribution', $viewSource);
        $this->assertStringContainsString('data-overview-chart="star-distribution"', $viewSource);
        $this->assertStringContainsString('data-overview-chart="risk-distribution"', $viewSource);
        $this->assertStringContainsString('average_rating', $viewSource);
        $this->assertStringContainsString('high_risk_alerts', $viewSource);
        $this->assertStringContainsString('Location Ranking', $viewSource);
        $this->assertStringContainsString('data-location-ranking-grid', $viewSource);
        $this->assertStringContainsString('x-data="{ columns:', $viewSource);
        $this->assertStringContainsString('x-model="columns.profile"', $viewSource);
        $this->assertStringContainsString('x-model="columns.sync"', $viewSource);
        $this->assertStringContainsString('Business Profile rating comes from the latest synced snapshot', $viewSource);
        $this->assertStringContainsString('Average rating from reviews in the selected period.', $viewSource);
        $this->assertStringContainsString('Latest synced Business Profile rating when available.', $viewSource);
        $this->assertStringContainsString('Reviews without an owner reply.', $viewSource);
        $this->assertStringContainsString('Draft replies not yet manually published.', $viewSource);
        $this->assertStringContainsString('High or critical review intelligence alerts.', $viewSource);
        $this->assertStringContainsString('Counts of 1-5 star reviews by date bucket.', $viewSource);
        $this->assertStringContainsString('Operational workload over time.', $viewSource);
        $this->assertStringContainsString('No reviews synced yet. Add a location, connect the profile, then run Sync Reviews Now or wait for monitoring.', $viewSource);
        $this->assertStringContainsString('No Business Profile snapshot yet. Add or connect a location first, then run Sync Business Profile Now or wait for monitoring.', $viewSource);
        $this->assertStringContainsString('No reviews in this period.', $viewSource);
        $this->assertStringContainsString('No risk alerts in this period.', $viewSource);
        $this->assertStringContainsString('No reply drafts pending.', $viewSource);
        $this->assertStringNotContainsString('provider_raw_payloads', $viewSource);
        $this->assertStringNotContainsString('profile_image_url', $viewSource);
        $this->assertStringNotContainsString('profile_url', $viewSource);
        $this->assertStringNotContainsString('api_key', strtolower($viewSource));
    }

    public function test_overview_page_prefers_business_profile_values_when_available(): void
    {
        $pageSource = file_get_contents((new ReflectionClass(Overview::class))->getFileName());
        $viewSource = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString('BusinessProfileSnapshot::query()', $pageSource);
        $this->assertStringContainsString("'profile_rating' => \$snapshot?->rating", $pageSource);
        $this->assertStringContainsString("'profile_review_count' => \$snapshot?->review_count", $pageSource);
        $this->assertStringContainsString("'pending_drafts_count' => ReviewReplyDraft::query()", $pageSource);
        $this->assertStringContainsString("'last_review_sync' => ReviewSyncRun::query()", $pageSource);
        $this->assertStringContainsString("'last_business_profile_sync' => BusinessProfileSyncRun::query()", $pageSource);
        $this->assertStringContainsString("__('Business Profile synced')", $pageSource);
        $this->assertStringContainsString("__('Local review data')", $pageSource);
        $this->assertStringContainsString('Business Profile Rating', $viewSource);
        $this->assertStringContainsString('Business Profile Review Count', $viewSource);
        $this->assertStringContainsString('Last Review Sync', $viewSource);
        $this->assertStringContainsString('Last Business Profile Sync', $viewSource);
        $this->assertStringContainsString('Source', $viewSource);
    }

    public function test_overview_page_defaults_to_monthly_period(): void
    {
        $pageSource = file_get_contents((new ReflectionClass(Overview::class))->getFileName());

        $this->assertStringContainsString("public string \$period = 'monthly';", $pageSource);
        $this->assertStringContainsString('now()->startOfMonth()->toDateString()', $pageSource);
        $this->assertStringContainsString('now()->endOfMonth()->toDateString()', $pageSource);
    }
}
