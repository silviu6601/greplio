<?php

namespace App\Console\Commands;

use App\Services\Prospects\ProspectReportAccessService;
use Illuminate\Console\Command;

class PurgeProspectReports extends Command
{
    protected $signature = 'prospect-intelligence:purge';

    protected $description = 'Redact expired public prospect provider content';

    public function handle(ProspectReportAccessService $access): int
    {
        $access->purgeExpired();
        $this->info('Expired public prospect content was redacted.');

        return self::SUCCESS;
    }
}
