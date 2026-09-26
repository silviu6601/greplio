<?php

namespace App\Console\Commands;

use App\Services\Greplio\Ops\GreplioDeliveryHealthService;
use Illuminate\Console\Command;

/**
 * Step 44 — email/in-app delivery readiness for the paid pilot.
 */
class GreplioDeliveryHealthCommand extends Command
{
    protected $signature = 'greplio:delivery-health {--json : Emit machine-readable JSON}';

    protected $description = 'Report mail transport, queue and notification delivery health (never sends an email)';

    public function handle(GreplioDeliveryHealthService $delivery): int
    {
        $health = $delivery->health();

        if ((bool) $this->option('json')) {
            $this->line(json_encode($health, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

            return $health['transport_reachable'] ? self::SUCCESS : self::FAILURE;
        }

        $this->table(['Key', 'Value'], [
            ['EMAIL_TRANSPORT_CONFIGURED', $health['transport_configured'] ? 'yes' : 'no'],
            ['EMAIL_TRANSPORT_REACHABLE', $health['transport_reachable'] ? 'yes' : 'no'],
            ['transport_detail', $health['transport_detail']],
            ['mailer', $health['mailer'].' (encryption: '.$health['encryption'].')'],
            ['from_address', $health['from_configured'] ? 'configured' : 'missing'],
            ['queue_connection', $health['queue_connection']],
            ['EMAIL_QUEUE_HEALTH', $health['queue_backlog'] !== null ? $health['queue_backlog'].' job(s) backed up' : 'unknown'],
            ['RECENT_FAILURES_7D', (string) $health['recent_failures_7d']],
            ['LAST_SUCCESSFUL_EMAIL_DELIVERY', (string) ($health['last_successful_delivery'] ?? 'never')],
            ['delivery_ledger', json_encode($health['delivery_ledger']) ?: '{}'],
            ['IN_APP_DELIVERIES_7D', (string) $health['in_app_deliveries_7d']],
        ]);

        $this->line('REAL_EMAIL_TEST=waiting_for_recipient (no approved test recipient configured; use --to=<email> in a future step to send a controlled test)');

        return $health['transport_reachable'] ? self::SUCCESS : self::FAILURE;
    }
}
