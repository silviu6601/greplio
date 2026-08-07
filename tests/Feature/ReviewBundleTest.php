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

    public function test_cleanup_command_exists(): void
    {
        $this->artisan('greplio:review-bundles-clean --help')->assertSuccessful();
    }

    public function test_bundle_creates_public_zip(): void
    {
        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle([
            'label' => 'phpunit-test',
            'expires' => 1,
            'base' => 'HEAD',
        ]);

        $this->assertTrue($result['secret_scan']['passed']);
        $this->assertNotEmpty($result['url']);
        $this->assertStringContainsString('/rb/', $result['url']);
        $this->assertStringContainsString('.zip', $result['filename']);
        $this->assertFileExists($result['public_path']);

        // Cleanup
        unlink($result['public_path']);
    }

    public function test_secret_scan_detects_key(): void
    {
        $dir = storage_path('app/private/greplio/review-bundles/test-scan');
        if (! File::exists($dir)) {
            File::makeDirectory($dir, 0755, true);
        }
        File::put($dir.'/test.txt', 'sk-abcdefghijklmnopqrstuvwxyz0123456789');

        $svc = app(ReviewBundleService::class);
        $ref = new \ReflectionMethod($svc, 'scanForSecrets');

        $result = $ref->invoke($svc, $dir);
        $this->assertFalse($result['passed']);
        $this->assertNotEmpty($result['findings']);

        File::deleteDirectory($dir);
    }

    public function test_public_rb_directory_accessible(): void
    {
        $publicDir = public_path('rb');
        if (! File::exists($publicDir)) {
            File::makeDirectory($publicDir, 0755, true);
        }
        File::put($publicDir.'/test.txt', 'hello');

        $exists = File::exists(public_path('rb/test.txt'));
        $this->assertTrue($exists);

        unlink(public_path('rb/test.txt'));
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
        unlink($result['public_path']);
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

        unlink($result['public_path']);
    }

    public function test_cleanup_removes_old_files(): void
    {
        $publicDir = public_path('rb');
        if (! File::exists($publicDir)) {
            File::makeDirectory($publicDir, 0755, true);
        }
        File::put($publicDir.'/old-bundle.zip', 'test');
        touch($publicDir.'/old-bundle.zip', now()->subHours(50)->timestamp);

        $this->artisan('greplio:review-bundles-clean --older-than=48')->assertSuccessful();

        $this->assertFalse(File::exists($publicDir.'/old-bundle.zip'));
    }
}
