<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Models\AiCostReservation;
use App\Models\AiEvaluation;
use App\Models\AiResearchRun;
use App\Services\TestingSpend;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class BudgetGuard
{
    public function __construct(private readonly AiPricing $pricing) {}

    private function openReservations(): float
    {
        return (float) AiCostReservation::query()
            ->where('status', 'reserved')
            ->where('expires_at', '>', now())
            ->sum('reserved_cost_usd');
    }

    public function committedToday(): float
    {
        return $this->paidSpendSince(now()->startOfDay()) + $this->openReservations();
    }

    public function assertResearchCanRun(AiBrainFeature $feature, float $additionalReservation = 0): void
    {
        $this->assertWithinGlobalBudget($additionalReservation);

        if ($feature->research_cost_limit !== null && (float) $feature->research_cost_total >= (float) $feature->research_cost_limit) {
            throw new AiBrainException('budget_exceeded', 'This module has reached its AI cost limit.');
        }
    }

    /**
     * Daily and monthly spending limits apply to every AI call, regardless of
     * whether it is shared feature research or per-business generation.
     */
    public function assertWithinGlobalBudget(float $additionalReservation = 0): void
    {
        if (TestingSpend::active()) {
            if (TestingSpend::exceeds($additionalReservation)) {
                throw new AiBrainException('budget_exceeded', 'The shared $100 daily testing budget is exhausted.');
            }

            return;
        }

        $budgets = (array) config('services.ai_brain.budgets', []);
        $daily = (float) ($budgets['daily'] ?? 0);
        $monthly = (float) ($budgets['monthly'] ?? 0);
        $openReservations = $this->openReservations();

        if ($daily > 0 && $this->paidSpendSince(now()->startOfDay()) + $openReservations + $additionalReservation > $daily) {
            throw new AiBrainException('budget_exceeded', 'Daily AI budget has been reached.');
        }

        if ($monthly > 0 && $this->paidSpendSince(now()->startOfMonth()) + $openReservations + $additionalReservation > $monthly) {
            throw new AiBrainException('budget_exceeded', 'Monthly AI budget has been reached.');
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
        $quote = $this->pricing->quote(
            $provider,
            null,
            (int) config('services.ai_brain.projected_input_tokens', 30000),
            $maxOutputTokens,
        );
        $projected = $quote['reserved_cost_usd'];

        if ($projected > $limit) {
            throw new AiBrainException('budget_exceeded', 'The projected AI request exceeds the per-run cost limit.');
        }
    }

    public function reserve(
        AiBrainFeature $feature,
        string $operation,
        string $provider,
        ?string $model,
        int $maxOutputTokens,
        ?int $projectedInputTokens = null,
        ?float $operationCap = null,
    ): AiCostReservation {
        $quote = $this->pricing->quote(
            $provider,
            $model,
            $projectedInputTokens ?? (int) config('services.ai_brain.projected_input_tokens', 30000),
            $maxOutputTokens,
        );

        return DB::transaction(function () use ($feature, $operation, $quote, $operationCap): AiCostReservation {
            if (TestingSpend::active()) {
                TestingSpend::lockDay();
            }

            $locked = AiBrainFeature::query()->whereKey($feature->getKey())->lockForUpdate()->firstOrFail();
            $perRun = (float) config('services.ai_brain.budgets.per_run', 0);

            if ($perRun > 0 && $quote['reserved_cost_usd'] > $perRun) {
                throw new AiBrainException('budget_exceeded', 'The projected AI request exceeds the per-run cost limit.');
            }

            if ($operationCap !== null && $operationCap > 0 && $quote['reserved_cost_usd'] > $operationCap) {
                throw new AiBrainException('budget_exceeded', 'The projected AI request exceeds this operation\'s cost limit.');
            }

            $this->assertResearchCanRun($locked, $quote['reserved_cost_usd']);
            $open = (float) AiCostReservation::query()
                ->where('ai_brain_feature_id', $locked->getKey())
                ->where('status', 'reserved')
                ->where('expires_at', '>', now())
                ->sum('reserved_cost_usd');

            if ($locked->research_cost_limit !== null
                && (float) $locked->research_cost_total + $open >= (float) $locked->research_cost_limit) {
                throw new AiBrainException('budget_exceeded', 'This module has insufficient remaining AI budget.');
            }

            return AiCostReservation::query()->create([
                'uuid' => (string) Str::uuid(),
                'ai_brain_feature_id' => $locked->getKey(),
                'operation' => $operation,
                'provider' => $quote['provider'],
                'model' => $quote['model'],
                'status' => 'reserved',
                'pricing_status' => $quote['status'],
                'reserved_cost_usd' => $quote['reserved_cost_usd'],
                'cost_basis' => 'worst_case_reservation',
                'expires_at' => now()->addMinutes(15),
            ]);
        });
    }

    /**
     * Per-business generation reservation. It enforces the global daily and
     * monthly limits plus the operation cost cap, but deliberately does not
     * consume the feature's shared research budget. Generation spend is still
     * recorded on the reservation row, so daily and monthly accounting remain
     * accurate without blocking production generation once a module's research
     * budget is exhausted.
     */
    public function reserveOperation(
        AiBrainFeature $feature,
        string $operation,
        string $provider,
        ?string $model,
        int $maxOutputTokens,
        ?int $projectedInputTokens = null,
        ?float $operationCap = null,
    ): AiCostReservation {
        $quote = $this->pricing->quote(
            $provider,
            $model,
            $projectedInputTokens ?? (int) config('services.ai_brain.projected_input_tokens', 30000),
            $maxOutputTokens,
        );

        return DB::transaction(function () use ($feature, $operation, $quote, $operationCap): AiCostReservation {
            if (TestingSpend::active()) {
                TestingSpend::lockDay();
            }

            $locked = AiBrainFeature::query()->whereKey($feature->getKey())->lockForUpdate()->firstOrFail();
            $perRun = (float) config('services.ai_brain.budgets.per_run', 0);

            if ($perRun > 0 && $quote['reserved_cost_usd'] > $perRun) {
                throw new AiBrainException('budget_exceeded', 'The projected AI request exceeds the per-run cost limit.');
            }

            if ($operationCap !== null && $operationCap > 0 && $quote['reserved_cost_usd'] > $operationCap) {
                throw new AiBrainException('budget_exceeded', 'The projected AI request exceeds this operation\'s cost limit.');
            }

            $this->assertWithinGlobalBudget($quote['reserved_cost_usd']);

            return AiCostReservation::query()->create([
                'uuid' => (string) Str::uuid(),
                'ai_brain_feature_id' => $locked->getKey(),
                'operation' => $operation,
                'provider' => $quote['provider'],
                'model' => $quote['model'],
                'status' => 'reserved',
                'pricing_status' => $quote['status'],
                'reserved_cost_usd' => $quote['reserved_cost_usd'],
                'cost_basis' => 'worst_case_reservation',
                'expires_at' => now()->addMinutes(15),
            ]);
        });
    }

    public function settleSuccess(AiCostReservation $reservation, AiProviderResult $result): void
    {
        $estimated = $result->estimatedCost ?? (float) $reservation->reserved_cost_usd;

        $reservation->forceFill([
            'status' => 'settled',
            'estimated_cost_usd' => $estimated,
            'provider_confirmed_cost_usd' => null,
            'cost_basis' => $result->estimatedCost === null ? 'worst_case_missing_usage' : 'estimated_from_usage_tokens',
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'settled_at' => now(),
        ])->save();
    }

    public function settleFailure(AiCostReservation $reservation, Throwable $exception, bool $recordResearch = true): void
    {
        $category = $exception instanceof AiBrainException ? $exception->category : 'unknown_error';
        $notSent = in_array($category, ['not_configured', 'pricing_unknown', 'invalid_prompt_variables'], true);
        $rejected = $exception instanceof AiBrainException && $exception->rejectedByProvider();

        // A paid request that failed without reported usage has an unknown cost, not the
        // worst-case reservation. Never add a hypothetical figure to actual expenditure.
        if ($notSent || $rejected) {
            $estimated = 0.0;
            $basis = $notSent ? 'not_sent' : 'rejected_not_billed';
        } else {
            $estimated = null;
            $basis = 'failed_no_usage_unknown';
        }

        $reservation->forceFill([
            'status' => 'failed',
            'estimated_cost_usd' => $estimated,
            'cost_basis' => $basis,
            'error_category' => $category,
            'error_message' => mb_substr($exception->getMessage(), 0, 1000),
            'settled_at' => now(),
        ])->save();

        if ($recordResearch && $estimated !== null && $estimated > 0) {
            $feature = $reservation->feature;

            if ($feature instanceof AiBrainFeature) {
                $feature->forceFill([
                    'research_cost_total' => (float) $feature->research_cost_total + $estimated,
                ])->save();
            }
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

    private function paidSpendSince(\DateTimeInterface $since): float
    {
        $settledReservations = (float) AiCostReservation::query()
            ->where('created_at', '>=', $since)
            ->whereIn('status', ['settled', 'failed'])
            ->sum('estimated_cost_usd');
        $expiredReservations = (float) AiCostReservation::query()
            ->where('created_at', '>=', $since)
            ->where('status', 'reserved')
            ->where('expires_at', '<=', now())
            ->sum('reserved_cost_usd');
        $legacyResearch = (float) AiResearchRun::query()
            ->where('created_at', '>=', $since)
            ->whereNull('ai_cost_reservation_id')
            ->sum('estimated_cost')
            + (float) AiEvaluation::query()
                ->where('created_at', '>=', $since)
                ->whereNull('ai_cost_reservation_id')
                ->sum('estimated_cost');

        return round($settledReservations + $expiredReservations + $legacyResearch, 6);
    }
}
