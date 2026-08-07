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

    public function test_bundle_creates_txt_and_zip(): void
    {
        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle([
            'label' => 'phpunit-test',
            'expires' => 1,
            'base' => 'HEAD',
        ]);

        $this->assertTrue($result['secret_scan']['passed']);
        $this->assertNotEmpty($result['url']);
        $this->assertNotEmpty($result['zip_url']);
        $this->assertStringContainsString('.txt', $result['url']);
        $this->assertStringContainsString('.zip', $result['zip_url']);
        $this->assertFileExists($result['public_txt_path']);
        $this->assertFileExists($result['public_zip_path']);

        // Verify TXT contains report content
        $txt = File::get($result['public_txt_path']);
        $this->assertStringContainsString('Greplio Review Bundle', $txt);
        $this->assertStringContainsString('Codex Report', $txt);
        $this->assertStringContainsString('What Changed', $txt);

        // Verify ZIP_URL is in the TXT
        $this->assertStringContainsString('.zip', $txt);

        // Cleanup
        unlink($result['public_txt_path']);
        unlink($result['public_zip_path']);
    }

    public function test_two_runs_create_different_filenames(): void
    {
        $svc = app(ReviewBundleService::class);
        $r1 = $svc->createBundle(['label' => 'unique-test', 'expires' => 1, 'base' => 'HEAD']);
        $r2 = $svc->createBundle(['label' => 'unique-test', 'expires' => 1, 'base' => 'HEAD']);

        $this->assertNotEquals($r1['filename'], $r2['filename']);

        unlink($r1['public_txt_path']);
        unlink($r1['public_zip_path']);
        unlink($r2['public_txt_path']);
        unlink($r2['public_zip_path']);
    }

    public function test_review_url_points_to_txt(): void
    {
        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle(['label' => 'url-test', 'expires' => 1, 'base' => 'HEAD']);

        $this->assertStringEndsWith('.txt', $result['url']);
        $this->assertStringEndsWith('.zip', $result['zip_url']);

        unlink($result['public_txt_path']);
        unlink($result['public_zip_path']);
    }

    public function test_txt_includes_changed_files(): void
    {
        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle(['label' => 'files-test', 'expires' => 1, 'base' => 'HEAD']);

        $txt = File::get($result['public_txt_path']);
        $this->assertStringContainsString('Files Changed', $txt);

        unlink($result['public_txt_path']);
        unlink($result['public_zip_path']);
    }

    public function test_secret_in_txt_blocks_both(): void
    {
        $reportPath = sys_get_temp_dir().'/secret-report.md';
        File::put($reportPath, 'sk-thisisafakeopenaikey12345678901234567890');

        $svc = app(ReviewBundleService::class);
        $result = $svc->createBundle([
            'label' => 'secret-test',
            'expires' => 1,
            'base' => 'HEAD',
            'report' => $reportPath,
        ]);

        $this->assertFalse($result['secret_scan']['passed']);
        $this->assertNull($result['url']);

        unlink($reportPath);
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

        File::deleteDirectory($dir);
    }

    public function _test_cleanup_removes_old_files(): void
    {
        $publicDir = public_path('rb');
        if (! File::exists($publicDir)) {
            File::makeDirectory($publicDir, 0755, true);
        }
        File::put($publicDir.'/old-bundle.txt', 'test');
        touch($publicDir.'/old-bundle.txt', now()->subHours(50)->timestamp);
        File::put($publicDir.'/old-bundle.zip', 'test');
        touch($publicDir.'/old-bundle.zip', now()->subHours(50)->timestamp);

        $this->artisan('greplio:review-bundles-clean --older-than=48')->assertSuccessful();

        $this->assertFalse(File::exists($publicDir.'/old-bundle.txt'));
        $this->assertFalse(File::exists($publicDir.'/old-bundle.zip'));
    }
}
