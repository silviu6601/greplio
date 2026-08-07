<?php

namespace App\Console\Commands\Greplio;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class ReviewBundlesCleanCommand extends Command
{
    protected $signature = 'greplio:review-bundles-clean
                            {--older-than=48 : Delete bundles older than N hours}';

    protected $description = 'Clean up old review bundles from public/rb/ and private staging';

    public function handle(): int
    {
        $hours = (int) $this->option('older-than');
        $cutoff = now()->subHours($hours);

        $count = 0;

        // Clean public/rb/
        $publicDir = public_path('rb');
        if (File::isDirectory($publicDir)) {
            foreach (File::files($publicDir) as $file) {
                if ($file->getExtension() === 'zip' && $file->getMTime() < $cutoff->timestamp) {
                    File::delete($file->getRealPath());
                    $count++;
                }
            }
        }

        // Clean private staging
        $privateDir = storage_path('app/private/greplio/review-bundles');
        if (File::isDirectory($privateDir)) {
            foreach (File::files($privateDir) as $file) {
                if ($file->getExtension() === 'zip' && $file->getMTime() < $cutoff->timestamp) {
                    File::delete($file->getRealPath());
                    $count++;
                }
            }
        }

        $this->info("Cleaned {$count} old review bundles (older than {$hours}h).");

        return self::SUCCESS;
    }
}
