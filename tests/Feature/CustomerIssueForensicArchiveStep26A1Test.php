<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueCode;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\CustomerIssueAnalysis;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueAnalysisStore;
use App\Services\Greplio\CustomerIssues\CustomerIssueForensicArchiveService;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\CustomerIssues\CustomerIssueRecurrenceService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 26A.1 — full-corpus validation scaffolding: deterministic corpus
 * recurrence and the downloadable forensic package.
 */
class CustomerIssueForensicArchiveStep26A1Test extends FeatureTest
{
    public function test_corpus_recurrence_is_order_independent_and_window_anchored(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();

        // Same corpus, two different creation orders.
        foreach ([[2, 10, 40], [40, 2, 10]] as $order) {
            CustomerIssueAnalysis::query()->delete();

            foreach ($order as $daysAgo) {
                $this->analysis($tenant, $location, CustomerIssueCode::WAIT_TIME, now()->subDays($daysAgo));
            }

            $summary = app(CustomerIssueRecurrenceService::class)->corpusSummary((int) $location->id, now());

            $this->assertSame(2, $summary['counts'][CustomerIssueCode::WAIT_TIME]['last_30_days']);
            $this->assertSame(1, $summary['counts'][CustomerIssueCode::WAIT_TIME]['previous_30_days']);
            $this->assertSame(3, $summary['counts'][CustomerIssueCode::WAIT_TIME]['last_90_days']);
            $this->assertSame('rising', $summary['counts'][CustomerIssueCode::WAIT_TIME]['trend']);
        }
    }

    public function test_analysis_store_counts_each_review_once_through_its_newest_analysis(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();
        $store = app(CustomerIssueAnalysisStore::class);

        /*
         * Step 26B.2 — a review re-analyzed by a newer prompt version replaces
         * its own earlier row; it is never counted twice and never lost.
         */
        $reanalyzed = $this->analysis($tenant, $location, CustomerIssueCode::WAIT_TIME, now()->subDays(5));
        $this->analysis($tenant, $location, CustomerIssueCode::BILLING, now()->subDays(5), 'customer-issue-intelligence:v1', $reanalyzed->review_id);

        $this->assertSame(1, $store->occurrences((int) $location->id, CustomerIssueCode::BILLING, now())['last_30_days']);
        $this->assertSame(0, $store->occurrences((int) $location->id, CustomerIssueCode::WAIT_TIME, now())['last_30_days']);

        /*
         * A review that only has an older-version row still counts, so
         * recurrence stays complete when a calibration re-analyzes a subset.
         */
        $this->analysis($tenant, $location, CustomerIssueCode::WAIT_TIME, now()->subDays(6), 'customer-issue-intelligence:v1');

        $this->assertSame(1, $store->occurrences((int) $location->id, CustomerIssueCode::WAIT_TIME, now())['last_30_days']);
        $this->assertSame(1, $store->occurrences((int) $location->id, CustomerIssueCode::BILLING, now())['last_30_days']);
    }

