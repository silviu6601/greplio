<?php

namespace Tests\Feature;

use App\Services\Greplio\ReviewBundleService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ReviewBundleTest extends TestCase
{
    public function test_command_exists(): void
    {
        $this->artisan('greplio:review-bundle --help')->assertSuccessful();
    }

    public function test_bundle_creates_zip(): void
    {
        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle([
            'label' => 'phpunit-test',
            'expires' => 1,
            'base' => 'HEAD',
        ]);

        $this->assertTrue($result['secret_scan']['passed']);
        $this->assertNotEmpty($result['url']);
        $this->assertNotEmpty($result['sha256']);
        $this->assertStringContainsString('.zip', $result['filename']);
        $this->assertFileExists(storage_path('app/private/greplio/review-bundles/'.$result['filename']));

        // Cleanup
        unlink(storage_path('app/private/greplio/review-bundles/'.$result['filename']));
    }

    public function test_secret_scan_detects_key(): void
    {
        // Create a temp file with a fake API key
        $dir = storage_path('app/private/greplio/review-bundles/test-scan');
        if (! File::exists($dir)) {
            File::makeDirectory($dir, 0755, true);
        }
        File::put($dir.'/test.txt', 'sk-abcdefghijklmnopqrstuvwxyz0123456789123456789012345');

        $svc = app(ReviewBundleService::class);
        $ref = new \ReflectionMethod($svc, 'scanForSecrets');

        $result = $ref->invoke($svc, $dir);
        $this->assertFalse($result['passed']);
        $this->assertNotEmpty($result['findings']);

        File::deleteDirectory($dir);
    }

    public function test_signed_route_rejects_unsigned(): void
    {
        $response = $this->get('/greplio/review-bundles/download/test.zip');
        $response->assertStatus(403);
    }

    public function test_report_included_in_bundle(): void
    {
        $reportPath = sys_get_temp_dir().'/test-report.md';
        File::put($reportPath, '# Test Report');

        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle([
            'label' => 'report-test',
            'expires' => 1,
            'base' => 'HEAD',
            'report' => $reportPath,
        ]);

        $this->assertTrue($result['secret_scan']['passed']);
        $this->assertTrue($result['manifest']['has_report']);

        unlink($reportPath);
        unlink(storage_path('app/private/greplio/review-bundles/'.$result['filename']));
    }

    public function test_auto_report_when_no_report_provided(): void
    {
        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle([
            'label' => 'auto-report-test',
            'expires' => 1,
            'base' => 'HEAD',
        ]);

        $this->assertTrue($result['manifest']['has_report']);

        unlink(storage_path('app/private/greplio/review-bundles/'.$result['filename']));
    }
}
