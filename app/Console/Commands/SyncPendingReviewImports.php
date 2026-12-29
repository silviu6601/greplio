<?php

namespace App\Console\Commands;

use App\Models\BusinessReviewImport;
use App\Services\ReviewManager\ReviewIngestionService;
use Illuminate\Console\Command;

class SyncPendingReviewImports extends Command
{
    protected $signature = 'reviews:sync-pending-imports';

    protected $description = 'Poll unfinished Google review imports and apply completed review lists.';

    public function handle(ReviewIngestionService $ingestion): int
    {
        if (! config('services.review_manager.auto_sync_enabled', false)) {
            $this->info('Automatic review synchronization is disabled.');

            return self::SUCCESS;
        }

        $imports = BusinessReviewImport::query()
            ->with('location')
            ->whereIn('status', BusinessReviewImport::UNFINISHED)
            ->latest('id')
            ->limit(50)
            ->get();

        foreach ($imports as $import) {
            try {
                $ingestion->poll($import);
            } catch (\Throwable $exception) {
                $this->warn("Review import {$import->getKey()} failed: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
