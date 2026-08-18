<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LatestReviewTest extends TestCase
{
    private string $storagePath;

    private string $documentationStoragePath;

    private string $publicLatestPath;

    private string $publicDocumentationPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storagePath = storage_path('app/greplio/review/latest.txt');
        $this->documentationStoragePath = storage_path('app/greplio/review/doc.txt');
        $this->publicLatestPath = public_path('review/latest.txt');
        $this->publicDocumentationPath = public_path('review/doc.txt');

        foreach ([
            $this->storagePath,
            $this->documentationStoragePath,
            $this->publicLatestPath,
            $this->publicDocumentationPath,
        ] as $path) {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ([
            $this->storagePath,
            $this->documentationStoragePath,
            $this->publicLatestPath,
            $this->publicDocumentationPath,
        ] as $path) {
            if (file_exists($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_command_writes_to_storage(): void
    {
        $report = sys_get_temp_dir().'/test-report.md';
        File::put($report, '# Test Report');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'test-feature',
        ])->assertSuccessful();

        $this->assertFileExists($this->storagePath);

        $content = File::get($this->storagePath);
        $this->assertStringContainsString('REVIEW_ID:', $content);
        $this->assertStringContainsString('BRANCH:', $content);
        $this->assertStringContainsString('HEAD:', $content);
        $this->assertStringContainsString('COMMIT_MESSAGE:', $content);
        $this->assertStringContainsString('CODEX FINAL REPORT', $content);
        $this->assertStringContainsString('# Test Report', $content);

        unlink($report);
    }

    public function test_command_writes_public_mirror(): void
    {
        $report = sys_get_temp_dir().'/no-public.md';
        File::put($report, '# Test');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'public-mirror',
        ])->assertSuccessful();

        $this->assertFileExists($this->publicLatestPath);

        unlink($report);
    }

    public function test_command_writes_project_documentation(): void
    {
        $report = sys_get_temp_dir().'/doc-report.md';
        File::put($report, '# Documentation Test Report');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'doc-test',
        ])->assertSuccessful();

        $this->assertFileExists($this->documentationStoragePath);
        $this->assertFileExists($this->publicDocumentationPath);

        $content = File::get($this->documentationStoragePath);
        $this->assertStringContainsString('GREPLIO AI PROJECT HANDOFF', $content);
        $this->assertStringContainsString('# Documentation Test Report', $content);
        $this->assertStringContainsString('docs/greplio-complete-project-documentation.md', $content);

        unlink($report);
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

        $content = File::get($this->storagePath);
        $this->assertStringContainsString($body, $content);

        unlink($report);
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

    public function test_route_returns_text_plain(): void
    {
        $report = sys_get_temp_dir().'/route-test.md';
        File::put($report, '# Route Test');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'route-test',
        ])->assertSuccessful();

        $response = $this->get('/review/latest.txt');
        $this->assertTrue($response->isOk());
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('# Route Test', $response->content());

        unlink($report);
    }

    public function test_documentation_route_returns_text_plain(): void
    {
        $report = sys_get_temp_dir().'/doc-route-test.md';
        File::put($report, '# Documentation Route Test');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'doc-route-test',
        ])->assertSuccessful();

        $response = $this->get('/review/doc.txt');
        $this->assertTrue($response->isOk());
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-cache', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('GREPLIO AI PROJECT HANDOFF', $response->content());
        $this->assertStringContainsString('# Documentation Route Test', $response->content());

        unlink($report);
    }

    public function test_missing_latest_returns_friendly(): void
    {
        $response = $this->get('/review/latest.txt');
        $this->assertTrue($response->isOk());
        $this->assertStringContainsString('No review available', $response->content());
    }

    public function test_missing_documentation_returns_friendly(): void
    {
        $response = $this->get('/review/doc.txt');
        $this->assertTrue($response->isOk());
        $this->assertStringContainsString('No project documentation available', $response->content());
    }

    public function test_freshness_header_has_required_fields(): void
    {
        $report = sys_get_temp_dir().'/header-test.md';
        File::put($report, '# Test');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'header-test',
        ])->assertSuccessful();

        $content = File::get($this->storagePath);
        $this->assertStringContainsString('REVIEW_ID:', $content);
        $this->assertStringContainsString('BRANCH:', $content);
        $this->assertStringContainsString('HEAD:', $content);
        $this->assertStringContainsString('COMMIT_MESSAGE:', $content);
        $this->assertStringContainsString('GENERATED_AT:', $content);
        $this->assertStringContainsString('LABEL:', $content);

        unlink($report);
    }

    public function test_print_option_outputs_content(): void
    {
        $report = sys_get_temp_dir().'/print-test.md';
        File::put($report, '# Print Test Report');

        $this->artisan('greplio:write-latest-review', [
            '--report' => $report,
            '--label' => 'print-test',
            '--print' => true,
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('# Print Test Report')
            ->expectsOutputToContain('REVIEW_URL');

        $content = File::get($this->storagePath);
        $this->assertStringContainsString('REVIEW_ID:', $content);
        $this->assertStringContainsString('HEAD:', $content);
        $this->assertStringContainsString('# Print Test Report', $content);

        unlink($report);
    }

    public function test_helper_script_exists(): void
    {
        $this->assertFileExists(base_path('scripts/greplio-codex-finish.sh'));
        $this->assertTrue(is_executable(base_path('scripts/greplio-codex-finish.sh')));
    }

    public function test_helper_script_references_write_command(): void
    {
        $content = File::get(base_path('scripts/greplio-codex-finish.sh'));
        $this->assertStringContainsString('write-latest-review', $content);
        $this->assertStringNotContainsString('/tmp/codex-final-report.md', $content);
    }

    public function test_agents_md_has_mandatory_workflow(): void
    {
        $content = File::get(base_path('AGENTS.md'));
        $this->assertStringContainsString('Mandatory Greplio Codex Completion Workflow', $content);
        $this->assertStringContainsString('mktemp', $content);
    }

    public function test_agents_md_contains_report_rule(): void
    {
        $content = File::get(base_path('AGENTS.md'));
        $this->assertStringContainsString('write-latest-review', $content);
    }
}
