<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Widgets\GreplioAttentionWidget;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Services\Greplio\GreplioDashboardMetricsService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

class GreplioMainDashboardChartsTest extends FeatureTest
{
    public function test_dashboard_renders_line_chart_for_review_activity_when_two_time_buckets_exist(): void
    {
        [$tenant, $user, $location] = $this->tenantUserWithLocation();
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subDays(2)]);
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subDay()]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(GreplioAttentionWidget::class)
            ->assertSee('data-main-dashboard-chart="review-activity-line"', false)
            ->assertSee('data-chart-type="line"', false)
            ->assertSee('Review activity over time')
            ->assertSee('Source: From synced review activity')
            ->assertSee('<polyline', false)
            ->assertDontSee('Trends appear after Greplio has multiple days of synced reviews.');
    }

    public function test_dashboard_shows_empty_state_instead_of_line_chart_when_trend_data_is_insufficient(): void
    {
        [$tenant, $user] = $this->tenantUserWithLocation();
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(GreplioAttentionWidget::class)
            ->assertSee('Review activity over time')
            ->assertSee('Trends appear after Greplio has multiple days of synced reviews.')
            ->assertDontSee('<polyline', false);
    }

    public function test_dashboard_renders_bar_chart_for_location_comparison_from_profile_snapshots(): void
    {
        [$tenant, $user, $alpha] = $this->tenantUserWithLocation('Downtown HQ');
        $beta = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Airport Clinic With A Long Location Name']);
        $this->assignLocation($tenant, $user, $beta);
        BusinessProfileSnapshot::factory()->create(['location_id' => $alpha->id, 'review_count' => 120, 'rating' => 4.7, 'synced_at' => now()]);
        BusinessProfileSnapshot::factory()->create(['location_id' => $beta->id, 'review_count' => 40, 'rating' => 4.2, 'synced_at' => now()]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(GreplioAttentionWidget::class)
            ->assertSee('data-main-dashboard-chart="reviews-by-location-bar"', false)
            ->assertSee('data-chart-type="bar"', false)
            ->assertSee('Reviews by location')
            ->assertSee('Google total reviews by location from profile snapshots.')
            ->assertSee('Source: From latest Business Profile sync')
            ->assertSee('<rect', false)
            ->assertSee('Downtown HQ')
            ->assertSee('Airport Clinic With A Long Location Name');
    }

    public function test_dashboard_shows_location_comparison_empty_state_when_profile_snapshots_are_missing(): void
    {
        [$tenant, $user, $location] = $this->tenantUserWithLocation();
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()]);
        $this->actingAsDashboardUser($user, $tenant);

        Livewire::test(GreplioAttentionWidget::class)
            ->assertSee('Reviews by location')
            ->assertSee('Google total reviews by location from profile snapshots.')
            ->assertSee('Source: From latest Business Profile sync')
            ->assertSee('Location comparisons appear after Business Profile sync completes.');
    }

    public function test_dashboard_does_not_render_more_than_two_charts_in_this_pass(): void
    {
        [$tenant, $user, $location] = $this->tenantUserWithLocation();
        BusinessProfileSnapshot::factory()->create(['location_id' => $location->id, 'review_count' => 25, 'rating' => 4.5, 'synced_at' => now()]);
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subDays(2)]);
        Review::factory()->create(['location_id' => $location->id, 'created_at' => now()->subDay()]);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(GreplioAttentionWidget::class)->html();

        $this->assertSame(2, substr_count($html, 'data-main-dashboard-chart='));
        $this->assertStringContainsString('data-main-dashboard-chart-count="2"', $html);
        $this->assertStringContainsString('data-chart-scroll="none"', $html);
        $this->assertStringNotContainsString('overflow-x-auto', $html);
        $this->assertStringNotContainsString('data-chart-type="donut"', $html);
        $this->assertStringNotContainsString('data-chart-type="pie"', $html);
    }

    public function test_dashboard_charts_do_not_use_latest_ten_review_rows_for_official_rating_or_full_distribution(): void
    {
        [$tenant, $user, $location] = $this->tenantUserWithLocation();
        BusinessProfileSnapshot::factory()->create(['location_id' => $location->id, 'review_count' => 250, 'rating' => 4.8, 'synced_at' => now()]);

        foreach (range(1, 10) as $index) {
            Review::factory()->create(['location_id' => $location->id, 'rating' => 1, 'created_at' => now()->subMinutes($index)]);
        }

        $metrics = app(GreplioDashboardMetricsService::class)->metricsForTenant(
            $tenant,
            [$location->id],
            null,
            CarbonImmutable::now()->startOfMonth(),
            CarbonImmutable::now()->endOfMonth(),
        );
        $this->actingAsDashboardUser($user, $tenant);
        $html = Livewire::test(GreplioAttentionWidget::class)->html();

        $this->assertSame(4.8, $metrics['stats']['canonical_average_rating']);
        $this->assertSame(250, $metrics['stats']['canonical_total_reviews']);
        $this->assertStringNotContainsString('rating-distribution', $html);
        $this->assertStringNotContainsString('Average Rating 1.00', $html);
    }

    /**
     * @return array{0: mixed, 1: mixed, 2: Location}
     */
    private function tenantUserWithLocation(string $locationName = 'Downtown'): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => $locationName]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
        ]);
        $this->assignLocation($tenant, $user, $location);

        return [$tenant, $user, $location];
    }

    private function assignLocation(mixed $tenant, mixed $user, Location $location): void
    {
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    private function actingAsDashboardUser(mixed $user, mixed $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
