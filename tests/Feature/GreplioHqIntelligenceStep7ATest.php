<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\HqIntelligence;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WeeklyReportDelivery;
use App\Services\Greplio\BusinessIssueManagerService;
use App\Services\Greplio\GreplioHqIntelligenceService;
use App\Services\Greplio\GreplioWeeklyExecutiveReportBuilder;
use App\Services\TenantPermissionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;

/**
 * Step 7A — Multi-Location HQ Intelligence + Proof of Value V1.
 *
 * Deterministic portfolio aggregation, bounded HQ priorities, cross-location
 * issue patterns, peer benchmarks, proof counts/timeline, weekly report
 * preview. No provider/AI calls, no writes on render, no causation.
 */
class GreplioHqIntelligenceStep7ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_growth.enabled', false);
        config()->set('services.greplio.review_growth.low_velocity_threshold', 5);
        config()->set('services.greplio.review_growth.issue_min_current_reviews', 2);
        config()->set('greplio.auto_setup_sync_enabled', false);

        Http::preventStrayRequests();
    }

    public function test_all_active_authorized_locations_included_inactive_excluded(): void
    {
        $tenant = $this->createTenant();
        $active = $this->location($tenant, 'Active One');
        $this->location($tenant, 'Inactive One', LocationStatus::INACTIVE);
        $user = $this->adminFor($tenant);

        $hq = $this->hq()->intelligenceFor($tenant, $user);

        $this->assertSame(1, $hq['total_locations']);
        $this->assertSame('Active One', $hq['locations'][0]['location_name']);
    }

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $this->location($tenantA, 'Alpha');
        $tenantB = $this->createTenant();
        $this->location($tenantB, 'Beta');

        $hq = $this->hq()->intelligenceFor($tenantA, $this->adminFor($tenantA));

        $this->assertSame(['Alpha'], collect($hq['locations'])->pluck('location_name')->all());
    }

    public function test_restricted_location_access_respected(): void
    {
        $tenant = $this->createTenant();
        $first = $this->location($tenant, 'First');
        $this->location($tenant, 'Second');
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_LOCATION_MANAGER);
        LocationUserAssignment::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'location_id' => $first->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
        ]);
        config()->set('app.teams_enabled', false);

        $hq = $this->hq()->intelligenceFor($tenant, $user);

        $this->assertSame(['First'], collect($hq['locations'])->pluck('location_name')->all());
    }

    public function test_reputation_risk_location_outranks_growth_in_hq_priorities(): void
    {
        $tenant = $this->createTenant();
        $risky = $this->location($tenant, 'Risky Spot');
        $this->themedReviews($risky, 'wait_time', 10, now()->subDays(5));
        $this->themedReviews($risky, 'wait_time', 8, now()->subDays(40));
        $this->issues()->refresh($tenant);
        $growth = $this->location($tenant, 'Growth Spot');
        $this->profile($growth);
        $this->reviews($growth, 2, now()->subDays(10));
        Review::query()->where('tenant_id', $tenant->id)->where('location_id', $growth->id)->update(['is_answered' => true, 'has_owner_answer' => true]);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertNotEmpty($hq['priority_locations']);
        $this->assertSame('Risky Spot', $hq['priority_locations'][0]['location_name']);
        $this->assertLessThanOrEqual(5, count($hq['priority_locations']));
    }

    public function test_cross_location_issue_aggregated_and_bounded(): void
    {
        $tenant = $this->createTenant();
        $a = $this->location($tenant, 'A');
        $b = $this->location($tenant, 'B');
        $c = $this->location($tenant, 'C');
        foreach ([$a, $b, $c] as $location) {
            $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
            $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        }
        $this->themedReviews($a, 'staff', 3, now()->subDays(5));
        $this->themedReviews($a, 'staff', 1, now()->subDays(40));
        $this->issues()->refresh($tenant);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));

        $waitTime = collect($hq['organization_issues'])->firstWhere('issue_type', 'wait_time');
        $staff = collect($hq['organization_issues'])->firstWhere('issue_type', 'staff');
        $this->assertSame(3, $waitTime['locations_affected']);
        $this->assertSame(12, $waitTime['current_evidence_count']);
        $this->assertNull($staff);
        $this->assertLessThanOrEqual(3, count($hq['organization_issues']));
    }

    public function test_different_themes_not_merged(): void
    {
        $tenant = $this->createTenant();
        $a = $this->location($tenant, 'A');
        $b = $this->location($tenant, 'B');
        $c = $this->location($tenant, 'C');
        $d = $this->location($tenant, 'D');
        foreach ([$a, $b] as $location) {
            $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
            $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        }
        foreach ([$c, $d] as $location) {
            $this->themedReviews($location, 'staff', 4, now()->subDays(5));
            $this->themedReviews($location, 'staff', 2, now()->subDays(40));
        }
        $this->issues()->refresh($tenant);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));
        $types = collect($hq['organization_issues'])->pluck('issue_type')->all();

        sort($types);
        $this->assertSame(['staff', 'wait_time'], $types);
    }

    public function test_peer_benchmark_median_and_no_shaming_language(): void
    {
        $tenant = $this->createTenant();
        $a = $this->location($tenant, 'A');
        $this->profile($a);
        $this->reviews($a, 2, now()->subDays(10));
        Review::query()->where('tenant_id', $tenant->id)->where('location_id', $a->id)->update(['is_answered' => true, 'has_owner_answer' => true]);
        $b = $this->location($tenant, 'B');
        $this->profile($b);
        $this->reviews($b, 12, now()->subDays(5));
        Review::query()->where('tenant_id', $tenant->id)->where('location_id', $b->id)->update(['is_answered' => true, 'has_owner_answer' => true]);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertSame(7.0, $hq['peer_benchmarks']['review_velocity_median']);
        $json = json_encode($hq['peer_benchmarks']);
        $this->assertStringNotContainsString('worst', strtolower($json));
    }

    public function test_proof_counts_separate_stages_and_no_fake_roi(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertSame(1, $hq['proof']['issues_detected']);
        $this->assertSame(1, $hq['proof']['actions_prepared']);
        $this->assertSame(0, $hq['proof']['actions_completed']);
        $this->assertNull($hq['proof']['attributable_reviews']);
        $this->assertArrayNotHasKey('roi', $hq['proof']);
    }

    public function test_proof_counts_respect_date_period_filters(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);
        BusinessIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_type' => 'staff',
            'issue_key' => 'staff-'.uniqid(),
            'title' => 'Staff complaints',
            'status' => BusinessIssue::STATUS_OPEN,
            'created_at' => now()->subDays(60),
            'updated_at' => now()->subDays(60),
        ]);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));
        $counts = $hq['proof_counts'];

        $this->assertSame(1, $counts['7d']['issues_detected']);
        $this->assertSame(1, $counts['30d']['issues_detected']);
        $this->assertSame(2, $counts['all_time']['issues_detected']);
        $this->assertSame(1, $counts['30d']['actions_prepared']);
        $this->assertSame(0, $counts['30d']['actions_completed']);
    }

    public function test_proof_timeline_bounded_and_sorted(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));
        $timeline = $hq['proof_timeline'];

        $this->assertLessThanOrEqual(50, count($timeline));
        $dates = collect($timeline)->pluck('event_date')->values()->all();
        $this->assertSame($dates, collect($dates)->sortDesc()->values()->all());
    }

    public function test_recipient_source_reported_truthfully(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->profile($location);
        $this->reviews($location, 2, now()->subDays(10));
        Review::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->update(['is_answered' => true, 'has_owner_answer' => true]);

        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertFalse($hq['recipient_source_available']);
        $this->assertSame(0, $hq['review_growth']['recipients_available']);
        $this->assertSame(0, $hq['review_growth']['recipient_source_count']);
    }

    public function test_page_renders_with_zero_calls_and_zero_writes(): void
    {
        $tenant = $this->createTenant();
        $this->location($tenant, 'Only Spot');
        $user = $this->adminFor($tenant);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
        $before = BusinessIssue::query()->count();

        $html = (string) $this->get(HqIntelligence::getUrl([], true, 'dashboard', tenant: $tenant))->getContent();

        $this->assertStringContainsString('Portfolio status', $html);
        $this->assertStringContainsString('HQ priorities', $html);
        $this->assertSame($before, BusinessIssue::query()->count());
        Http::assertNothingSent();
    }

    public function test_weekly_report_preview_uses_canonical_facts_and_never_sends(): void
    {
        $tenant = $this->createTenant();
        $location = $this->location($tenant);
        $this->themedReviews($location, 'wait_time', 4, now()->subDays(5));
        $this->themedReviews($location, 'wait_time', 2, now()->subDays(40));
        $this->issues()->refresh($tenant);
        $user = $this->adminFor($tenant);

        $result = app(GreplioWeeklyExecutiveReportBuilder::class)->build($tenant, $user);
        $report = $result['report'];

        $this->assertSame('week', $report->period_type);
        $this->assertNotEmpty($report->summary_text);
        $this->assertArrayHasKey('proof', $report->metrics);
        $this->assertNotEmpty($report->recommended_actions);
        $this->assertStringContainsString('weekly-reports', $result['preview_url']);
        $this->assertSame(0, WeeklyReportDelivery::query()->where('weekly_report_id', $report->id)->count());
        Http::assertNothingSent();
    }

    public function test_inactive_location_excluded_from_portfolio_and_priorities(): void
    {
        $tenant = $this->createTenant();
        $this->location($tenant, 'Inactive', LocationStatus::INACTIVE);
        $hq = $this->hq()->intelligenceFor($tenant, $this->adminFor($tenant));

        $this->assertSame(0, $hq['total_locations']);
        $this->assertSame([], $hq['priority_locations']);
    }

    private function hq(): GreplioHqIntelligenceService
    {
        return app(GreplioHqIntelligenceService::class);
    }

    private function issues(): BusinessIssueManagerService
    {
        return app(BusinessIssueManagerService::class);
    }

    private function adminFor(Tenant $tenant): User
    {
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        return $user;
    }

    private function location(Tenant $tenant, ?string $name = null, string $status = LocationStatus::ACTIVE): Location
    {
        return Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => $name ?? 'Test Venue',
            'city' => 'Testville',
            'country' => 'US',
            'status' => $status,
            'latitude' => 40.7,
            'longitude' => -74.0,
        ]);
    }

    private function profile(Location $location): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'business_name' => $location->name,
            'rating' => 4.2,
            'review_count' => 100,
            'primary_category' => 'Bar',
            'synced_at' => now(),
        ]);
    }

    private function reviews(Location $location, int $count, Carbon $reviewedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 4,
                'reviewed_at' => $reviewedAt->copy()->addMinutes($i),
            ]);
        }
    }

    private function themedReviews(Location $location, string $theme, int $count, Carbon $reviewedAt): void
    {
        for ($i = 0; $i < $count; $i++) {
            $review = Review::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'rating' => 2,
                'reviewed_at' => $reviewedAt->copy()->addMinutes($i),
            ]);
            ReviewAnalysisResult::factory()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'review_id' => $review->id,
                'sentiment' => 'negative',
                'complaint_categories' => [$theme],
                'analyzed_at' => now(),
            ]);
        }
    }
}
