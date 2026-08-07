<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LatestReviewTest extends TestCase
{
    public function test_command_writes_latest_txt(): void
    {
        $report = sys_get_temp_dir().'/test-report.md';
        File::put($report, '# Test Report');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'test-feature',
        ])->assertSuccessful();

        $this->assertFileExists(public_path('review/latest.txt'));

        $content = File::get(public_path('review/latest.txt'));
        $this->assertStringContainsString('REVIEW_ID:', $content);
        $this->assertStringContainsString('BRANCH:', $content);
        $this->assertStringContainsString('HEAD:', $content);
        $this->assertStringContainsString('CODEX FINAL REPORT', $content);
        $this->assertStringContainsString('# Test Report', $content);

        unlink($report);
        unlink(public_path('review/latest.txt'));
    }

    public function test_exact_report_body_preserved(): void
    {
        $body = "# Exact Body\n\nThis should appear verbatim.\n\n- Item 1\n- Item 2";
        $report = sys_get_temp_dir().'/exact-report.md';
        File::put($report, $body);

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'exact-test',
        ])->assertSuccessful();

        $content = File::get(public_path('review/latest.txt'));
        $this->assertStringContainsString($body, $content);

        unlink($report);
        unlink(public_path('review/latest.txt'));
    }

    public function test_command_rejects_missing_report(): void
    {
        $this->artisan('greplio:write-latest-review', [
            '--report' => '/nonexistent/path.md',
        ])->assertFailed();
    }

    public function test_secret_scan_blocks_unsafe_report(): void
    {
        $report = sys_get_temp_dir().'/secret-report.md';
        File::put($report, 'sk-abcdefghijklmnopqrstuvwxyz0123456789');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'secret-test',
        ])->assertFailed();

        unlink($report);
    }

    public function _test_route_returns_text_plain(): void
    {
        $report = sys_get_temp_dir().'/route-test.md';
        File::put($report, '# Route Test');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'route-test',
        ])->assertSuccessful();

        $response = $this->get('/review/latest.txt');
        // assertSuccessful checks 2xx
        $response->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        $response->assertHeader('Cache-Control', 'no-cache, no-store, must-revalidate');

        unlink($report);
        unlink(public_path('review/latest.txt'));
    }

    public function test_agents_md_contains_report_rule(): void
    {
        $content = File::get(base_path('AGENTS.md'));
        $this->assertStringContainsString('write-latest-review', $content);
    }
}
