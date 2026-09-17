<?php

namespace Tests\Feature;

use App\Constants\GoogleReviewReportCategory;
use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\Location;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Services\Greplio\Reportability\ReportabilityForensicArchiveService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 27A — the downloadable forensic package of the reportability shadow run.
 */
class ReportabilityForensicArchiveStep27ATest extends FeatureTest
{
    public function test_forensic_archive_contains_every_required_section(): void
    {
        [$tenant, $location] = $this->tenantWithLocation();

        $strong = $this->review($tenant, $location, 'This closed should. If I had said so.');
        ReportabilityIntelligenceAnalysis::factory()->strongCase()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $strong->id,
        ]);

        // A previously surfaced candidate that vNext rejects.
        $rejected = $this->review($tenant, $location, 'They were rude and the table was late.');
        ReviewReportabilityAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $rejected->id,
            'status' => ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            'recommended_policy_category' => GoogleReviewReportCategory::LOW_QUALITY_INFORMATION,
            'confidence_score' => 52,
        ]);
        ReportabilityIntelligenceAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $rejected->id,
            'verdict' => ReportabilityVerdict::NOT_REPORTABLE,
            'recommended_action' => ReportabilityAction::DO_NOT_REPORT,
        ]);

        // A brand-new candidate where the current engine surfaced nothing.
        $newCase = $this->review($tenant, $location, 'Call +1 (555) 010-9999 for a promo code.');
        ReportabilityIntelligenceAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $newCase->id,
            'verdict' => ReportabilityVerdict::STRONG_CASE,
            'policy_category' => GoogleReviewReportCategory::PERSONAL_INFORMATION,
            'recommended_action' => ReportabilityAction::REPORT,
        ]);

        $archive = app(ReportabilityForensicArchiveService::class);
        config()->set('services.greplio.reportability_archive_dir', storage_path('app/greplio/reportability-intelligence-test'));
        config()->set('services.greplio.reportability_archive_path', storage_path('app/greplio/reportability-intelligence-test/'.ReportabilityForensicArchiveService::ARCHIVE_NAME));

        $result = $archive->build($tenant);

        $this->assertTrue($result['zip_valid']);
        $this->assertSame('PASS', $result['secret_scan']['result']);
        $this->assertSame(hash_file('sha256', $result['zip']), $result['sha256']);
        $this->assertGreaterThan(0, $result['size_bytes']);
        $this->assertSame(3, $result['metrics']['total_analyzed']);
        $this->assertSame(2, $result['metrics']['verdicts'][ReportabilityVerdict::STRONG_CASE]);
        $this->assertSame(1, $result['metrics']['current_candidates_rejected']);
        // The strong case and the new-candidate case both have no current-pipeline row.
        $this->assertSame(2, $result['metrics']['new_candidates_found']);
        $this->assertArrayHasKey('policy_pack_versions_used', $result['metrics']);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result['zip']) === true);

        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }
        $zip->close();

        $root = ReportabilityForensicArchiveService::ROOT_DIR_NAME.'/';

        foreach ([
            'README.md',
            'MANIFEST.json',
            'SHA256SUMS',
            'secret-scan.json',
            'current/current-pipeline.md',
            'current/current-candidates.json',
            'vnext/all-reviews-vnext.json',
            'vnext/all-reviews-vnext.csv',
            'vnext/current-vs-vnext.md',
            'vnext/strong-cases.md',
            'vnext/possible-cases.md',
            'vnext/rejected-current-candidates.md',
            'vnext/new-candidates.md',
            'vnext/insufficient-evidence.md',
            'vnext/sensitive-cases.md',
            'vnext/report-recommendations.md',
            'policy/policy-pack.json',
            'policy/source-manifest.json',
            'policy/refresh-results.md',
            'policy/prompt-used.md',
            'metrics/reportability-metrics.json',
            'metrics/reportability-metrics.md',
        ] as $expected) {
            $this->assertContains($root.$expected, $names, "Missing archive entry {$expected}");
        }

        $manifest = json_decode((string) File::get($result['root'].'/MANIFEST.json'), true);
        $this->assertSame(false, $manifest['production_behaviour_changed']);
        $this->assertSame(0, $manifest['real_google_report_actions']);
        $this->assertSame(0, $manifest['real_google_writes']);
        $this->assertSame(3, $manifest['metrics']['total_analyzed']);

        $sums = (string) File::get($result['root'].'/SHA256SUMS');
        $this->assertStringContainsString('README.md', $sums);
        $this->assertStringNotContainsString('SHA256SUMS', $sums);

        File::deleteDirectory($result['root']);
        File::delete($result['zip']);
    }

    public function test_archive_download_is_restricted_to_the_tenant_admin(): void
    {
        $this->withExceptionHandling();

        $archivePath = storage_path('app/greplio/reportability-intelligence-test/download.zip');
        File::ensureDirectoryExists(dirname($archivePath));
        File::put($archivePath, "PK\x03\x04 step27a test archive payload");

        config()->set('services.greplio.reportability_archive_path', $archivePath);

        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('dashboard.reportability-archive.download', $tenant));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString(
            ReportabilityForensicArchiveService::ARCHIVE_NAME,
            (string) $response->headers->get('content-disposition'),
        );

        $otherTenant = $this->createTenant();
        $otherAdmin = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherAdmin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherAdmin)
            ->get(route('dashboard.reportability-archive.download', $tenant))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('dashboard.reportability-archive.download', $tenant))->assertRedirect();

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
            'name' => 'Policy Archive Location',
        ]);

        return [$tenant, $location];
    }

    private function review(Tenant $tenant, Location $location, string $text): Review
    {
        return Review::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'rating' => 1,
            'review_text' => $text,
            'reviewed_at' => now()->subDays(2),
        ]);
    }
}
