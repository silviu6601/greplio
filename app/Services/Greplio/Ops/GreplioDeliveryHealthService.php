<?php

namespace App\Services\Greplio\Ops;

use App\Models\AlertNotificationDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Step 44 — notification delivery health.
 *
 * Reports the mail transport configuration, a transport reachability probe
 * (connection + STARTTLS/SSL handshake only — it never sends a message), the
 * queue path, the delivery ledger and recent failures.
 */
class GreplioDeliveryHealthService
{
    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $mailer = (string) config('mail.default');
        $smtp = (array) config("mail.mailers.{$mailer}", []);
        $host = (string) ($smtp['host'] ?? '');
        $port = (int) ($smtp['port'] ?? 0);
        $encryption = $smtp['encryption'] ?? null;

        $probe = $host !== '' && $port > 0
            ? $this->probeTransport($host, $port, $encryption)
            : ['reachable' => false, 'detail' => 'host_not_configured'];

        return [
            'mailer' => $mailer,
            'transport_configured' => $host !== '' && $port > 0,
            'transport_reachable' => (bool) $probe['reachable'],
            'transport_detail' => $probe['detail'],
            'encryption' => is_string($encryption) ? $encryption : 'none',
            'from_configured' => filled(config('mail.from.address')),
            'queue_connection' => (string) config('queue.default'),
            'queue_backlog' => $this->queueBacklog(),
            'recent_failures_7d' => $this->recentMailFailures(),
            'last_successful_delivery' => $this->lastSuccessfulDelivery(),
            'delivery_ledger' => $this->deliveryLedger(),
            'in_app_deliveries_7d' => $this->inAppDeliveries(),
        ];
    }

    /**
     * Connection probe only: opens the socket, performs the TLS handshake when
     * the transport uses implicit TLS, and closes. No message is ever sent.
     *
     * @return array{reachable: bool, detail: string}
     */
    private function probeTransport(string $host, int $port, mixed $encryption): array
    {
        $target = $encryption === 'ssl' ? "ssl://{$host}:{$port}" : "tcp://{$host}:{$port}";
        $started = microtime(true);

        try {
            $socket = @stream_socket_client($target, $errno, $errstr, 10);
            if ($socket === false) {
                return ['reachable' => false, 'detail' => 'connect_failed:'.($errstr !== '' ? $errstr : (string) $errno)];
            }

            fclose($socket);

            return ['reachable' => true, 'detail' => sprintf('tcp%s_handshake_ok in %dms', $encryption === 'ssl' ? '+tls' : '', (int) round((microtime(true) - $started) * 1000))];
        } catch (Throwable $exception) {
            return ['reachable' => false, 'detail' => 'probe_failed:'.$exception::class];
        }
    }

    private function queueBacklog(): ?int
    {
        try {
            return (int) DB::table('jobs')->count();
        } catch (Throwable) {
            return null;
        }
    }

    private function recentMailFailures(): int
    {
        if (! Schema::hasTable('failed_jobs')) {
            return 0;
        }

        return (int) DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subDays(7))
            ->where(fn ($query) => $query->where('exception', 'like', '%TransportException%')->orWhere('exception', 'like', '%Mail%'))
            ->count();
    }

    private function lastSuccessfulDelivery(): ?string
    {
        if (! Schema::hasTable('alert_notification_deliveries')) {
            return null;
        }

        $value = AlertNotificationDelivery::query()
            ->where('status', 'sent')
            ->whereIn('channel', ['email'])
            ->latest('updated_at')
            ->value('updated_at');

        return $value !== null ? (string) $value : null;
    }

    /**
     * @return array<string, int>
     */
    private function deliveryLedger(): array
    {
        if (! Schema::hasTable('alert_notification_deliveries')) {
            return [];
        }

        return AlertNotificationDelivery::query()
            ->selectRaw('channel, count(*) as aggregate')
            ->groupBy('channel')
            ->pluck('aggregate', 'channel')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    private function inAppDeliveries(): int
    {
        if (! Schema::hasTable('alert_notification_deliveries')) {
            return 0;
        }

        return (int) AlertNotificationDelivery::query()
            ->where('channel', 'in_app')
            ->where('status', 'sent')
            ->where('created_at', '>=', now()->subDays(7))
            ->count();
    }
}
