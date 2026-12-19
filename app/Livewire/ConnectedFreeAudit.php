<?php

namespace App\Livewire;

use App\Models\FreeAuditConnection;
use App\Models\ProspectReport;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\Prospects\ConnectedFreeAuditService;
use App\Services\Prospects\FreeAuditConnectionService;
use App\Services\Prospects\ProspectIntelligenceException;
use Illuminate\Database\Eloquent\Collection;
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

    public bool $generating = false;

    public string $status = 'idle';

    public string $error = '';

    public function mount(): void
    {
        $this->connectionUuid = (string) session('free_audit_connection_uuid', '');
        $this->channels = (array) session('free_audit_channels', []);
        $connection = $this->authorizedConnection();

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
        if ($this->generating) {
            return;
        }

        $connection = $this->connectionOrFail();

        if (! app(FreeAuditConnectionService::class)->regenerationAllowed()) {
            $rateKey = 'free-audit-select:'.$connection->getKey();

            if (! RateLimiter::attempt($rateKey, 3, fn (): bool => true, 3600)) {
                $this->error = __('Too many selection attempts. Please wait before trying again.');

                return;
            }
        }

        $this->error = '';
        $this->generating = true;
        $this->status = 'submitting';

        try {
            $report = app(ConnectedFreeAuditService::class)->queue($connection, $channelId);
            $this->selectedChannelId = (string) data_get($report->source_metadata, 'channel_id', $channelId);
            $this->reportId = $report->getKey();
            $this->status = $report->status;
        } catch (ValidationException $exception) {
            $this->error = (string) collect($exception->errors())->flatten()->first();
            $this->generating = false;
        } catch (ProspectIntelligenceException $exception) {
            $this->error = $exception->getMessage();
            $this->generating = false;
        } catch (BundleSocialException $exception) {
            $this->error = $exception->getMessage();
            $this->generating = false;
        }
    }

    public function regenerate(): void
    {
        if ($this->generating) {
            return;
        }

        $connection = $this->connectionOrFail();

        if (blank($connection->selected_channel_id)) {
            $this->error = __('Choose a Google location first.');

            return;
        }

        $this->error = '';
        $this->generating = true;
        $this->status = 'submitting';

        try {
            $report = app(ConnectedFreeAuditService::class)->queue(
                $connection,
                (string) $connection->selected_channel_id,
                fresh: true,
            );
            $this->reportId = $report->getKey();
            $this->status = $report->status;
        } catch (ValidationException $exception) {
            $this->error = (string) collect($exception->errors())->flatten()->first();
            $this->generating = false;
        } catch (ProspectIntelligenceException|BundleSocialException $exception) {
            $this->error = $exception->getMessage();
            $this->generating = false;
        }
    }

    public function refreshReport(): void
    {
        $report = $this->report();

        $connection = $this->authorizedConnection();

        if (! $report instanceof ProspectReport && $connection !== null) {
            $report = ProspectReport::query()
                ->where('audit_mode', 'connected')
                ->where('connection_id', $connection->getKey())
                ->latest('id')
                ->first();

            if ($report instanceof ProspectReport) {
                $this->reportId = $report->getKey();
            }
        }

        if ($report instanceof ProspectReport) {
            $this->status = $report->status;

            if (in_array($report->status, ['completed', 'completed_partial', 'failed', 'revoked'], true)) {
                $this->generating = false;
            }
        }
    }

    /**
     * @return Collection<int, ProspectReport>
     */
    public function previousReports(): Collection
    {
        $connection = $this->authorizedConnection();

        if ($connection === null) {
            return new Collection;
        }

        return ProspectReport::query()
            ->where('audit_mode', 'connected')
            ->where('connection_id', $connection->getKey())
            ->when($this->reportId !== null, fn ($query) => $query->whereKeyNot($this->reportId))
            ->whereIn('status', ['completed', 'completed_partial'])
            ->latest('id')
            ->get();
    }

    /**
     * @return array{current: ?string, updated_at: ?string, stages: array<int, array{key: string, label: string, status: string}>}
     */
    public function progress(): array
    {
        $report = $this->report();

        if (! $report instanceof ProspectReport || ! is_array($report->progress)) {
            return ['current' => null, 'updated_at' => null, 'stages' => []];
        }

        return $report->progress;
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

        $connection = $this->authorizedConnection();

        if ($connection === null) {
            return null;
        }

        return ProspectReport::query()
            ->whereKey($this->reportId)
            ->where('audit_mode', 'connected')
            ->where('connection_id', $connection->getKey())
            ->first();
    }

    private function authorizedConnection(): ?FreeAuditConnection
    {
        $uuid = (string) session('free_audit_connection_uuid', '');

        if ($uuid === '') {
            return null;
        }

        $connection = FreeAuditConnection::query()
            ->where('uuid', $uuid)
            ->first();

        if ($connection instanceof FreeAuditConnection
            && ($connection->isUsable() || ($connection->status === 'completed' && $connection->hasCompletedReport()))) {
            return $connection;
        }

        return null;
    }

    private function connectionOrFail(): FreeAuditConnection
    {
        $connection = $this->authorizedConnection();

        if (! $connection instanceof FreeAuditConnection || ! $connection->isUsable()) {
            throw new ProspectIntelligenceException('connection_expired', 'This Google connection has expired. Please connect Google again.');
        }

        return $connection;
    }
}
