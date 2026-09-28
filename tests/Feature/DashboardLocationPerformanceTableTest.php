<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard as DashboardPage;
use App\Filament\Dashboard\Pages\Overview;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Filament\Dashboard\Widgets\LocationPerformanceTableWidget;
use App\Models\AlertNotificationDelivery;
use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\IndustryOnboardingSetting;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoEventPostIdea;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationUserAssignment;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestAssetScanEvent;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\LocationPerformanceTableService;
use App\Services\TenantPermissionService;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Livewire\Livewire;

class DashboardLocationPerformanceTableTest extends FeatureTest
{
    public function test_matrix_renders_empty_when_no_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('No locations yet', $html);
    }

    public function test_all_locations_period_matrix_appears_before_location_summary_table(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('data-greplio-all-locations-matrix-table', $html);
        $this->assertStringContainsString('data-greplio-location-summary-table', $html);
        $this->assertStringContainsString('Location summary', $html);
        $this->assertLessThan(
            strpos($html, 'data-greplio-location-summary-table'),
            strpos($html, 'data-greplio-all-locations-matrix-table'),
        );
        $this->assertLessThan(
            strpos($html, 'data-greplio-location-details-heading'),
            strpos($html, 'data-greplio-location-summary-table'),
        );
    }

    public function test_top_matrix_is_the_first_business_data_table(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('data-greplio-top-matrix', $html);
        $this->assertLessThan(
            strpos($html, 'data-greplio-location-summary-table'),
            strpos($html, 'data-greplio-top-matrix'),
        );
    }

    public function test_summary_table_has_all_locations_row_first(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Zulu Cafe']);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $summary = $this->firstSummaryHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertLessThan(
            strpos($summary, 'Zulu Cafe'),
            strpos($summary, 'All locations'),
        );
    }

    public function test_summary_table_contains_required_columns(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $summary = $this->firstSummaryHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        foreach ([
            'Location',
            'Rating',
            'Reviews',
            '7d reviews',
            '7d low-star',
            'Open risks',
            'Unanswered',
            'Drafts',
            'SEO/Event',
            'QR',
            'Invites',
            'Posts',
            'Open',
        ] as $label) {
            $this->assertStringContainsString($label, $summary, "Missing summary column: {$label}");
        }
    }

    public function test_summary_table_shows_current_rating_and_total_reviews(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc, ['rating' => 4.50, 'review_count' => 100]);
        $this->actingAsDashboardUser($user, $tenant);

        $summary = $this->firstSummaryHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringContainsString('4.50', $summary);
        $this->assertStringContainsString('100', $summary);
    }

    public function test_summary_table_uses_seven_day_review_and_low_star_counts(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 1,
            'created_at' => now()->subDays(2),
            'reviewed_at' => now()->subDays(2),
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 2,
            'created_at' => now()->subDays(3),
            'reviewed_at' => now()->subDays(3),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame(2, $locationCard['reviews_last_7d']);
        $this->assertSame(2, $locationCard['low_star_last_7d']);
    }

    public function test_summary_7d_values_match_matrix_7d_values_for_all_locations_and_each_location(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'rating' => 1,
            'created_at' => now()->subDays(2),
            'reviewed_at' => now()->subDays(2),
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locTwo->id,
            'rating' => 2,
            'created_at' => now()->subDays(3),
            'reviewed_at' => now()->subDays(3),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $cards = collect($data['cards']);
        $rollup = $cards->firstWhere('location_id', null);
        $locOneCard = $cards->firstWhere('location_id', $locOne->id);
        $locTwoCard = $cards->firstWhere('location_id', $locTwo->id);

        $this->assertSame($rollup['reviews_last_7d'], $rollup['metrics']['7d']['reviews_gained']);
        $this->assertSame(
            $rollup['low_star_last_7d'],
            $rollup['metrics']['7d']['star_counts'][1] + $rollup['metrics']['7d']['star_counts'][2],
        );
        $this->assertSame($locOneCard['reviews_last_7d'], $locOneCard['metrics']['7d']['reviews_gained']);
        $this->assertSame(
            $locOneCard['low_star_last_7d'],
            $locOneCard['metrics']['7d']['star_counts'][1] + $locOneCard['metrics']['7d']['star_counts'][2],
        );
        $this->assertSame($locTwoCard['reviews_last_7d'], $locTwoCard['metrics']['7d']['reviews_gained']);
        $this->assertSame(
            $locTwoCard['low_star_last_7d'],
            $locTwoCard['metrics']['7d']['star_counts'][1] + $locTwoCard['metrics']['7d']['star_counts'][2],
        );
    }

    public function test_per_location_cells_use_only_that_location(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'rating' => 5,
            'created_at' => now()->subDays(2),
            'reviewed_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $cards = collect($data['cards']);
        $locOneCard = $cards->firstWhere('location_id', $locOne->id);
        $locTwoCard = $cards->firstWhere('location_id', $locTwo->id);

        $this->assertSame(1, $locOneCard['metrics']['7d']['reviews_gained']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['reviews_gained']);
        $this->assertSame(1, $locOneCard['metrics']['7d']['star_counts'][5]);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['star_counts'][5]);
    }

    public function test_summary_table_uses_reliable_qr_and_invite_totals(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);

        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'scan_count' => 5,
        ]);
        ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'sent_count' => 7,
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame(5, $locationCard['qr_total_scans']);
        $this->assertSame(7, $locationCard['invites_sent']);
        $this->assertNull($locationCard['posts_posted']);
    }

    public function test_admin_sees_all_tenant_location_rows(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'First Location']);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second Location']);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        $this->actingAsDashboardUser($user, $tenant);

        $summary = $this->firstSummaryHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringContainsString('First Location', $summary);
        $this->assertStringContainsString('Second Location', $summary);
    }

    public function test_staff_sees_only_assigned_location_rows(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Visible Loc']);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Hidden Loc']);
        $this->createSnapshot($tenant, $locOne);

        LocationUserAssignment::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'location_id' => $locOne->id,
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('Visible Loc', $html);
        $this->assertStringNotContainsString('Hidden Loc', $html);
        $this->assertSame(2, substr_count($html, 'data-greplio-period-matrix-table'));
    }

    public function test_cross_tenant_location_rows_are_hidden(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Tenant One Cafe']);
        Location::factory()->create(['tenant_id' => $otherTenant->id, 'name' => 'Tenant Two Cafe']);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('Tenant One Cafe', $html);
        $this->assertStringNotContainsString('Tenant Two Cafe', $html);
    }

    public function test_all_five_period_columns_render(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        foreach (['1 day', '7 days', '3 months', '6 months', '12 months'] as $label) {
            $this->assertStringContainsString($label, $matrix);
        }
    }

    public function test_required_metric_rows_render(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        foreach ([
            'Starting rating',
            'Rating change',
            'Rating change %',
            'New reviews',
            'Review growth %',
            'New risk alerts',
            'New reply drafts',
            'New reportable reviews',
            'New staff tasks',
            'Notifications sent',
            'New QR assets',
            'Review invitations sent',
            'New SEO suggestions',
            'New event post ideas',
            'Posts posted',
            'QR scans',
            'Reported 1★ reviews',
            '1★ reviews',
            '2★ reviews',
            '3★ reviews',
            '4★ reviews',
            '5★ reviews',
        ] as $label) {
            $this->assertStringContainsString($label, $matrix, "Missing matrix row: {$label}");
        }

        $this->assertStringNotContainsString('Rating then', $matrix);
        $this->assertStringNotContainsString('Rating at start', $matrix);
        $this->assertStringNotContainsString('Reviews gained', $matrix);
        $this->assertStringNotContainsString('New SEO/Event ideas', $matrix);
        $this->assertStringNotContainsString('New growth ideas', $matrix);
    }

    public function test_matrix_row_order_prioritizes_reputation_then_activity_then_risk_and_breakdown(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertLessThan(strpos($matrix, 'Rating change'), strpos($matrix, 'Starting rating'));
        $this->assertLessThan(strpos($matrix, 'Rating change %'), strpos($matrix, 'Rating change'));
        $this->assertLessThan(strpos($matrix, 'New reviews'), strpos($matrix, 'Rating change %'));
        $this->assertLessThan(strpos($matrix, 'Review growth %'), strpos($matrix, 'New reviews'));
        $this->assertLessThan(strpos($matrix, 'New risk alerts'), strpos($matrix, 'Review growth %'));
        $this->assertLessThan(strpos($matrix, 'New reply drafts'), strpos($matrix, 'New risk alerts'));
        $this->assertLessThan(strpos($matrix, 'New reportable reviews'), strpos($matrix, 'New reply drafts'));
        $this->assertLessThan(strpos($matrix, 'New staff tasks'), strpos($matrix, 'New reportable reviews'));
        $this->assertLessThan(strpos($matrix, 'Notifications sent'), strpos($matrix, 'New staff tasks'));
        $this->assertLessThan(strpos($matrix, 'New QR assets'), strpos($matrix, 'Notifications sent'));
        $this->assertLessThan(strpos($matrix, 'New SEO suggestions'), strpos($matrix, 'Review invitations sent'));
        $this->assertLessThan(strpos($matrix, 'New event post ideas'), strpos($matrix, 'New SEO suggestions'));
        $this->assertLessThan(strpos($matrix, 'Reported 1★ reviews'), strpos($matrix, 'QR scans'));
        $this->assertLessThan(strpos($matrix, '1★ reviews'), strpos($matrix, 'Reported 1★ reviews'));
    }

    public function test_matrix_group_labels_render(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        foreach (['Reputation', 'Greplio activity', 'Risk actions', 'Review breakdown'] as $group) {
            $this->assertStringContainsString($group, $matrix, "Missing matrix group: {$group}");
        }
    }

    public function test_table_headers_have_strong_visual_classes(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringContainsString('font-bold', $matrix);
        $this->assertStringContainsString('tracking-wide', $matrix);
        $this->assertStringContainsString('text-gray-900', $matrix);
        $this->assertStringContainsString('dark:text-white', $matrix);
    }

    public function test_section_headers_have_distinct_visual_classes(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringContainsString('border-t', $matrix);
        $this->assertStringContainsString('bg-gray-100', $matrix);
        $this->assertStringContainsString('font-bold', $matrix);
        $this->assertStringContainsString('uppercase', $matrix);
    }

    public function test_matrix_metric_tones_use_static_readability_classes(): void
    {
        $widget = new LocationPerformanceTableWidget;

        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['rating_change' => 0.5], 'rating_change'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['rating_change' => -0.5], 'rating_change'));
        $this->assertStringContainsString('text-gray-700', $widget->metricTone(['rating_change' => 0.0], 'rating_change'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['rating_change_percent' => 5.0], 'rating_change_percent'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['rating_change_percent' => -5.0], 'rating_change_percent'));
        $this->assertStringContainsString('text-gray-700', $widget->metricTone(['rating_change_percent' => 0.0], 'rating_change_percent'));
        $this->assertStringContainsString('text-gray-400', $widget->metricTone(['rating_change_percent' => null], 'rating_change_percent'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['reviews_gained' => 2], 'reviews_gained'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['reviews_gained' => -2], 'reviews_gained'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['review_growth_percent' => 5.0], 'review_growth_percent'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['review_growth_percent' => -5.0], 'review_growth_percent'));
        $this->assertStringContainsString('text-gray-700', $widget->metricTone(['review_growth_percent' => 0.0], 'review_growth_percent'));
        $this->assertStringContainsString('text-gray-400', $widget->metricTone(['review_growth_percent' => null], 'review_growth_percent'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['new_risk_alerts' => 1], 'new_risk_alerts'));
        $this->assertStringContainsString('text-orange-600', $widget->metricTone(['new_reply_drafts' => 1], 'new_reply_drafts'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['new_reportable_reviews' => 1], 'new_reportable_reviews'));
        $this->assertStringContainsString('text-orange-600', $widget->metricTone(['new_staff_tasks' => 1], 'new_staff_tasks'));
        $this->assertStringContainsString('text-blue-600', $widget->metricTone(['notifications_sent' => 1], 'notifications_sent'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['new_qr_assets' => 1], 'new_qr_assets'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['invitations_sent' => 1], 'invitations_sent'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['posts_posted' => 1], 'posts_posted'));
        $this->assertStringContainsString('text-blue-600', $widget->metricTone(['new_seo_suggestions' => 1], 'new_seo_suggestions'));
        $this->assertStringContainsString('text-blue-600', $widget->metricTone(['new_event_post_ideas' => 1], 'new_event_post_ideas'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['star_counts' => [1 => 1, 2 => 0, 3 => 0, 4 => 0, 5 => 0]], 'star_1'));
        $this->assertStringContainsString('text-orange-600', $widget->metricTone(['star_counts' => [1 => 0, 2 => 1, 3 => 0, 4 => 0, 5 => 0]], 'star_2'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['star_counts' => [1 => 0, 2 => 0, 3 => 0, 4 => 1, 5 => 0]], 'star_4'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['star_counts' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 1]], 'star_5'));
        $this->assertStringContainsString('text-red-600', $widget->metricTone(['reported_1star' => 1], 'reported_1star'));
        $this->assertStringContainsString('text-emerald-600', $widget->metricTone(['qr_scans' => 1], 'qr_scans'));
        $this->assertStringContainsString('text-gray-700', $widget->metricTone(['qr_scans' => 0], 'qr_scans'));
    }

    public function test_metric_and_period_tooltips_render(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('Google rating from the latest snapshot before this period started.', $html);
        $this->assertStringContainsString('Last rolling 24 hours through now.', $html);
        $this->assertStringContainsString('Current rating minus the rating at the start of this period.', $html);
        $this->assertStringContainsString('Percentage change in Google rating relative to the rating at the start of this period.', $html);
        $this->assertStringContainsString('New synced reviews created during this rolling period.', $html);
        $this->assertStringContainsString('Percentage growth in total Google reviews relative to the review count at the start of this period.', $html);
        $this->assertStringContainsString('Risk alerts opened during this rolling period.', $html);
        $this->assertStringContainsString('AI-assisted reply drafts created during this rolling period.', $html);
        $this->assertStringContainsString('Reviews identified as potentially reportable during this rolling period.', $html);
        $this->assertStringContainsString('Staff tasks created during this rolling period.', $html);
        $this->assertStringContainsString('Greplio notifications delivered during this rolling period.', $html);
        $this->assertStringContainsString('Review QR assets created during this rolling period.', $html);
        $this->assertStringContainsString('Known latest QR scan per review asset during this rolling period. Per-scan event history is not tracked yet.', $html);
        $this->assertStringContainsString('Review invitations sent during this rolling period.', $html);
        $this->assertStringContainsString('Local SEO suggestions created during this rolling period.', $html);
        $this->assertStringContainsString('Local event post ideas created during this rolling period.', $html);
        $this->assertStringContainsString('Published Google posts during this rolling period.', $html);
        $this->assertStringContainsString('New synced reviews by star rating during this rolling period.', $html);
        $this->assertStringContainsString('title=', $html);
        $this->assertStringContainsString('aria-label=', $html);
    }

    public function test_summary_readability_classes_render_for_risk_warning_and_opportunity(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $riskReview = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id, 'rating' => 1]);
        ReviewRiskAlert::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id, 'review_id' => $riskReview->id]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'is_answered' => false,
            'created_at' => now()->subDays(2),
            'reviewed_at' => now()->subDays(2),
        ]);
        ReviewReplyDraft::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        LocationSeoSuggestion::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id, 'status' => 'suggested']);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('text-red-600', $html);
        $this->assertStringContainsString('text-orange-600', $html);
        $this->assertStringContainsString('text-blue-600', $html);
        $this->assertStringContainsString('text-emerald-600', $html);
    }

    public function test_per_location_matrix_includes_rating_row(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstPerLocationMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringContainsString('Rating', $matrix);
        $this->assertStringContainsString('Starting rating', $matrix);
        $this->assertStringContainsString('Rating change', $matrix);
    }

    public function test_per_location_matrix_has_the_same_columns_and_rows_as_all_locations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstPerLocationMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        foreach (['Metric', '1 day', '7 days', '3 months', '6 months', '12 months'] as $column) {
            $this->assertStringContainsString($column, $matrix, "Missing per-location column: {$column}");
        }

        foreach ([
            'Starting rating',
            'Rating change',
            'Rating change %',
            'New reviews',
            'Review growth %',
            'New risk alerts',
            'New reply drafts',
            'New reportable reviews',
            'New staff tasks',
            'Notifications sent',
            'New QR assets',
            'Review invitations sent',
            'New SEO suggestions',
            'New event post ideas',
            'Posts posted',
            'QR scans',
            'Reported 1★ reviews',
            '1★ reviews',
            '2★ reviews',
            '3★ reviews',
            '4★ reviews',
            '5★ reviews',
        ] as $row) {
            $this->assertStringContainsString($row, $matrix, "Missing per-location row: {$row}");
        }
    }

    public function test_each_accessible_location_has_one_matrix_without_duplicate_all_locations_matrix(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'First Location']);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Second Location']);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertSame(1, substr_count($html, 'data-greplio-all-locations-matrix-table'));
        $this->assertSame(3, substr_count($html, 'data-greplio-period-matrix-table'));
    }

    public function test_missing_baseline_rating_renders_hyphen(): void
    {
        $widget = new LocationPerformanceTableWidget;

        $this->assertSame('-', $widget->metricCell(['rating' => null], 'rating'));
    }

    public function test_zero_rating_change_renders_zero_with_two_decimals(): void
    {
        $widget = new LocationPerformanceTableWidget;

        $this->assertSame('0.00', $widget->metricCell(['rating_change' => 0.0], 'rating_change'));
    }

    public function test_period_start_is_rolling_and_inclusive_with_exclusive_baseline(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-12 12:00:00'));

        try {
            $tenant = $this->createTenant();
            $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
            $boundary = CarbonImmutable::parse('2026-08-11 12:00:00');

            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.50,
                'review_count' => 110,
                'synced_at' => CarbonImmutable::now(),
            ]);
            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.00,
                'review_count' => 100,
                'synced_at' => $boundary,
            ]);

            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'rating' => 5,
                'created_at' => $boundary,
                'reviewed_at' => $boundary,
            ]);
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'rating' => 4,
                'created_at' => $boundary->subMinute(),
                'reviewed_at' => $boundary->subMinute(),
            ]);

            $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(1, $locationCard['metrics']['1d']['reviews_gained']);
            $this->assertNull($locationCard['metrics']['1d']['rating']);
            $this->assertNull($locationCard['metrics']['1d']['rating_change']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_1_day_window_uses_rolling_boundaries(): void
    {
        $this->assertRollingPeriodCount(
            '1d',
            CarbonImmutable::parse('2026-08-12 12:00:00'),
            CarbonImmutable::parse('2026-08-11 12:00:00'),
        );
    }

    public function test_7_day_window_uses_rolling_boundaries(): void
    {
        $this->assertRollingPeriodCount(
            '7d',
            CarbonImmutable::parse('2026-08-12 12:00:00'),
            CarbonImmutable::parse('2026-08-05 12:00:00'),
        );
    }

    public function test_3_month_window_uses_rolling_boundaries(): void
    {
        $this->assertRollingPeriodCount(
            '3m',
            CarbonImmutable::parse('2026-08-12 12:00:00'),
            CarbonImmutable::parse('2026-05-12 12:00:00'),
        );
    }

    public function test_6_month_window_uses_rolling_boundaries(): void
    {
        $this->assertRollingPeriodCount(
            '6m',
            CarbonImmutable::parse('2026-08-12 12:00:00'),
            CarbonImmutable::parse('2026-02-12 12:00:00'),
        );
    }

    public function test_12_month_window_uses_rolling_boundaries(): void
    {
        $this->assertRollingPeriodCount(
            '12m',
            CarbonImmutable::parse('2026-08-12 12:00:00'),
            CarbonImmutable::parse('2025-08-12 12:00:00'),
        );
    }

    public function test_new_staff_tasks_follow_all_rolling_boundaries(): void
    {
        $periods = [
            ['1d', '2026-08-12 12:00:00', '2026-08-11 12:00:00'],
            ['7d', '2026-08-12 12:00:00', '2026-08-05 12:00:00'],
            ['3m', '2026-08-12 12:00:00', '2026-05-12 12:00:00'],
            ['6m', '2026-08-12 12:00:00', '2026-02-12 12:00:00'],
            ['12m', '2026-08-12 12:00:00', '2025-08-12 12:00:00'],
        ];

        foreach ($periods as [$periodKey, $now, $start]) {
            $this->assertNewStaffTaskBoundary(
                $periodKey,
                CarbonImmutable::parse($now),
                CarbonImmutable::parse($start),
            );
        }
    }

    public function test_moving_frozen_time_forward_updates_rolling_windows(): void
    {
        $firstNow = CarbonImmutable::parse('2026-08-12 12:00:00');
        $secondNow = $firstNow->addDay();
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);

        CarbonImmutable::setTestNow($firstNow);

        try {
            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.50,
                'review_count' => 110,
                'synced_at' => $firstNow,
            ]);
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'rating' => 5,
                'created_at' => $firstNow->subHours(23),
                'reviewed_at' => $firstNow->subHours(23),
            ]);

            $firstData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $firstCard = collect($firstData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(1, $firstCard['metrics']['1d']['reviews_gained']);

            CarbonImmutable::setTestNow($secondNow);

            $secondData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $secondCard = collect($secondData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(0, $secondCard['metrics']['1d']['reviews_gained']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_moving_frozen_time_forward_updates_new_staff_tasks(): void
    {
        $firstNow = CarbonImmutable::parse('2026-08-12 12:00:00');
        $secondNow = $firstNow->addDay();
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);

        CarbonImmutable::setTestNow($firstNow);

        try {
            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.50,
                'review_count' => 110,
                'synced_at' => $firstNow,
            ]);
            ReputationTask::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'created_at' => $firstNow->subHours(23),
            ]);

            $firstData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $firstCard = collect($firstData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(1, $firstCard['metrics']['1d']['new_staff_tasks']);

            CarbonImmutable::setTestNow($secondNow);

            $secondData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $secondCard = collect($secondData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(0, $secondCard['metrics']['1d']['new_staff_tasks']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_rating_change_updates_when_current_snapshot_changes(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.00,
            'review_count' => 100,
            'synced_at' => now()->subDays(8),
        ]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.50,
            'review_count' => 110,
            'synced_at' => now(),
        ]);

        $firstData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $firstCard = collect($firstData['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame(0.5, $firstCard['metrics']['7d']['rating_change']);

        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.20,
            'review_count' => 120,
            'synced_at' => now(),
        ]);

        $secondData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $secondCard = collect($secondData['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame(0.2, $secondCard['metrics']['7d']['rating_change']);
    }

    public function test_reported_1star_excludes_manually_reported_non_1star_reviews(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);

        $oneStar = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 1,
            'created_at' => now()->subDay(),
            'reviewed_at' => now()->subDay(),
        ]);
        $fiveStar = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 5,
            'created_at' => now()->subDay(),
            'reviewed_at' => now()->subDay(),
        ]);

        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'review_id' => $oneStar->id,
            'rating' => 1,
            'manually_reported_at' => now()->subHour(),
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'review_id' => $fiveStar->id,
            'rating' => 5,
            'manually_reported_at' => now()->subHour(),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame(1, $locationCard['metrics']['1d']['reported_1star']);
    }

    public function test_new_risk_alerts_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'rating' => 1,
            'created_at' => now()->subDays(2),
        ]);
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'review_id' => $review->id,
            'detected_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['new_risk_alerts']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['new_risk_alerts']);
        $this->assertSame(1, $rollup['metrics']['7d']['new_risk_alerts']);
    }

    public function test_new_reply_drafts_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'created_at' => now()->subDays(2),
        ]);
        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'review_id' => $review->id,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['new_reply_drafts']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['new_reply_drafts']);
        $this->assertSame(1, $rollup['metrics']['7d']['new_reply_drafts']);
    }

    public function test_new_reportable_reviews_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'rating' => 1,
            'created_at' => now()->subDays(2),
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'review_id' => $review->id,
            'status' => ReviewReportabilityStatus::LIKELY_REPORTABLE,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['new_reportable_reviews']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['new_reportable_reviews']);
        $this->assertSame(1, $rollup['metrics']['7d']['new_reportable_reviews']);
    }

    public function test_new_staff_tasks_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        ReputationTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['new_staff_tasks']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['new_staff_tasks']);
        $this->assertSame(1, $rollup['metrics']['7d']['new_staff_tasks']);
    }

    public function test_notifications_sent_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        $alert = GreplioAlert::factory()->forLocation($locOne)->create();
        AlertNotificationDelivery::factory()->create([
            'tenant_id' => $tenant->id,
            'greplio_alert_id' => $alert->id,
            'status' => AlertNotificationDeliveryStatus::SENT,
            'sent_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['notifications_sent']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['notifications_sent']);
        $this->assertSame(1, $rollup['metrics']['7d']['notifications_sent']);
    }

    public function test_new_qr_assets_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['new_qr_assets']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['new_qr_assets']);
        $this->assertSame(1, $rollup['metrics']['7d']['new_qr_assets']);
    }

    public function test_qr_scan_count_one_is_attributed_to_last_scanned_at_periods(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-14 12:00:00'));

        try {
            $tenant = $this->createTenant();
            $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
            $this->createSnapshot($tenant, $loc, ['synced_at' => CarbonImmutable::now()]);

            ReviewRequestAsset::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scan_count' => 1,
                'last_scanned_at' => CarbonImmutable::parse('2026-08-02 16:18:35'),
            ]);

            $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
            $rollup = collect($data['cards'])->firstWhere('location_id', null);

            $this->assertSame([0, 0, 1, 1, 1], $this->qrScanPeriodCounts($locationCard));
            $this->assertSame([0, 0, 1, 1, 1], $this->qrScanPeriodCounts($rollup));
            $this->assertSame(1, $locationCard['qr_total_scans']);
            $this->assertSame(1, $rollup['qr_total_scans']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_qr_scan_count_zero_is_zero_for_every_period(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);

        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'scan_count' => 0,
            'last_scanned_at' => null,
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($locationCard));
        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($rollup));
    }

    public function test_qr_scan_rollup_sums_known_latest_scans_across_visible_locations(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);

        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'scan_count' => 1,
            'last_scanned_at' => now()->subDays(3),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);

        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($rollup));
        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($locOneCard));
        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($locTwoCard));

        foreach (['1d', '7d', '3m', '6m', '12m'] as $periodKey) {
            $visibleTotal = $locOneCard['metrics'][$periodKey]['qr_scans']
                + $locTwoCard['metrics'][$periodKey]['qr_scans'];

            $this->assertSame($visibleTotal, $rollup['metrics'][$periodKey]['qr_scans']);
        }
    }

    public function test_qr_scan_period_counts_exclude_cross_tenant_asset(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLoc = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        $this->createSnapshot($tenant, $loc);

        ReviewRequestAsset::factory()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLoc->id,
            'scan_count' => 1,
            'last_scanned_at' => now()->subDays(3),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($locationCard));
        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($rollup));
    }

    public function test_staff_qr_scan_period_counts_use_only_assigned_location_ids(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $visibleLoc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hiddenLoc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $visibleLoc);
        $this->createSnapshot($tenant, $hiddenLoc);

        LocationUserAssignment::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'location_id' => $visibleLoc->id,
        ]);

        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visibleLoc->id,
            'scan_count' => 1,
            'last_scanned_at' => now()->subDays(3),
        ]);
        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $hiddenLoc->id,
            'scan_count' => 1,
            'last_scanned_at' => now()->subDays(3),
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $locationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
        $data = app(LocationPerformanceTableService::class)->build($tenant->id, $locationIds);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);
        $visibleCard = collect($data['cards'])->firstWhere('location_id', $visibleLoc->id);

        $this->assertSame([$visibleLoc->id], $locationIds);
        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($visibleCard));
        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($rollup));
        $this->assertNull(collect($data['cards'])->firstWhere('location_id', $hiddenLoc->id));
    }

    public function test_qr_scan_count_greater_than_one_does_not_fabricate_history(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);

        ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'scan_count' => 7,
            'last_scanned_at' => now()->subDays(3),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($locationCard));
        $this->assertSame(7, $locationCard['qr_total_scans']);
        $this->assertSame(0, $locationCard['metrics']['3m']['qr_scans']);
        $this->assertSame(0, $locationCard['metrics']['6m']['qr_scans']);
        $this->assertSame(0, $locationCard['metrics']['12m']['qr_scans']);
    }

    public function test_qr_scan_periods_follow_all_rolling_boundaries(): void
    {
        $periods = [
            ['1d', '2026-08-12 12:00:00', '2026-08-11 12:00:00'],
            ['7d', '2026-08-12 12:00:00', '2026-08-05 12:00:00'],
            ['3m', '2026-08-12 12:00:00', '2026-05-12 12:00:00'],
            ['6m', '2026-08-12 12:00:00', '2026-02-12 12:00:00'],
            ['12m', '2026-08-12 12:00:00', '2025-08-12 12:00:00'],
        ];

        foreach ($periods as [$periodKey, $now, $start]) {
            $this->assertQrScanBoundary(
                $periodKey,
                CarbonImmutable::parse($now),
                CarbonImmutable::parse($start),
            );
        }
    }

    public function test_moving_frozen_time_forward_updates_qr_scan_cells(): void
    {
        $firstNow = CarbonImmutable::parse('2026-08-12 12:00:00');
        $secondNow = $firstNow->addDay();
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);

        CarbonImmutable::setTestNow($firstNow);

        try {
            $this->createSnapshot($tenant, $loc, ['synced_at' => $firstNow]);
            ReviewRequestAsset::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scan_count' => 1,
                'last_scanned_at' => $firstNow->subHours(23),
            ]);

            $firstData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $firstCard = collect($firstData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(1, $firstCard['metrics']['1d']['qr_scans']);
            $this->assertSame(1, $firstCard['metrics']['7d']['qr_scans']);

            CarbonImmutable::setTestNow($secondNow);

            $secondData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $secondCard = collect($secondData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(0, $secondCard['metrics']['1d']['qr_scans']);
            $this->assertSame(1, $secondCard['metrics']['7d']['qr_scans']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_qr_scan_event_rows_are_counted_in_each_period(): void
    {
        $periods = [
            ['1d', '2026-08-12 12:00:00', '2026-08-11 12:00:00'],
            ['7d', '2026-08-12 12:00:00', '2026-08-05 12:00:00'],
            ['3m', '2026-08-12 12:00:00', '2026-05-12 12:00:00'],
            ['6m', '2026-08-12 12:00:00', '2026-02-12 12:00:00'],
            ['12m', '2026-08-12 12:00:00', '2025-08-12 12:00:00'],
        ];

        foreach ($periods as [$periodKey, $now, $start]) {
            $this->assertQrScanEventBoundary(
                $periodKey,
                CarbonImmutable::parse($now),
                CarbonImmutable::parse($start),
            );
        }
    }

    public function test_qr_scan_legacy_fallback_is_not_double_counted_when_event_exists(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);

        $asset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'scan_count' => 1,
            'last_scanned_at' => now()->subDays(3),
        ]);
        ReviewRequestAssetScanEvent::factory()->create([
            'review_request_asset_id' => $asset->id,
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'scanned_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($locationCard));
        $this->assertSame(1, $locationCard['qr_total_scans']);
    }

    public function test_qr_scan_event_rollup_sums_visible_location_values(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);

        $assetOne = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
        ]);
        $assetTwo = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locTwo->id,
        ]);

        ReviewRequestAssetScanEvent::factory()->create([
            'review_request_asset_id' => $assetOne->id,
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'scanned_at' => now()->subDays(2),
        ]);
        ReviewRequestAssetScanEvent::factory()->create([
            'review_request_asset_id' => $assetTwo->id,
            'tenant_id' => $tenant->id,
            'location_id' => $locTwo->id,
            'scanned_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($locOneCard));
        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($locTwoCard));
        $this->assertSame([0, 2, 2, 2, 2], $this->qrScanPeriodCounts($rollup));
    }

    public function test_staff_qr_scan_event_counts_use_only_assigned_location_ids(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS]);
        $visibleLoc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hiddenLoc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $visibleLoc);
        $this->createSnapshot($tenant, $hiddenLoc);

        LocationUserAssignment::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'location_id' => $visibleLoc->id,
        ]);

        $visibleAsset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visibleLoc->id,
        ]);
        $hiddenAsset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $hiddenLoc->id,
        ]);

        ReviewRequestAssetScanEvent::factory()->create([
            'review_request_asset_id' => $visibleAsset->id,
            'tenant_id' => $tenant->id,
            'location_id' => $visibleLoc->id,
            'scanned_at' => now()->subDays(3),
        ]);
        ReviewRequestAssetScanEvent::factory()->create([
            'review_request_asset_id' => $hiddenAsset->id,
            'tenant_id' => $tenant->id,
            'location_id' => $hiddenLoc->id,
            'scanned_at' => now()->subDays(3),
        ]);

        $this->actingAsDashboardUser($user, $tenant);

        $locationIds = LocationScopedDashboardResource::locationIds()
            ->map(fn (int|string $id): int => (int) $id)
            ->all();
        $data = app(LocationPerformanceTableService::class)->build($tenant->id, $locationIds);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);
        $visibleCard = collect($data['cards'])->firstWhere('location_id', $visibleLoc->id);

        $this->assertSame([$visibleLoc->id], $locationIds);
        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($visibleCard));
        $this->assertSame([0, 1, 1, 1, 1], $this->qrScanPeriodCounts($rollup));
        $this->assertNull(collect($data['cards'])->firstWhere('location_id', $hiddenLoc->id));
    }

    public function test_qr_scan_event_period_counts_exclude_cross_tenant_events(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLoc = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        $this->createSnapshot($tenant, $loc);

        $otherAsset = ReviewRequestAsset::factory()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLoc->id,
        ]);
        ReviewRequestAssetScanEvent::factory()->create([
            'review_request_asset_id' => $otherAsset->id,
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLoc->id,
            'scanned_at' => now()->subDays(3),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($locationCard));
        $this->assertSame([0, 0, 0, 0, 0], $this->qrScanPeriodCounts($rollup));
    }

    public function test_moving_frozen_time_forward_updates_qr_scan_event_cells(): void
    {
        $firstNow = CarbonImmutable::parse('2026-08-12 12:00:00');
        $secondNow = $firstNow->addDay();
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);

        CarbonImmutable::setTestNow($firstNow);

        try {
            $this->createSnapshot($tenant, $loc, ['synced_at' => $firstNow]);
            $asset = ReviewRequestAsset::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
            ]);
            ReviewRequestAssetScanEvent::factory()->create([
                'review_request_asset_id' => $asset->id,
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scanned_at' => $firstNow->subHours(23),
            ]);

            $firstData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $firstCard = collect($firstData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(1, $firstCard['metrics']['1d']['qr_scans']);
            $this->assertSame(1, $firstCard['metrics']['7d']['qr_scans']);

            CarbonImmutable::setTestNow($secondNow);

            $secondData = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $secondCard = collect($secondData['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(0, $secondCard['metrics']['1d']['qr_scans']);
            $this->assertSame(1, $secondCard['metrics']['7d']['qr_scans']);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_new_seo_suggestions_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['new_seo_suggestions']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['new_seo_suggestions']);
        $this->assertSame(1, $rollup['metrics']['7d']['new_seo_suggestions']);
    }

    public function test_new_event_post_ideas_are_counted_scoped_and_rolled_up(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne);
        $this->createSnapshot($tenant, $locTwo);
        LocationSeoEventPostIdea::create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'idea_key' => 'test-idea-'.$locOne->id,
            'title' => 'Test event post idea',
            'generated_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $locOneCard = collect($data['cards'])->firstWhere('location_id', $locOne->id);
        $locTwoCard = collect($data['cards'])->firstWhere('location_id', $locTwo->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locOneCard['metrics']['7d']['new_event_post_ideas']);
        $this->assertSame(0, $locTwoCard['metrics']['7d']['new_event_post_ideas']);
        $this->assertSame(1, $rollup['metrics']['7d']['new_event_post_ideas']);
    }

    public function test_new_activity_metrics_exclude_cross_tenant_data(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $otherLoc = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        $this->createSnapshot($tenant, $loc);
        ReputationTask::factory()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLoc->id,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(0, $locationCard['metrics']['7d']['new_staff_tasks']);
        $this->assertSame(0, $rollup['metrics']['7d']['new_staff_tasks']);
    }

    public function test_period_invitations_sent_and_posts_posted_are_supported(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
        ]);
        ReviewRequestCampaignRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
            'location_id' => $loc->id,
            'sent_at' => now()->subDay(),
        ]);
        LocationBusinessPost::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'post_date' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locationCard['metrics']['7d']['invitations_sent']);
        $this->assertSame(1, $locationCard['metrics']['7d']['posts_posted']);
        $this->assertSame(1, $rollup['metrics']['7d']['invitations_sent']);
        $this->assertSame(1, $rollup['metrics']['7d']['posts_posted']);
    }

    public function test_summary_seo_event_count_uses_pending_seo_suggestions(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'status' => 'suggested',
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'status' => 'completed',
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(1, $locationCard['seo_event_count']);
        $this->assertSame(1, $rollup['seo_event_count']);
    }

    public function test_summary_seo_event_count_includes_event_opportunities(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'status' => 'suggested',
        ]);
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'status' => 'discovered',
            'event_date' => now()->addDays(3)->toDateString(),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(2, $locationCard['seo_event_count']);
        $this->assertSame(2, $rollup['seo_event_count']);
    }

    public function test_all_locations_matrix_is_not_rendered_twice(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertSame(1, substr_count($html, 'data-greplio-all-locations-matrix-table'));
        $this->assertSame(2, substr_count($html, 'data-greplio-period-matrix-table'));
    }

    public function test_no_old_horizontal_table_appears(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringNotContainsString('overflow-x-auto', $html);
        $this->assertStringNotContainsString('Period:', $html);
    }

    public function test_percent_rows_render(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringContainsString('Rating change %', $matrix);
        $this->assertStringContainsString('Review growth %', $matrix);
    }

    public function test_qr_scans_row_shows_zero_for_all_periods_when_no_scans_exist(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        foreach (['QR scans'] as $label) {
            $this->assertRowShowsZeroForAllPeriods($matrix, $label);
        }
    }

    public function test_current_state_counts_stay_out_of_period_matrix(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        ReviewRiskAlert::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id, 'is_answered' => false]);
        ReviewReplyDraft::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        LocationSeoSuggestion::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        $this->actingAsDashboardUser($user, $tenant);

        $matrix = $this->firstMatrixHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringNotContainsString('Open risks', $matrix);
        $this->assertStringNotContainsString('Unanswered', $matrix);
        $this->assertStringNotContainsString('Pending drafts', $matrix);
        $this->assertStringNotContainsString('SEO/Event drafts', $matrix);
    }

    public function test_rating_row_uses_latest_snapshot_before_period_start(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.50,
            'review_count' => 110,
            'synced_at' => now(),
        ]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.00,
            'review_count' => 100,
            'synced_at' => now()->subDays(8),
        ]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.20,
            'review_count' => 90,
            'synced_at' => now()->subDays(100),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame(4.0, $locationCard['metrics']['7d']['rating']);
        $this->assertSame(4.2, $locationCard['metrics']['3m']['rating']);
        $this->assertNull($locationCard['metrics']['6m']['rating']);
        $this->assertNull($locationCard['metrics']['12m']['rating']);
        $this->assertSame(12.5, $locationCard['metrics']['7d']['rating_change_percent']);
        $this->assertSame(7.1, $locationCard['metrics']['3m']['rating_change_percent']);
        $this->assertSame(0.0, $locationCard['metrics']['7d']['review_growth_percent']);
        $this->assertNull($locationCard['metrics']['6m']['rating_change_percent']);
        $this->assertNull($locationCard['metrics']['12m']['rating_change_percent']);
        $this->assertNull($locationCard['metrics']['6m']['review_growth_percent']);
        $this->assertNull($locationCard['metrics']['12m']['review_growth_percent']);
    }

    public function test_rating_change_and_reviews_gained_rows_use_real_data(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.50,
            'review_count' => 110,
            'synced_at' => now(),
        ]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.00,
            'review_count' => 100,
            'synced_at' => now()->subDays(8),
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 5,
            'created_at' => now()->subDays(2),
            'reviewed_at' => now()->subDays(2),
        ]);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString('4.00', $html);
        $this->assertStringContainsString('+0.50', $html);
        $this->assertStringContainsString('+1', $html);
        $this->assertStringContainsString('+12.5%', $html);
        $this->assertStringContainsString('+1.0%', $html);
    }

    public function test_percent_metrics_use_period_baseline_snapshots(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.50,
            'review_count' => 110,
            'synced_at' => now(),
        ]);
        $this->createSnapshot($tenant, $loc, [
            'rating' => 4.00,
            'review_count' => 100,
            'synced_at' => now()->subDays(8),
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $loc->id,
            'rating' => 5,
            'created_at' => now()->subDays(2),
            'reviewed_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame(12.5, $locationCard['metrics']['7d']['rating_change_percent']);
        $this->assertSame(1.0, $locationCard['metrics']['7d']['review_growth_percent']);
    }

    public function test_star_rows_show_period_review_counts(): void
    {
        $tenant = $this->createTenant();
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);

        foreach ([1, 2, 3, 4, 5] as $rating) {
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'rating' => $rating,
                'created_at' => now()->subDays(2),
                'reviewed_at' => now()->subDays(2),
            ]);
        }

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
        $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

        $this->assertSame([1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1], $locationCard['metrics']['7d']['star_counts']);
    }

    public function test_all_locations_rollup_sums_period_counts(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne, ['review_count' => 10]);
        $this->createSnapshot($tenant, $locTwo, ['review_count' => 20]);

        $locOneReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'rating' => 5,
            'created_at' => now()->subDays(2),
        ]);
        $locTwoReview = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locTwo->id,
            'rating' => 1,
            'created_at' => now()->subDays(2),
        ]);

        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'review_id' => $locOneReview,
            'manually_reported_at' => now()->subDay(),
        ]);
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locTwo->id,
            'review_id' => $locTwoReview,
            'manually_reported_at' => now()->subDay(),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(2, $rollup['metrics']['7d']['reviews_gained']);
        $this->assertSame([1 => 1, 2 => 0, 3 => 0, 4 => 0, 5 => 1], $rollup['metrics']['7d']['star_counts']);
        $this->assertSame(1, $rollup['metrics']['7d']['reported_1star']);
    }

    public function test_all_locations_rating_is_weighted_by_snapshot_review_count(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne, ['rating' => 5.00, 'review_count' => 1]);
        $this->createSnapshot($tenant, $locTwo, ['rating' => 4.00, 'review_count' => 3]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(4.25, $rollup['current_rating']);
    }

    public function test_all_locations_percent_metrics_use_weighted_rollup_baseline(): void
    {
        $tenant = $this->createTenant();
        $locOne = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locTwo = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locOne, [
            'rating' => 5.00,
            'review_count' => 110,
            'synced_at' => now(),
        ]);
        $this->createSnapshot($tenant, $locOne, [
            'rating' => 5.00,
            'review_count' => 100,
            'synced_at' => now()->subDays(8),
        ]);
        $this->createSnapshot($tenant, $locTwo, [
            'rating' => 4.00,
            'review_count' => 110,
            'synced_at' => now(),
        ]);
        $this->createSnapshot($tenant, $locTwo, [
            'rating' => 4.00,
            'review_count' => 100,
            'synced_at' => now()->subDays(8),
        ]);

        Review::factory()->count(10)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locOne->id,
            'rating' => 5,
            'created_at' => now()->subDays(2),
        ]);
        Review::factory()->count(20)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locTwo->id,
            'rating' => 4,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locOne->id, $locTwo->id]);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(0.0, $rollup['metrics']['7d']['rating_change_percent']);
        $this->assertSame(15.0, $rollup['metrics']['7d']['review_growth_percent']);
    }

    public function test_all_locations_review_growth_percent_excludes_locations_without_baseline(): void
    {
        $tenant = $this->createTenant();
        $locWithBaseline = Location::factory()->create(['tenant_id' => $tenant->id]);
        $locWithoutBaseline = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $locWithBaseline, [
            'rating' => 4.00,
            'review_count' => 110,
            'synced_at' => now(),
        ]);
        $this->createSnapshot($tenant, $locWithBaseline, [
            'rating' => 4.00,
            'review_count' => 100,
            'synced_at' => now()->subDays(8),
        ]);
        $this->createSnapshot($tenant, $locWithoutBaseline, [
            'rating' => 4.50,
            'review_count' => 50,
            'synced_at' => now(),
        ]);

        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locWithBaseline->id,
            'rating' => 5,
            'created_at' => now()->subDays(2),
        ]);
        Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $locWithoutBaseline->id,
            'rating' => 4,
            'created_at' => now()->subDays(2),
        ]);

        $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$locWithBaseline->id, $locWithoutBaseline->id]);
        $rollup = collect($data['cards'])->firstWhere('location_id', null);

        $this->assertSame(2, $rollup['metrics']['7d']['reviews_gained']);
        $this->assertSame(1.0, $rollup['metrics']['7d']['review_growth_percent']);
    }

    public function test_open_links_use_tenant_and_location_uuid(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();
        $expectedUrl = LocationResource::getUrl('view', ['record' => $loc->uuid], tenant: $tenant);

        $this->assertStringContainsString($expectedUrl, $html);
        $this->assertStringNotContainsString('/dashboard/2/', $html);
    }

    public function test_all_locations_open_link_uses_overview_route(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->createSnapshot($tenant, $loc);
        $this->actingAsDashboardUser($user, $tenant);

        $html = Livewire::test(LocationPerformanceTableWidget::class)->html();

        $this->assertStringContainsString(Overview::getUrl(tenant: $tenant), $html);
    }

    public function test_complete_setup_hides_full_setup_path(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        ExternalLocationIdentity::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        $this->markTenantLive($tenant);
        IndustryOnboardingSetting::factory()->create(['tenant_id' => $tenant->id]);
        BrandVoiceSetting::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestAsset::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $loc->id]);
        Invitation::factory()->create(['tenant_id' => $tenant->id, 'email' => 'test@test.com', 'user_id' => $user->id]);
        ReviewRequestSendingSetting::factory()->create(['tenant_id' => $tenant->id, 'email_enabled' => true, 'compliance_acknowledged_at' => now()]);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        // An active tenant lands on the manager briefing, never the setup path
        // or the standalone activation card.
        $this->assertStringNotContainsString('Setup path', $html);
        $this->assertStringNotContainsString('Setup progress', $html);
        $this->assertStringNotContainsString('data-greplio-activation-home', $html);
        $this->assertStringContainsString('Your Greplio manager briefing.', $html);
    }

    public function test_incomplete_setup_shows_compact_guidance(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAsDashboardUser($user, $tenant);

        $html = $this->get(DashboardPage::getUrl(tenant: $tenant))->getContent();

        $this->assertStringContainsString('data-greplio-activation-home', $html);
        $this->assertStringContainsString('Get Greplio working for you', $html);
    }

    public function test_zero_values_are_rendered_as_zero(): void
    {
        $widget = new LocationPerformanceTableWidget;

        $this->assertSame('0', $widget->metricCell([
            'reviews_gained' => 0,
        ], 'reviews_gained'));
        $this->assertSame('0', $widget->metricCell([
            'star_counts' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0],
        ], 'star_1'));
        $this->assertSame('0', $widget->metricCell([
            'new_risk_alerts' => 0,
        ], 'new_risk_alerts'));
        $this->assertSame('0', $widget->metricCell([
            'new_reply_drafts' => 0,
        ], 'new_reply_drafts'));
        $this->assertSame('0', $widget->metricCell([
            'new_reportable_reviews' => 0,
        ], 'new_reportable_reviews'));
        $this->assertSame('0', $widget->metricCell([
            'new_staff_tasks' => 0,
        ], 'new_staff_tasks'));
        $this->assertSame('0', $widget->metricCell([
            'notifications_sent' => 0,
        ], 'notifications_sent'));
        $this->assertSame('0', $widget->metricCell([
            'new_qr_assets' => 0,
        ], 'new_qr_assets'));
        $this->assertSame('0', $widget->metricCell([
            'invitations_sent' => 0,
        ], 'invitations_sent'));
        $this->assertSame('0', $widget->metricCell([
            'posts_posted' => 0,
        ], 'posts_posted'));
        $this->assertSame('0', $widget->metricCell([
            'new_seo_suggestions' => 0,
        ], 'new_seo_suggestions'));
        $this->assertSame('0', $widget->metricCell([
            'new_event_post_ideas' => 0,
        ], 'new_event_post_ideas'));
        $this->assertSame('0', $widget->metricCell([
            'qr_scans' => 0,
        ], 'qr_scans'));
        $this->assertSame('1', $widget->metricCell([
            'qr_scans' => 1,
        ], 'qr_scans'));
        $this->assertSame('0.0%', $widget->metricCell([
            'rating_change_percent' => 0.0,
        ], 'rating_change_percent'));
        $this->assertSame('0.0%', $widget->metricCell([
            'review_growth_percent' => 0.0,
        ], 'review_growth_percent'));
    }

    public function test_percent_values_include_percent_symbol_and_sign(): void
    {
        $widget = new LocationPerformanceTableWidget;

        $this->assertSame('+12.5%', $widget->metricCell([
            'rating_change_percent' => 12.5,
        ], 'rating_change_percent'));
        $this->assertSame('-12.5%', $widget->metricCell([
            'rating_change_percent' => -12.5,
        ], 'rating_change_percent'));
        $this->assertSame('+5.0%', $widget->metricCell([
            'review_growth_percent' => 5.0,
        ], 'review_growth_percent'));
        $this->assertSame('-5.0%', $widget->metricCell([
            'review_growth_percent' => -5.0,
        ], 'review_growth_percent'));
    }

    public function test_missing_percent_metrics_render_hyphen(): void
    {
        $widget = new LocationPerformanceTableWidget;

        $this->assertSame('-', $widget->metricCell([
            'rating_change' => null,
        ], 'rating_change'));
        $this->assertSame('-', $widget->metricCell([
            'rating_change_percent' => null,
        ], 'rating_change_percent'));
        $this->assertSame('-', $widget->metricCell([
            'review_growth_percent' => null,
        ], 'review_growth_percent'));
    }

    public function test_summary_renders_hyphen_for_missing_profile_data(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
        $this->actingAsDashboardUser($user, $tenant);

        $summary = $this->firstSummaryHtml(Livewire::test(LocationPerformanceTableWidget::class)->html());

        $this->assertStringContainsString('-', $summary);
        $this->assertStringContainsString('Latest Google rating is unavailable until profile data is synced.', $summary);
        $this->assertStringContainsString('Latest Google review count is unavailable until profile data is synced.', $summary);
        $this->assertStringContainsString('text-gray-400', $summary);
    }

    public function test_resolve_period_start_maps_correctly(): void
    {
        $now = CarbonImmutable::parse('2026-08-12 12:00:00');
        $service = new LocationPerformanceTableService;

        $this->assertSame('2026-08-11 12:00:00', $service->resolvePeriodStart($now, '1d')->toDateTimeString());
        $this->assertSame('2026-08-05 12:00:00', $service->resolvePeriodStart($now, '7d')->toDateTimeString());
        $this->assertSame('2026-05-12 12:00:00', $service->resolvePeriodStart($now, '3m')->toDateTimeString());
        $this->assertSame('2026-02-12 12:00:00', $service->resolvePeriodStart($now, '6m')->toDateTimeString());
        $this->assertSame('2025-08-12 12:00:00', $service->resolvePeriodStart($now, '12m')->toDateTimeString());
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    private function createSnapshot($tenant, Location $location, array $overrides = []): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 4.50,
            'review_count' => 100,
            'rating_distribution' => [1 => 0, 2 => 0, 3 => 10, 4 => 40, 5 => 50],
            'synced_at' => now(),
            ...$overrides,
        ]);
    }

    private function firstSummaryHtml(string $html): string
    {
        preg_match('/<table[^>]*data-greplio-location-summary-table[^>]*>(.*?)<\/table>/s', $html, $matches);

        return $matches[1] ?? '';
    }

    private function firstMatrixHtml(string $html): string
    {
        preg_match('/<table[^>]*data-greplio-period-matrix-table[^>]*>(.*?)<\/table>/s', $html, $matches);

        return $matches[1] ?? '';
    }

    private function firstPerLocationMatrixHtml(string $html): string
    {
        preg_match_all('/<table[^>]*data-greplio-period-matrix-table[^>]*>(.*?)<\/table>/s', $html, $matches);

        return $matches[1][1] ?? '';
    }

    private function assertRollingPeriodCount(string $periodKey, CarbonImmutable $now, CarbonImmutable $start): void
    {
        CarbonImmutable::setTestNow($now);

        try {
            $tenant = $this->createTenant();
            $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.50,
                'review_count' => 110,
                'synced_at' => $now,
            ]);

            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'rating' => 5,
                'created_at' => $start,
                'reviewed_at' => $start,
            ]);
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'rating' => 4,
                'created_at' => $start->subMinute(),
                'reviewed_at' => $start->subMinute(),
            ]);
            Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'rating' => 5,
                'created_at' => $now->addMinute(),
                'reviewed_at' => $now->addMinute(),
            ]);

            $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(
                1,
                $locationCard['metrics'][$periodKey]['reviews_gained'],
                "Expected one review inside {$periodKey} window",
            );
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function assertNewStaffTaskBoundary(string $periodKey, CarbonImmutable $now, CarbonImmutable $start): void
    {
        CarbonImmutable::setTestNow($now);

        try {
            $tenant = $this->createTenant();
            $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.50,
                'review_count' => 110,
                'synced_at' => $now,
            ]);

            ReputationTask::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'created_at' => $start,
            ]);
            ReputationTask::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'created_at' => $start->subMinute(),
            ]);
            ReputationTask::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'created_at' => $now->addMinute(),
            ]);

            $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(
                1,
                $locationCard['metrics'][$periodKey]['new_staff_tasks'],
                "Expected one staff task inside {$periodKey} window",
            );
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function assertQrScanBoundary(string $periodKey, CarbonImmutable $now, CarbonImmutable $start): void
    {
        CarbonImmutable::setTestNow($now);

        try {
            $tenant = $this->createTenant();
            $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.50,
                'review_count' => 110,
                'synced_at' => $now,
            ]);

            ReviewRequestAsset::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scan_count' => 1,
                'last_scanned_at' => $start,
            ]);
            ReviewRequestAsset::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scan_count' => 1,
                'last_scanned_at' => $start->subMinute(),
            ]);
            ReviewRequestAsset::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scan_count' => 1,
                'last_scanned_at' => $now->addMinute(),
            ]);

            $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(
                1,
                $locationCard['metrics'][$periodKey]['qr_scans'],
                "Expected one known latest QR scan inside {$periodKey} window",
            );
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function assertQrScanEventBoundary(string $periodKey, CarbonImmutable $now, CarbonImmutable $start): void
    {
        CarbonImmutable::setTestNow($now);

        try {
            $tenant = $this->createTenant();
            $loc = Location::factory()->create(['tenant_id' => $tenant->id]);
            $this->createSnapshot($tenant, $loc, [
                'rating' => 4.50,
                'review_count' => 110,
                'synced_at' => $now,
            ]);

            $asset = ReviewRequestAsset::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
            ]);
            ReviewRequestAssetScanEvent::factory()->create([
                'review_request_asset_id' => $asset->id,
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scanned_at' => $start,
            ]);
            ReviewRequestAssetScanEvent::factory()->create([
                'review_request_asset_id' => $asset->id,
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scanned_at' => $start->subMinute(),
            ]);
            ReviewRequestAssetScanEvent::factory()->create([
                'review_request_asset_id' => $asset->id,
                'tenant_id' => $tenant->id,
                'location_id' => $loc->id,
                'scanned_at' => $now->addMinute(),
            ]);

            $data = app(LocationPerformanceTableService::class)->build($tenant->id, [$loc->id]);
            $locationCard = collect($data['cards'])->firstWhere('location_id', $loc->id);

            $this->assertSame(
                1,
                $locationCard['metrics'][$periodKey]['qr_scans'],
                "Expected one exact QR scan event inside {$periodKey} window",
            );
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /**
     * @param  array<string, mixed>  $card
     * @return array<int, int>
     */
    private function qrScanPeriodCounts(array $card): array
    {
        return [
            $card['metrics']['1d']['qr_scans'],
            $card['metrics']['7d']['qr_scans'],
            $card['metrics']['3m']['qr_scans'],
            $card['metrics']['6m']['qr_scans'],
            $card['metrics']['12m']['qr_scans'],
        ];
    }

    private function assertRowShowsZeroForAllPeriods(string $matrix, string $label): void
    {
        $position = strpos($matrix, $label);

        $this->assertNotFalse($position, "Missing matrix row: {$label}");

        $row = substr($matrix, $position, strpos($matrix, '</tr>', $position) - $position);

        preg_match_all('/<td[^>]*>\s*0\s*<\/td>/s', $row, $matches);

        $this->assertSame(5, count($matches[0]), "Expected five zero cells in row: {$label}");
    }

    private function assertRowShowsHyphenForAllPeriods(string $matrix, string $label): void
    {
        $position = strpos($matrix, $label);

        $this->assertNotFalse($position, "Missing matrix row: {$label}");

        $row = substr($matrix, $position, strpos($matrix, '</tr>', $position) - $position);

        preg_match_all('/<td[^>]*>\s*-\s*<\/td>/s', $row, $matches);

        $this->assertSame(5, count($matches[0]), "Expected five unavailable cells in row: {$label}");
    }
}
