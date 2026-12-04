<?php

namespace App\Console\Commands;

use App\Services\Prospects\FreeAuditConnectionService;
use Illuminate\Console\Command;

class CleanupFreeAuditConnections extends Command
{
    protected $signature = 'free-audit:cleanup';

    protected $description = 'Disconnect and expire abandoned free-audit Google connections';

    public function handle(FreeAuditConnectionService $service): int
    {
        $cleaned = $service->cleanupExpired();
        $this->info($cleaned.' expired free-audit connection(s) were cleaned up.');

        return self::SUCCESS;
    }
}
