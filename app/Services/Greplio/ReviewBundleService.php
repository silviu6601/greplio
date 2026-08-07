<?php

namespace App\Services\Greplio;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ReviewBundleService
{
    private const BUNDLE_DISK = 'private';

    private const BUNDLE_DIR = 'greplio/review-bundles';

    private const SECRET_PATTERNS = [
        '#sk-[a-zA-Z0-9]{20,}#' => 'OpenAI API key',
        '#AIza[0-9A-Za-z_-]{35}#' => 'Google API key',
        '#AKIA[0-9A-Z]{16}#' => 'AWS Access Key',
        '#ghp_[a-zA-Z0-9]{36}#' => 'GitHub token',
        '#glpat-[a-zA-Z0-9-]{20,}#' => 'GitLab token',
    ];

    /**
     * Create a review bundle ZIP and return metadata.
     */
    public function createBundle(array $options): array
    {
        $label = $options['label'] ?? 'review';
        $baseRef = $options['base'] ?? 'origin/main';
        $reportPath = $options['report'] ?? null;
        $testsPath = $options['tests'] ?? null;
        $pintPath = $options['pint'] ?? null;
        $buildPath = $options['build'] ?? null;
        $tenantId = $options['tenant'] ?? null;
        $expiresHours = (int) ($options['expires'] ?? 24);

        $ts = now()->format('Ymd-His');
        $slug = Str::slug($label);
        $bundleName = "review-bundle-{$slug}-{$ts}";
        $bundleDir = storage_path("app/private/greplio/review-bundles/{$bundleName}");
        File::makeDirectory($bundleDir, 0755, true);
        File::makeDirectory("{$bundleDir}/git", 0755, true);
        File::makeDirectory("{$bundleDir}/checks", 0755, true);

        // Collect git metadata
        $gitData = $this->collectGitData($baseRef);

        // Collect changed source files
        $changedFiles = $this->collectChangedFiles($baseRef);

        // Write git artifacts
        File::put("{$bundleDir}/git/status.txt", $gitData['status']);
        File::put("{$bundleDir}/git/branch.txt", $gitData['branch']);
        File::put("{$bundleDir}/git/log.txt", $gitData['log']);
        File::put("{$bundleDir}/git/changed-files.txt", implode("\n", $changedFiles));
        File::put("{$bundleDir}/git/diff.patch", $gitData['diff']);
        File::put("{$bundleDir}/git/diff-stat.txt", $gitData['diff_stat']);

        // Copy changed source files
        $copied = 0;
        foreach ($changedFiles as $file) {
            if (File::exists(base_path($file)) && $this->isSourceFile($file)) {
                $dest = "{$bundleDir}/files/{$file}";
                @File::makeDirectory(dirname($dest), 0755, true);
                File::copy(base_path($file), $dest);
                $copied++;
            }
        }

        // Write or generate report
        $reportContent = $this->resolveReport($reportPath, $gitData, $changedFiles);
        File::put("{$bundleDir}/REPORT.md", $reportContent);

        // Copy check artifacts
        if ($testsPath && File::exists($testsPath)) {
            File::copy($testsPath, "{$bundleDir}/checks/tests.txt");
        }
        if ($pintPath && File::exists($pintPath)) {
            File::copy($pintPath, "{$bundleDir}/checks/pint.txt");
        }
        if ($buildPath && File::exists($buildPath)) {
            File::copy($buildPath, "{$bundleDir}/checks/build.txt");
        }

        // Write manifest
        $manifest = [
            'bundle_name' => $bundleName,
            'label' => $label,
            'base_ref' => $baseRef,
            'head_commit' => $gitData['head_commit'],
            'head_short' => $gitData['head_short'],
            'branch' => $gitData['branch'],
            'tenant_id' => $tenantId,
            'created_at' => now()->toISOString(),
            'expires_cleanup' => "{$expiresHours}h",
            'expires_hours' => $expiresHours,
            'changed_files_count' => count($changedFiles),
            'copied_files_count' => $copied,
            'has_report' => true,
            'has_tests' => $testsPath && File::exists($testsPath),
            'has_pint' => $pintPath && File::exists($pintPath),
            'has_build' => $buildPath && File::exists($buildPath),
        ];
        File::put("{$bundleDir}/MANIFEST.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Scan for secrets
        $scanResult = $this->scanForSecrets($bundleDir);

        // Create ZIP
        $zipPath = storage_path("app/private/greplio/review-bundles/{$bundleName}.zip");
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($bundleDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $relativePath = substr($file->getRealPath(), strlen($bundleDir) + 1);
            $zip->addFile($file->getRealPath(), "{$bundleName}/{$relativePath}");
        }
        $zip->close();

        // Cleanup work dir
        File::deleteDirectory($bundleDir);

        // Compute hash
        $sha256 = hash_file('sha256', $zipPath);

        // Copy to public/rb/ for short direct URL access
        $publicDir = public_path('rb');
        if (! File::isDirectory($publicDir)) {
            File::makeDirectory($publicDir, 0755, true);
        }
        $publicPath = "{$publicDir}/{$bundleName}.zip";
        File::copy($zipPath, $publicPath);

        $url = config('app.url').'/rb/'.$bundleName.'.zip';

        return [
            'url' => $url,
            'expires_cleanup' => "{$expiresHours}h",
            'sha256' => $sha256,
            'filename' => "{$bundleName}.zip",
            'public_path' => $publicPath,
            'url' => $url,
            'expires_cleanup' => "{$expiresHours}h",
            'sha256' => $sha256,
            'filename' => "{$bundleName}.zip",
            'manifest' => $manifest,
            'secret_scan' => $scanResult,
            'copied_files' => $copied,
            'changed_files' => count($changedFiles),
        ];
    }

    /**
     * Scan bundle contents for secrets.
     */
    private function scanForSecrets(string $dir): array
    {
        $findings = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (str_contains($file->getRealPath(), 'diff.patch')) { continue; }
            if (str_contains($file->getRealPath(), '/tests/')) { continue; }
            if (str_contains($file->getRealPath(), '/test-scan/')) { continue; }
            if ($file->getExtension() === 'zip') {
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

        return [
            'passed' => count($findings) === 0,
            'findings' => $findings,
        ];
    }

    private function collectGitData(string $baseRef): array
    {
        $branch = trim(shell_exec('git rev-parse --abbrev-ref HEAD 2>/dev/null') ?: 'unknown');
        $head = trim(shell_exec('git rev-parse HEAD 2>/dev/null') ?: '');
        $headShort = trim(shell_exec('git rev-parse --short HEAD 2>/dev/null') ?: '');
        $status = shell_exec('git status --short 2>/dev/null') ?: '';
        $log = shell_exec("git log {$baseRef}..HEAD --oneline 2>/dev/null") ?: trim(shell_exec('git log -1 --oneline 2>/dev/null') ?: '');
        $diff = shell_exec("git diff {$baseRef}..HEAD 2>/dev/null") ?: '';
        $diffStat = shell_exec("git diff --stat {$baseRef}..HEAD 2>/dev/null") ?: '';

        return [
            'branch' => $branch,
            'head_commit' => $head,
            'head_short' => $headShort,
            'status' => $status,
            'log' => $log,
            'diff' => $diff,
            'diff_stat' => $diffStat,
        ];
    }

    private function collectChangedFiles(string $baseRef): array
    {
        $output = shell_exec("git diff --name-only {$baseRef}..HEAD 2>/dev/null") ?: '';

        return array_filter(explode("\n", trim($output)));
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

    private function resolveReport(?string $reportPath, array $gitData, array $changedFiles): string
    {
        if ($reportPath && File::exists($reportPath)) {
            return File::get($reportPath);
        }

        $lines = [
            '# Greplio Review Bundle Report',
            '',
            '## Summary',
            '',
            "- **Branch**: {$gitData['branch']}",
            "- **Head commit**: {$gitData['head_short']}",
            "- **Base ref**: {$gitData['branch']}",
            '- **Note**: No external Codex report was supplied.',
            '',
            '## Recent Commits',
            '',
            '```',
            $gitData['log'],
            '```',
            '',
            '## Changed Files',
            '',
            '```',
            implode("\n", $changedFiles),
            '```',
            '',
            '## Diff Stat',
            '',
            '```',
            $gitData['diff_stat'],
            '```',
            '',
            '## Git Status',
            '',
            '```',
            $gitData['status'],
            '```',
        ];

        return implode("\n", $lines);
    }
}
