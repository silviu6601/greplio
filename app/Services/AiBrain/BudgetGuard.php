<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Models\AiEvaluation;
use App\Models\AiResearchRun;

class BudgetGuard
{
    public function assertResearchCanRun(AiBrainFeature $feature): void
    {
        $budgets = (array) config('services.ai_brain.budgets', []);
        $daily = (float) ($budgets['daily'] ?? 0);
        $monthly = (float) ($budgets['monthly'] ?? 0);

        if ($daily > 0 && $this->researchCostSince(now()->startOfDay()) >= $daily) {
            throw new AiBrainException('budget_exceeded', 'Daily AI research budget has been reached.');
        }

        if ($monthly > 0 && $this->researchCostSince(now()->startOfMonth()) >= $monthly) {
            throw new AiBrainException('budget_exceeded', 'Monthly AI research budget has been reached.');
        }

        if ($feature->research_cost_limit !== null && (float) $feature->research_cost_total >= (float) $feature->research_cost_limit) {
            throw new AiBrainException('budget_exceeded', 'This module has reached its research cost limit.');
        }
    }

    public function assertResultWithinRunLimit(?float $estimatedCost): void
    {
        $limit = (float) config('services.ai_brain.budgets.per_run', 0);

        if ($limit > 0 && $estimatedCost !== null && $estimatedCost > $limit) {
            throw new AiBrainException('budget_exceeded', 'The AI request exceeded the per-run cost limit.');
        }
    }

    public function assertProjectedRunWithinLimit(string $provider, int $maxOutputTokens): void
    {
        $limit = (float) config('services.ai_brain.budgets.per_run', 0);
        $config = (array) config("services.ai_brain.providers.{$provider}", []);
        $inputRate = $config['input_price_per_1m'] ?? null;
        $outputRate = $config['output_price_per_1m'] ?? null;

        if ($limit <= 0 || ! is_numeric($inputRate) || ! is_numeric($outputRate)) {
            return;
        }

        $assumedInputTokens = (int) config('services.ai_brain.projected_input_tokens', 30000);
        $projected = ($assumedInputTokens / 1_000_000 * (float) $inputRate)
            + ($maxOutputTokens / 1_000_000 * (float) $outputRate);

        if ($projected > $limit) {
            throw new AiBrainException('budget_exceeded', 'The projected AI request exceeds the per-run cost limit.');
        }
    }

    public function recordResearch(AiBrainFeature $feature, ?float $estimatedCost): void
    {
        if ($estimatedCost === null) {
            return;
        }

        $feature->forceFill([
            'research_cost_total' => (float) $feature->research_cost_total + $estimatedCost,
        ])->save();
    }

    private function researchCostSince(\DateTimeInterface $since): float
    {
        return (float) AiResearchRun::query()
            ->where('created_at', '>=', $since)
            ->sum('estimated_cost')
            + (float) AiEvaluation::query()
                ->where('created_at', '>=', $since)
                ->sum('estimated_cost');
    }
}
