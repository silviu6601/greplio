<?php

namespace App\Services\Prospects;

use App\Models\ProspectBudgetReservation;
use App\Models\ProspectReport;
use App\Models\ProspectUsageDay;
use App\Models\ProviderCostEvent;
use Illuminate\Support\Facades\DB;

class ProspectBudgetService
{
    public function assertEnabled(): void
    {
        if (! config('services.prospect_intelligence.public_enabled', false)
            || ! config('services.prospect_intelligence.rights_confirmed', false)) {
            throw new ProspectIntelligenceException(
                'provider_rights_pending',
                'Public reports are not enabled until provider data-use rights are confirmed.',
            );
        }

        if ((float) config('services.prospect_intelligence.daily_cost_limit_usd', 0) <= 0) {
            throw new ProspectIntelligenceException(
                'budget_not_authorized',
                'Public provider spending has not been authorized.',
            );
        }
    }

    public function reserve(float $amount, string $reference): float
    {
        $this->assertEnabled();

        if ($amount <= 0) {
            throw new ProspectIntelligenceException('invalid_budget', 'A positive provider reservation is required.');
        }

        return DB::transaction(function () use ($amount, $reference): float {
            $referenceHash = hash('sha256', $reference);
            $existing = ProspectBudgetReservation::query()->where('reference_hash', $referenceHash)->first();

            if ($existing instanceof ProspectBudgetReservation) {
                return (float) $existing->reserved_usd;
            }

            ProspectUsageDay::query()->insertOrIgnore([
                'usage_date' => today()->toDateString(),
                'reserved_usd' => 0,
                'spent_usd' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $day = ProspectUsageDay::query()
                ->where('usage_date', today()->toDateString())
                ->firstOrFail();
            $day = ProspectUsageDay::query()->whereKey($day->getKey())->lockForUpdate()->firstOrFail();
            $limit = (float) config('services.prospect_intelligence.daily_cost_limit_usd');
            $committed = (float) $day->reserved_usd + (float) $day->spent_usd;

            if ($committed + $amount > $limit + 0.000001) {
                throw new ProspectIntelligenceException('budget_exceeded', 'The public analysis daily budget is exhausted.');
            }

            $day->forceFill(['reserved_usd' => (float) $day->reserved_usd + $amount])->save();
            ProspectBudgetReservation::query()->create([
                'reference_hash' => $referenceHash,
                'usage_date' => today()->toDateString(),
                'reserved_usd' => $amount,
                'status' => 'reserved',
            ]);

            return $amount;
        });
    }

    public function settle(string $reference, ?float $actualCost, ?ProspectReport $report = null): void
    {
        DB::transaction(function () use ($report, $reference, $actualCost): void {
            $reservation = ProspectBudgetReservation::query()
                ->where('reference_hash', hash('sha256', $reference))
                ->lockForUpdate()
                ->first();

            if (! $reservation instanceof ProspectBudgetReservation || $reservation->status !== 'reserved') {
                return;
            }

            $reserved = (float) $reservation->reserved_usd;
            $charged = $actualCost ?? $reserved;
            $day = ProspectUsageDay::query()
                ->where('usage_date', $reservation->usage_date->toDateString())
                ->lockForUpdate()
                ->firstOrFail();
            $day->forceFill([
                'reserved_usd' => max(0, (float) $day->reserved_usd - $reserved),
                'spent_usd' => (float) $day->spent_usd + $charged,
            ])->save();
            $reservation->forceFill([
                'actual_usd' => $charged,
                'status' => 'settled',
                'settled_at' => now(),
            ])->save();

            ProviderCostEvent::query()->create([
                'provider' => 'dataforseo',
                'operation' => 'prospect_analysis',
                'cost_type' => $actualCost === null ? 'reserved_worst_case' : 'provider_reported',
                'amount_usd' => $charged,
                'currency' => 'USD',
                'reference' => $reference,
                'metadata' => ['report_uuid' => $report?->uuid],
                'occurred_at' => now(),
            ]);
        });
    }
}
