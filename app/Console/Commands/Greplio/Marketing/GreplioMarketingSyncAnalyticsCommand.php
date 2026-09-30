<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Jobs\Greplio\SyncMarketingAnalyticsJob;
use Illuminate\Console\Command;

class GreplioMarketingSyncAnalyticsCommand extends Command
{
    protected $signature = 'greplio:marketing:sync-analytics {--limit=25}';

    protected $description = 'Refresh a bounded window of recent marketing post analytics';

    public function handle(): int
    {
        SyncMarketingAnalyticsJob::dispatch((int) $this->option('limit'));

        $this->info('Dispatched marketing analytics sync.');

        return self::SUCCESS;
    }
}