    public function test_forensic_archive_contains_every_required_section(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();

        $raised = $this->reviewWithAnalysis($tenant, $location, [
            'rating' => 1,
            'review_text' => 'We waited over an hour and the bill was wrong.',
            'needs_business_action' => true,
            'priority' => 'ACT_NOW',
            'primary_issue_code' => CustomerIssueCode::BILLING,
            'policy_review_needed' => false,
        ]);

        // Previously non-alert review that VNext raises.
        $other = $this->reviewWithAnalysis($tenant, $location, [
            'rating' => 3,
            'review_text' => 'Nice view, slow service.',
            'needs_business_action' => false,
            'priority' => 'MONITOR',
            'primary_issue_code' => CustomerIssueCode::OTHER,
        ]);

        // Existing alert that VNext de-escalates to "no business action".
        ReviewRiskAlert::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $other->id,
            'category' => 'low_rating',
            'severity' => 'high',
            'risk_score' => 40,
        ]);

        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $other->id,
            'status' => ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
        ]);

        $archive = app(CustomerIssueForensicArchiveService::class);
        config()->set('services.greplio.customer_issue_archive_dir', storage_path('app/greplio/customer-issue-intelligence-test'));
        config()->set('services.greplio.customer_issue_archive_path', storage_path('app/greplio/customer-issue-intelligence-test/'.CustomerIssueForensicArchiveService::ARCHIVE_NAME));

        $result = $archive->build($tenant);

        $this->assertTrue($result['zip_valid']);
        $this->assertSame('PASS', $result['secret_scan']['result']);
        $this->assertSame(hash_file('sha256', $result['zip']), $result['sha256']);
        $this->assertGreaterThan(0, $result['size_bytes']);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['zip']) === true);

        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }
        $zip->close();

        $root = CustomerIssueForensicArchiveService::ROOT_DIR_NAME.'/';
        foreach ([
            'README.md',
            'MANIFEST.json',
            'SHA256SUMS',
            'secret-scan.json',
            'current-system/current-risk-alert-flow.md',
            'current-system/current-alerts.csv',
            'vnext/reviews-vnext.json',
            'vnext/reviews-vnext.csv',
            'vnext/current-vs-vnext.md',
            'vnext/act-now.md',
            'vnext/newly-raised.md',
            'vnext/de-escalated.md',
            'vnext/other-cases.md',
            'vnext/sensitive-cases.md',
            'vnext/policy-cases.md',
            'recurrence/normalized-issue-counts.json',
            'recurrence/windows-30d-vs-prev30d.md',
            'recurrence/90d-counts.md',
            'recurrence/methodology.md',
            'playbook/active-playbook.json',
            'playbook/source-manifest.json',
            'playbook/refresh-results.md',
            'playbook/prompt-used.md',
            'metrics/full-corpus-metrics.json',
            'metrics/full-corpus-metrics.md',
        ] as $expected) {
            $this->assertContains($root.$expected, $names, "Missing archive entry {$expected}");
        }

        $manifest = json_decode((string) file_get_contents($result['root'].'/MANIFEST.json'), true);
        $this->assertSame(2, $manifest['metrics']['total_analyzed']);
        $this->assertSame(1, $manifest['metrics']['needs_business_action']);
        $this->assertSame(1, $manifest['metrics']['current_alert_reviews_deescalated']);
        $this->assertSame(1, $manifest['metrics']['current_non_alert_reviews_raised']);
        $this->assertSame(1, $manifest['metrics']['reportability_disagreements']);

        $sums = (string) file_get_contents($result['root'].'/SHA256SUMS');
        $this->assertStringContainsString('README.md', $sums);
        $this->assertStringNotContainsString('SHA256SUMS', $sums);

        File::deleteDirectory($result['root']);
        File::delete($result['zip']);
    }

    public function test_internal_action_grounding_flags_named_internal_records(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();

        $reservationReview = $this->reviewWithAnalysis($tenant, $location, [
            'rating' => 1,
            'review_text' => 'Our reservation was lost.',
            'primary_issue_code' => CustomerIssueCode::RESERVATION,
            'recommended_next_step' => 'First verify the reservation in the booking system and the host log. If confirmed, contact the guest directly with a recovery offer.',
        ]);

        $this->reviewWithAnalysis($tenant, $location, [
            'rating' => 2,
            'review_text' => 'The food was cold.',
            'primary_issue_code' => CustomerIssueCode::FOOD_OR_PRODUCT,
            'recommended_next_step' => 'Verify the claim with the people on duty. If confirmed, correct it and reply to the guest.',
        ]);

        $archive = app(CustomerIssueForensicArchiveService::class);
        config()->set('services.greplio.customer_issue_archive_dir', storage_path('app/greplio/customer-issue-intelligence-test'));
        config()->set('services.greplio.customer_issue_archive_path', storage_path('app/greplio/customer-issue-intelligence-test/'.CustomerIssueForensicArchiveService::ARCHIVE_NAME));

        $result = $archive->build($tenant);

        $doc = (string) file_get_contents($result['root'].'/vnext/internal-action-cases.md');

        $this->assertStringContainsString('Unconditional internal instructions flagged: 0.', $doc);
        $this->assertStringContainsString(
            'Recommendations naming a concrete internal record/system that was not part of the supplied context (verify-first wording, but the system is assumed to exist): 1.',
            $doc,
        );
        $this->assertStringContainsString('Named-record review ids: '.$reservationReview->id.'.', $doc);
        $this->assertStringContainsString('names an internal record', $doc);

        File::deleteDirectory($result['root']);
        File::delete($result['zip']);
    }

    public function test_archive_download_is_restricted_to_the_tenant_admin(): void
    {
        $this->withExceptionHandling();

        $archivePath = storage_path('app/greplio/customer-issue-intelligence-test/download.zip');
        File::ensureDirectoryExists(dirname($archivePath));
        File::put($archivePath, "PK\x03\x04 step26a1 test archive payload");

        config()->set('services.greplio.customer_issue_archive_path', $archivePath);

        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('dashboard.customer-issue-archive.download', $tenant));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString(
            CustomerIssueForensicArchiveService::ARCHIVE_NAME,
            (string) $response->headers->get('content-disposition'),
        );

        $otherTenant = $this->createTenant();
        $otherAdmin = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherAdmin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherAdmin)
            ->get(route('dashboard.customer-issue-archive.download', $tenant))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('dashboard.customer-issue-archive.download', $tenant))->assertRedirect();

        File::delete($archivePath);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function tenantWithLocation(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'North Clinic',
            'city' => 'Chicago',
        ]);

        return [$tenant, $location];
    }

    private function analysis(
        Tenant $tenant,
        Location $location,
        string $code,
        $occurredAt,
        string $promptVersion = CustomerIssueIntelligenceEngine::PROMPT_VERSION,
        ?int $reviewId = null,
    ): CustomerIssueAnalysis {
        $review = $reviewId !== null
            ? Review::query()->findOrFail($reviewId)
            : Review::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'rating' => 2,
                'reviewed_at' => $occurredAt,
            ]);

        return CustomerIssueAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'prompt_version' => $promptVersion,
            'primary_issue_code' => $code,
            'issue_codes' => [$code],
            'analyzed_at' => now(),
            'review_occurred_at' => $occurredAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function reviewWithAnalysis(Tenant $tenant, Location $location, array $attributes): Review
    {
        $review = Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => $attributes['rating'] ?? 1,
            'review_text' => $attributes['review_text'] ?? 'A complaint.',
            'reviewed_at' => now()->subDays(3),
        ]);

        $analysisAttributes = [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'needs_business_action' => $attributes['needs_business_action'] ?? true,
            'priority' => $attributes['priority'] ?? 'NEEDS_ATTENTION',
            'primary_issue_code' => $attributes['primary_issue_code'] ?? CustomerIssueCode::WAIT_TIME,
            'issue_codes' => [$attributes['primary_issue_code'] ?? CustomerIssueCode::WAIT_TIME],
            'policy_review_needed' => $attributes['policy_review_needed'] ?? false,
            'review_occurred_at' => now()->subDays(3),
        ];

        if (isset($attributes['recommended_next_step'])) {
            $analysisAttributes['recommended_next_step'] = $attributes['recommended_next_step'];
        }

        CustomerIssueAnalysis::factory()->create($analysisAttributes);

        return $review;
    }
}
