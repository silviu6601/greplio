<?php

namespace App\Services\Prospects;

use App\Models\ProspectBudgetReservation;
use App\Models\ProspectReport;
use App\Models\ProspectUsageDay;
use App\Models\ProviderCostEvent;
use App\Services\TestingSpend;
use Illuminate\Support\Facades\DB;

class ProspectBudgetService
{
    public function __construct(private readonly ProspectSettingsService $settings) {}

    public function assertEnabled(): void
    {
        if (! $this->settings->rightsConfirmed()) {
            throw new ProspectIntelligenceException(
                'provider_rights_pending',
                'Public reports are not enabled until provider data-use rights are confirmed.',
            );
        }

        if (! $this->settings->publicEnabled()) {
            throw new ProspectIntelligenceException('public_disabled', 'Public analysis is disabled.');
        }

        if ($this->settings->paused()) {
            throw new ProspectIntelligenceException('public_paused', 'New public scans are paused.');
        }

        if ($this->settings->dailyLimit() <= 0 || $this->settings->totalLimit() <= 0) {
            throw new ProspectIntelligenceException(
                'budget_not_authorized',
                'Public provider spending has not been authorized.',
            );
        }
    }

    public function assertInternalValidationEnabled(): void
    {
        if (! (bool) config('profile_audit.internal_benchmark.enabled', false)) {
            throw new ProspectIntelligenceException(
                'internal_validation_disabled',
                'Internal profile-audit validation is not enabled.',
            );
        }

        if ((float) config('profile_audit.internal_benchmark.daily_limit_usd', 0) <= 0
            || (float) config('profile_audit.internal_benchmark.authorized_total_usd', 0) <= 0) {
            throw new ProspectIntelligenceException(
                'budget_not_authorized',
                'Internal profile-audit validation has no authorized budget.',
            );
        }
    }

    public function reserve(
        float $amount,
        string $reference,
        string $category = 'provider',
        bool $internalValidation = false,
    ): float {
        if ($internalValidation) {
            $this->assertInternalValidationEnabled();
        } else {
            $this->assertEnabled();
        }

        if ($amount <= 0) {
            throw new ProspectIntelligenceException('invalid_budget', 'A positive provider reservation is required.');
        }

        return DB::transaction(function () use ($amount, $reference, $category, $internalValidation): float {
            $testDay = TestingSpend::active() ? TestingSpend::lockDay() : null;
            $referenceHash = hash('sha256', $reference);
            $existing = ProspectBudgetReservation::query()->where('reference_hash', $referenceHash)->first();

            if ($existing instanceof ProspectBudgetReservation) {
                return (float) $existing->reserved_usd;
            }

            if ($testDay !== null) {
                $day = $testDay;
                if (TestingSpend::exceeds($amount)) {
                    throw new ProspectIntelligenceException('budget_exceeded', 'The shared $100 daily testing budget is exhausted.');
                }
            } else {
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
                $limit = $internalValidation
                    ? (float) config('profile_audit.internal_benchmark.daily_limit_usd', 0)
                    : $this->settings->dailyLimit();
                $committed = $this->reservationCommitted($internalValidation, today()->toDateString());

                if ($committed + $amount > $limit + 0.000001) {
                    throw new ProspectIntelligenceException('budget_exceeded', $internalValidation
                        ? 'The internal validation daily budget is exhausted.'
                        : 'The public analysis daily budget is exhausted.');
                }

                $totalCommitted = $this->reservationCommitted($internalValidation);

                $totalLimit = $internalValidation
                    ? (float) config('profile_audit.internal_benchmark.authorized_total_usd', 0)
                    : $this->settings->totalLimit();

                if ($totalCommitted + $amount > $totalLimit + 0.000001) {
                    throw new ProspectIntelligenceException('total_budget_exceeded', $internalValidation
                        ? 'The internal validation total budget is exhausted.'
                        : 'The total public testing budget is exhausted.');
                }
            }

            $day->forceFill(['reserved_usd' => (float) $day->reserved_usd + $amount])->save();
            ProspectBudgetReservation::query()->create([
                'reference_hash' => $referenceHash,
                'usage_date' => today()->toDateString(),
                'reserved_usd' => $amount,
                'category' => $internalValidation ? 'internal_'.$category : $category,
                'status' => 'reserved',
            ]);

            return $amount;
        });
    }

    /**
     * Committed spend is read from reservation records rather than the
     * aggregate usage-day rollup. Public and internal validation have separate
     * limits, so their reservations must never be counted against one another.
     */
    private function reservationCommitted(bool $internalValidation, ?string $usageDate = null): float
    {
        $query = DB::table('prospect_budget_reservations')
            ->selectRaw('SUM(CASE WHEN status = ? THEN COALESCE(actual_usd, reserved_usd) ELSE reserved_usd END) as committed', ['settled']);

        if ($usageDate !== null) {
            $query->where('usage_date', $usageDate);
        }

        if ($internalValidation) {
            $query->where('category', 'like', 'internal\_%');
        } else {
            $query->where('category', 'not like', 'internal\_%');
        }

        return (float) $query->value('committed');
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
                'provider' => str_contains((string) $reservation->category, 'ai') ? 'greplio_ai' : 'dataforseo',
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
