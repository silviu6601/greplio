<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\ReviewBundleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class WriteLatestReviewCommand extends Command
{
    protected $signature = 'greplio:write-latest-review
                            {--report= : Path to Codex final report markdown (required)}
                            {--label=review : Short feature label}
                            {--print : Print the latest.txt content after writing}';

    protected $description = 'Write the latest Codex review to storage for /review/latest.txt';

    public function handle(): int
    {
        $reportPath = $this->option('report');
        $label = $this->option('label');

        if (! $reportPath || ! File::exists($reportPath)) {
            $this->error('--report is required and must point to an existing file.');

            return self::FAILURE;
        }

        $reportBody = File::get($reportPath);

        // Secret scan
        $svc = app(ReviewBundleService::class);
        $ref = new \ReflectionMethod($svc, 'scanContentForSecrets');
        $scan = $ref->invoke($svc, $reportBody);

        if (! $scan['passed']) {
            $this->error('Secret scan FAILED. Report contains potential secrets:');
            foreach ($scan['findings'] as $f) {
                $this->line("  - {$f['type']}");
            }

            return self::FAILURE;
        }

        $branch = trim(shell_exec('git rev-parse --abbrev-ref HEAD 2>/dev/null') ?: '');
        $head = trim(shell_exec('git rev-parse HEAD 2>/dev/null') ?: '');
        $shortHead = trim(shell_exec('git rev-parse --short HEAD 2>/dev/null') ?: '');
        $commitMsg = trim(shell_exec('git log -1 --format=%s 2>/dev/null') ?: '');
        $reviewId = now()->format('Ymd-His').'-'.$shortHead;

        $separator = str_repeat('=', 60);

        $header = "REVIEW_ID: {$reviewId}\n"
            ."BRANCH: {$branch}\n"
            ."HEAD: {$head}\n"
            ."COMMIT_MESSAGE: {$commitMsg}\n"
            .'GENERATED_AT: '.now()->toISOString()."\n"
            ."LABEL: {$label}\n"
            ."\n"
            ."{$separator}\n"
            ."CODEX FINAL REPORT\n"
            ."{$separator}\n\n"
            .$reportBody;

        $dir = storage_path('app/greplio/review');
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        File::put("{$dir}/latest.txt", $header);

        // Public mirror for direct Nginx/Cloudflare access
        $pubDir = public_path('review');
        if (! File::isDirectory($pubDir)) {
            File::makeDirectory($pubDir, 0755, true);
        }
        File::put("{$pubDir}/latest.txt", $header);

        $this->info('Latest review written.');
        if ($this->option('print')) {
            $this->newLine();
            $this->line(File::get("{$dir}/latest.txt"));
            $this->newLine();
        }
        $this->info('REVIEW_URL=https://dev.greplio.com/review/latest.txt');

        return self::SUCCESS;
    }
}
