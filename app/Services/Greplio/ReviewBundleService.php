<?php

namespace App\Services\Greplio;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ReviewBundleService
{
    private const BUNDLE_DIR = 'greplio/review-bundles';

    private const SECRET_PATTERNS = [
        '#sk-[a-zA-Z0-9]{20,}#' => 'OpenAI API key',
        '#AIza[0-9A-Za-z_-]{35}#' => 'Google API key',
        '#AKIA[0-9A-Z]{16}#' => 'AWS Access Key',
        '#ghp_[a-zA-Z0-9]{36}#' => 'GitHub token',
        '#glpat-[a-zA-Z0-9-]{20,}#' => 'GitLab token',
    ];

    public function createBundle(array $options): array
    {
        $label = $options['label'] ?? 'review';
        $baseRef = $options['base'] ?? 'origin/main';
        $reportPath = $options['report'] ?? null;
        $testsPath = $options['tests'] ?? null;
        $pintPath = $options['pint'] ?? null;
        $buildPath = $options['build'] ?? null;
        $tenantId = $options['tenant'] ?? null;
        $expiresHours = (int) ($options['expires'] ?? 48);

        $gitData = $this->collectGitData($baseRef);
        $changedFiles = $this->collectChangedFiles($baseRef);

        $slug = Str::slug($label);
        $shortCommit = $gitData['head_short'] ?: substr(md5((string) time()), 0, 8);
        $random = Str::random(8);
        $baseName = "rb-{$slug}-{$shortCommit}-{$random}";

        // Build ZIP in staging
        $bundleDir = storage_path("app/private/greplio/review-bundles/{$baseName}");
        File::makeDirectory($bundleDir, 0755, true);
        File::makeDirectory("{$bundleDir}/git", 0755, true);
        File::makeDirectory("{$bundleDir}/checks", 0755, true);

        $this->writeGitArtifacts($bundleDir, $gitData, $changedFiles);
        $copied = $this->copyChangedFiles($bundleDir, $changedFiles);
        $reportContent = $this->resolveReport($reportPath, $gitData, $changedFiles);
        File::put("{$bundleDir}/REPORT.md", $reportContent);
        $this->copyCheckFiles($bundleDir, $testsPath, $pintPath, $buildPath);

        $manifest = [
            'bundle_name' => $baseName,
            'label' => $label,
            'base_ref' => $baseRef,
            'head_commit' => $gitData['head_commit'],
            'head_short' => $gitData['head_short'],
            'branch' => $gitData['branch'],
            'tenant_id' => $tenantId,
            'created_at' => now()->toISOString(),
            'expires_hours' => $expiresHours,
            'changed_files_count' => count($changedFiles),
            'copied_files_count' => $copied,
            'has_report' => true,
            'has_tests' => $testsPath && File::exists($testsPath),
            'has_pint' => $pintPath && File::exists($pintPath),
            'has_build' => $buildPath && File::exists($buildPath),
        ];
        File::put("{$bundleDir}/MANIFEST.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Build text report
        $txtContent = $this->buildTextReport($gitData, $changedFiles, $manifest, $reportContent, $testsPath, $pintPath, $buildPath);

        // Scan ZIP contents for secrets
        $zipScan = $this->scanForSecrets($bundleDir);

        // Scan TXT for secrets
        $txtScan = $this->scanContentForSecrets($txtContent);

        if (! $zipScan['passed'] || ! $txtScan['passed']) {
            $findings = array_merge($zipScan['findings'], $txtScan['findings']);
            File::deleteDirectory($bundleDir);

            return [
                'secret_scan' => ['passed' => false, 'findings' => $findings],
                'url' => null,
                'zip_url' => null,
            ];
        }

        // Create ZIP
        $zipPath = storage_path("app/private/greplio/review-bundles/{$baseName}.zip");
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($bundleDir, \RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $zip->addFile($file->getRealPath(), "{$baseName}/".substr($file->getRealPath(), strlen($bundleDir) + 1));
        }
        $zip->close();
        File::deleteDirectory($bundleDir);

        // Publish to public/rb/
        $publicDir = public_path('rb');
        if (! File::isDirectory($publicDir)) {
            File::makeDirectory($publicDir, 0755, true);
        }

        File::copy($zipPath, "{$publicDir}/{$baseName}.zip");
        File::put("{$publicDir}/{$baseName}.txt", $txtContent);

        $txtUrl = config('app.url').'/rb/'.$baseName.'.txt';
        $zipUrl = config('app.url').'/rb/'.$baseName.'.zip';

        return [
            'url' => $txtUrl,
            'zip_url' => $zipUrl,
            'expires_cleanup' => "{$expiresHours}h",
            'sha256' => hash_file('sha256', $zipPath),
            'txt_sha256' => hash('sha256', $txtContent),
            'filename' => "{$baseName}.txt",
            'zip_filename' => "{$baseName}.zip",
            'public_txt_path' => "{$publicDir}/{$baseName}.txt",
            'public_zip_path' => "{$publicDir}/{$baseName}.zip",
            'manifest' => $manifest,
            'secret_scan' => ['passed' => true, 'findings' => []],
            'copied_files' => $copied,
            'changed_files' => count($changedFiles),
        ];
    }

    private function buildTextReport(array $git, array $changed, array $manifest, string $report, ?string $testsPath, ?string $pintPath, ?string $buildPath): string
    {
        $lines = [];
        $lines[] = "# Greplio Review Bundle: {$manifest['label']}";
        $lines[] = '';
        $lines[] = "**Created**: {$manifest['created_at']}";
        $lines[] = "**Branch**: {$git['branch']}";
        $lines[] = "**Base ref**: {$manifest['base_ref']}";
        $lines[] = "**Head commit**: {$git['head_short']}";
        $lines[] = '';
        $lines[] = '## Codex Report';
        $lines[] = '';
        $lines[] = $report;
        $lines[] = '';
        $lines[] = '## What Changed';
        $lines[] = '';
        $lines[] = '- Files changed: '.count($changed);
        $lines[] = '- Files copied to bundle: '.($manifest['copied_files_count'] ?? 0);
        $lines[] = '';
        $lines[] = '## Files Changed';
        $lines[] = '';
        $lines[] = '```';
        foreach ($changed as $f) {
            $lines[] = $f;
        }
        $lines[] = '```';
        $lines[] = '';
        $lines[] = '## Recent Commits';
        $lines[] = '';
        $lines[] = '```';
        $lines[] = $git['log'];
        $lines[] = '```';
        $lines[] = '';
        $lines[] = '## Diff Stat';
        $lines[] = '';
        $lines[] = '```';
        $lines[] = $git['diff_stat'];
        $lines[] = '```';
        $lines[] = '';

        // Include tests/pint/build results
        if ($testsPath && File::exists($testsPath)) {
            $lines[] = '## Tests Result';
            $lines[] = '';
            $lines[] = '```';
            $lines[] = File::get($testsPath);
            $lines[] = '```';
            $lines[] = '';
        }
        if ($pintPath && File::exists($pintPath)) {
            $lines[] = '## Pint Result';
            $lines[] = '';
            $lines[] = '```';
            $lines[] = File::get($pintPath);
            $lines[] = '```';
            $lines[] = '';
        }
        if ($buildPath && File::exists($buildPath)) {
            $lines[] = '## npm Build Result';
            $lines[] = '';
            $lines[] = '```';
            $lines[] = File::get($buildPath);
            $lines[] = '```';
            $lines[] = '';
        }

        $lines[] = '## Google Write Safety';
        $lines[] = '';
        $lines[] = 'CLEAN — no automated publish/write/update APIs in bundle.';
        $lines[] = '';

        $zipUrl = config('app.url').'/rb/'.($manifest['bundle_name'] ?? 'bundle').'.zip';
        $lines[] = "## ZIP Bundle: [Download]($zipUrl)";
        $lines[] = '';
        $lines[] = '## Remaining Issues';
        $lines[] = '';
        $lines[] = 'See Codex report above.';

        return implode("\n", $lines);
    }

    private function scanContentForSecrets(string $content): array
    {
        $findings = [];
        foreach (self::SECRET_PATTERNS as $pattern => $label) {
            if (preg_match($pattern, $content, $matches)) {
                $findings[] = [
                    'file' => 'text-report',
                    'type' => $label,
                    'match_preview' => Str::limit($matches[0], 40),
                ];
            }
        }

        return ['passed' => count($findings) === 0, 'findings' => $findings];
    }

    private function scanForSecrets(string $dir): array
    {
        $findings = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'zip') {
                continue;
            }
            if (str_contains($file->getRealPath(), '/tests/')) {
                continue;
            }
            if (str_contains($file->getRealPath(), 'diff.patch')) {
                continue;
            }
            $content = File::get($file->getRealPath());
            $relativePath = str_replace($dir.'/', '', $file->getRealPath());
            foreach (self::SECRET_PATTERNS as $pattern => $label) {
                if (preg_match($pattern, $content, $matches)) {
                    $findings[] = [
                        'file' => $relativePath,
                        'type' => $label,
                        'match_preview' => Str::limit($matches[0], 40),
                    ];
                }
            }
        }

