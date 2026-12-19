<?php

namespace App\Livewire;

use App\Models\FreeAuditConnection;
use App\Models\ProspectReport;
use App\Services\Prospects\GrowthOpportunityEngine;
use App\Services\Prospects\ProspectIntelligenceException;
use App\Services\Prospects\ProspectReportService;
use Illuminate\Support\Collection;
use Livewire\Component;

class GrowthOpportunityQuestions extends Component
{
    public ?int $reportId = null;

    public ?string $connectionUuid = null;

    public ?int $savedId = null;

    public string $error = '';

    private ?ProspectReport $resolvedReport = null;

    private ?FreeAuditConnection $resolvedConnection = null;

    public function mount(): void
    {
        $this->resolve();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function questions(): Collection
    {
        $report = $this->report();

        if ($report === null) {
            return new Collection;
        }

        $growth = app(GrowthOpportunityEngine::class)->generate(
            $report,
            null,
            null,
            (string) $this->connection()->team_id,
            false,
        );

        return collect((array) ($growth['questions'] ?? []));
    }

    public function answer(string $subjectKey, string $decision, ?string $availability = null): void
    {
        $report = $this->report();

        if ($report === null) {
            $this->error = __('This question is no longer available.');

            return;
        }

        try {
            app(GrowthOpportunityEngine::class)->recordDecision(
                $report,
                'service',
                $subjectKey,
                $decision,
                $availability,
                (string) $this->connection()->team_id,
            );
            app(ProspectReportService::class)->refreshGrowthOpportunities(
                $report,
                null,
                null,
                (string) $this->connection()->team_id,
            );
            $this->savedId = $subjectKey;
            $this->error = '';
        } catch (ProspectIntelligenceException $exception) {
            $this->error = $exception->getMessage();
        }
    }

    public function render()
    {
        return view('livewire.growth-opportunity-questions', [
            'questions' => $this->questions(),
        ]);
    }

    private function resolve(): void
    {
        $connection = FreeAuditConnection::query()
            ->where('uuid', (string) $this->connectionUuid)
            ->first();

        if (! $connection instanceof FreeAuditConnection || ! $connection->isUsable()) {
            $this->error = __('This Google connection has expired. Connect Google again to answer questions.');

            return;
        }

        $this->resolvedConnection = $connection;
        $this->resolvedReport = ProspectReport::query()
            ->whereKey((int) $this->reportId)
            ->where('audit_mode', 'connected')
            ->where('connection_id', $connection->getKey())
            ->whereIn('status', ['completed', 'completed_partial'])
            ->first();
    }

    private function report(): ?ProspectReport
    {
        return $this->resolvedReport;
    }

    private function connection(): ?FreeAuditConnection
    {
        return $this->resolvedConnection;
    }
}
