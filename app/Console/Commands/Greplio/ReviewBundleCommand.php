<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\ReviewBundleService;
use Illuminate\Console\Command;

class ReviewBundleCommand extends Command
{
    protected $signature = 'greplio:review-bundle
                            {--base=origin/main : Base git ref for diff}
                            {--label=review : Short label for the bundle}
                            {--tenant= : Optional tenant ID}
                            {--report= : Path to Codex final report markdown}
                            {--tests= : Path to test output file}
                            {--pint= : Path to pint output file}
                            {--build= : Path to build output file}
                            {--expires=48 : Hours until cleanup}';

    protected $description = 'Create a sanitized Greplio review bundle with TXT report and ZIP';

    public function handle(ReviewBundleService $service): int
    {
        $result = $service->createBundle($this->options());

        if (! $result['secret_scan']['passed']) {
            $this->error('Secret scan FAILED. Bundle contains potential secrets:');
            foreach ($result['secret_scan']['findings'] as $f) {
                $this->line("  - {$f['type']} in {$f['file']}");
            }
            $this->newLine();
            $this->error('No files published. Fix the secrets and try again.');

            return self::FAILURE;
        }

        $this->info('Review bundle created successfully.');
        $this->newLine();

        $this->line('REVIEW_URL='.$result['url']);
        $this->line('ZIP_URL='.$result['zip_url']);
        $this->line('bundle_sha256='.$result['sha256']);
        $this->line('txt_sha256='.$result['txt_sha256']);
        $this->line('expires_cleanup_after='.$result['expires_cleanup']);
        $this->newLine();

        $this->info("Changed files: {$result['changed_files']} | Copied: {$result['copied_files']}");
        $this->info('Secret scan: PASSED');

        return self::SUCCESS;
    }
}
