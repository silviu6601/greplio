<?php

namespace App\Livewire;

use App\Jobs\BuildConnectedFreeAuditJob;
use App\Models\FreeAuditConnection;
use App\Models\ProspectReport;
use App\Services\Prospects\FreeAuditConnectionService;
use App\Services\Prospects\ProspectIntelligenceException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ConnectedFreeAudit extends Component
{
    public ?int $connectionId = null;

    public ?string $connectionUuid = null;

    /** @var array<int, array{id: string, name: string, address: ?string, avatar_url: ?string}> */
    public array $channels = [];

    public ?string $selectedChannelId = null;

    public ?int $reportId = null;

    public string $status = 'idle';

    public string $error = '';

    public function mount(): void
    {
        $this->connectionUuid = (string) session('free_audit_connection_uuid', '');
        $this->channels = (array) session('free_audit_channels', []);
        $connection = $this->connection();

        if ($connection === null) {
            $this->status = 'expired';
            $this->error = __('This Google connection has expired. Please connect Google again.');

            return;
        }

        $this->connectionId = $connection->getKey();
        $this->selectedChannelId = $connection->selected_channel_id;
        $report = $connection->reports()->latest('id')->first();

        if ($report instanceof ProspectReport) {
            $this->reportId = $report->getKey();
            $this->status = $report->status;
        } elseif ($connection->status === 'selected') {
            $this->status = 'selected';
        } else {
            $this->status = $this->channels === [] ? 'no_locations' : 'selecting';
        }
    }

    public function selectChannel(string $channelId): void
    {
        $connection = $this->connectionOrFail();
        $rateKey = 'free-audit-select:'.$connection->getKey();

        if (! RateLimiter::attempt($rateKey, 3, fn (): bool => true, 3600)) {
            $this->error = __('Too many attempts. Please connect Google again.');

            return;
        }

        try {
            $channel = app(FreeAuditConnectionService::class)->selectChannel($connection, $channelId);
            $this->selectedChannelId = (string) $channel['id'];
            $this->status = 'running';
            $this->error = '';

            BuildConnectedFreeAuditJob::dispatch($connection->getKey())->onQueue('ai');
        } catch (ValidationException $exception) {
            $this->error = (string) collect($exception->errors())->flatten()->first();
        } catch (ProspectIntelligenceException $exception) {
            $this->error = $exception->getMessage();
        }
    }

    public function refreshReport(): void
    {
        $report = $this->report();

        if (! $report instanceof ProspectReport && $this->connectionId !== null) {
            $report = ProspectReport::query()
                ->where('audit_mode', 'connected')
                ->where('connection_id', $this->connectionId)
                ->latest('id')
                ->first();

            if ($report instanceof ProspectReport) {
                $this->reportId = $report->getKey();
            }
        }

        if ($report instanceof ProspectReport) {
            $this->status = $report->status;
        }
    }

    public function render()
    {
        return view('livewire.connected-free-audit', [
            'report' => $this->report(),
            'connectedEnabled' => (bool) config('services.free_audit.enabled', true)
                && app(FreeAuditConnectionService::class)->isConfigured(),
        ]);
    }

    private function report(): ?ProspectReport
    {
        if (! $this->reportId) {
            return null;
        }

        return ProspectReport::query()
            ->whereKey($this->reportId)
            ->where('audit_mode', 'connected')
            ->where('connection_id', $this->connectionId)
            ->first();
    }

    private function connection(): ?FreeAuditConnection
    {
        if (! $this->connectionUuid) {
            return null;
        }

        return FreeAuditConnection::query()
            ->where('uuid', $this->connectionUuid)
            ->first();
    }

    private function connectionOrFail(): FreeAuditConnection
    {
        $connection = $this->connection();

        if (! $connection instanceof FreeAuditConnection || ! $connection->isUsable()) {
            throw new ProspectIntelligenceException('connection_expired', 'This Google connection has expired. Please connect Google again.');
        }

        if (! hash_equals((string) $this->connectionUuid, (string) $connection->uuid)) {
            throw new ProspectIntelligenceException('connection_invalid', 'This Google connection does not match your session.');
        }

        return $connection;
    }
}
