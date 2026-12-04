<?php

namespace App\Jobs;

use App\Models\FreeAuditConnection;
use App\Services\Prospects\ConnectedFreeAuditService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class BuildConnectedFreeAuditJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $backoff = 5;

    public int $timeout = 300;

    public function __construct(public int $connectionId) {}

    public function handle(ConnectedFreeAuditService $service): void
    {
        $connection = FreeAuditConnection::query()->findOrFail($this->connectionId);
        $service->build($connection);
    }

    public function failed(?\Throwable $exception): void
    {
        $connection = FreeAuditConnection::query()->find($this->connectionId);

        if ($connection instanceof FreeAuditConnection) {
            $connection->forceFill([
                'status' => 'failed',
                'last_error' => $exception === null ? null : mb_substr($exception->getMessage(), 0, 500),
            ])->save();
        }
    }
}