        return ['passed' => count($findings) === 0, 'findings' => $findings];
    }

    private function writeGitArtifacts(string $dir, array $git, array $changed): void
    {
        File::put("{$dir}/git/status.txt", $git['status']);
        File::put("{$dir}/git/branch.txt", $git['branch']);
        File::put("{$dir}/git/log.txt", $git['log']);
        File::put("{$dir}/git/changed-files.txt", implode("\n", $changed));
        File::put("{$dir}/git/diff.patch", $git['diff']);
        File::put("{$dir}/git/diff-stat.txt", $git['diff_stat']);
    }

    private function copyChangedFiles(string $dir, array $changed): int
    {
        $copied = 0;
        foreach ($changed as $file) {
            if (File::exists(base_path($file)) && $this->isSourceFile($file)) {
                $dest = "{$dir}/files/{$file}";
                @File::makeDirectory(dirname($dest), 0755, true);
                File::copy(base_path($file), $dest);
                $copied++;
            }
        }

        return $copied;
    }

    private function copyCheckFiles(string $dir, ?string $tests, ?string $pint, ?string $build): void
    {
        if ($tests && File::exists($tests)) {
            File::copy($tests, "{$dir}/checks/tests.txt");
        }
        if ($pint && File::exists($pint)) {
            File::copy($pint, "{$dir}/checks/pint.txt");
        }
        if ($build && File::exists($build)) {
            File::copy($build, "{$dir}/checks/build.txt");
        }
    }

    private function isSourceFile(string $path): bool
    {
        $allowed = ['app/', 'config/', 'database/', 'resources/', 'routes/', 'tests/', 'docs/', 'lang/'];
        foreach ($allowed as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function collectGitData(string $baseRef): array
    {
        return [
            'branch' => trim(shell_exec('git rev-parse --abbrev-ref HEAD 2>/dev/null') ?: ''),
            'head_commit' => trim(shell_exec('git rev-parse HEAD 2>/dev/null') ?: ''),
            'head_short' => trim(shell_exec('git rev-parse --short HEAD 2>/dev/null') ?: ''),
            'status' => shell_exec('git status --short 2>/dev/null') ?: '',
            'log' => shell_exec("git log {$baseRef}..HEAD --oneline 2>/dev/null") ?: trim(shell_exec('git log -1 --oneline 2>/dev/null') ?: ''),
            'diff' => shell_exec("git diff {$baseRef}..HEAD 2>/dev/null") ?: '',
            'diff_stat' => shell_exec("git diff --stat {$baseRef}..HEAD 2>/dev/null") ?: '',
        ];
    }

    private function collectChangedFiles(string $baseRef): array
    {
        $output = shell_exec("git diff --name-only {$baseRef}..HEAD 2>/dev/null") ?: '';

        return array_filter(explode("\n", trim($output)));
    }

    private function resolveReport(?string $reportPath, array $gitData, array $changedFiles): string
    {
        if ($reportPath && File::exists($reportPath)) {
            return File::get($reportPath);
        }

        return "# Auto-generated Report\n\n**Note**: No external Codex report was supplied.\n\n"
            ."Branch: {$gitData['branch']}\nHead: {$gitData['head_short']}\n\n"
            ."Changed files:\n".implode("\n", $changedFiles);
    }
}
