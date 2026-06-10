<?php

namespace App\Console\Commands;

use App\Services\Greplio\WeeklyReportDeliveryService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:send-weekly-reports {--tenant= : Restrict to one tenant id} {--channels=email : Comma-separated channels: email,sms,slack,teams} {--dry-run : Generate reports and recipient decisions without sending delivery}')]
#[Description('Generate scheduled Greplio Weekly/HQ reports and deliver selected channel notices.')]
class SendWeeklyReportsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(WeeklyReportDeliveryService $deliveryService): int
    {
        $counts = $deliveryService->sendScheduledWeeklyReports(
            tenantId: filled($this->option('tenant')) ? (int) $this->option('tenant') : null,
            dryRun: (bool) $this->option('dry-run'),
            channels: $this->option('channels'),
        );

        $this->info(sprintf(
            'Weekly reports processed: %d tenant(s), %d report(s), %d sent, %d skipped, %d failed.',
            $counts['tenants'],
            $counts['reports'],
            $counts['sent'],
            $counts['skipped'],
            $counts['failed'],
        ));

        return self::SUCCESS;
    }
}
