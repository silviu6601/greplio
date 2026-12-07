<?php

namespace App\Services\Prospects;

use App\Models\ProspectProviderCall;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use Closure;
use Throwable;

class ProspectProviderCheckpointService
{
    /**
     * @param  Closure(): array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status?: int}  $callback
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status?: int}
     */
    public function run(
        ProspectSearch $search,
        ?ProspectReport $report,
        string $operation,
        Closure $callback,
    ): array {
        return $this->execute($search, $report, 'search:'.$search->getKey(), $operation, $callback);
    }

    /**
     * Run a paid provider operation for a connected audit, which has no
     * ProspectSearch record yet. Idempotency is keyed by the caller-supplied
     * connection reference instead of a search identifier.
     *
     * @param  Closure(): array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status?: int}  $callback
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status?: int}
     */
    public function runWithoutSearch(
        ?ProspectReport $report,
        string $reference,
        string $operation,
        Closure $callback,
    ): array {
        return $this->execute(null, $report, $reference, $operation, $callback);
    }

    /**
     * @param  Closure(): array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status?: int}  $callback
     * @return array{items: array<int, array<string, mixed>>, cost_usd: float|null, raw_status?: int}
     */
    private function execute(
        ?ProspectSearch $search,
        ?ProspectReport $report,
        string $reference,
        string $operation,
        Closure $callback,
    ): array {
        $key = hash('sha256', implode('|', [
            $reference,
            'report:'.($report?->getKey() ?? 'none'),
            $operation,
        ]));
        $inserted = ProspectProviderCall::query()->insertOrIgnore([
            'prospect_search_id' => $search?->getKey(),
            'prospect_report_id' => $report?->getKey(),
            'operation' => $operation,
            'idempotency_key' => $key,
            'status' => 'running',
            'attempt' => 1,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $checkpoint = ProspectProviderCall::query()->where('idempotency_key', $key)->firstOrFail();

        if ($checkpoint->status === 'succeeded' && is_array($checkpoint->result)) {
            return $checkpoint->result;
        }

        if ($checkpoint->status !== 'running') {
            throw new ProspectIntelligenceException(
                'provider_checkpoint_'.$checkpoint->status,
                'This paid provider operation already has an unresolved outcome. It will not be repeated automatically.',
            );
        }

        if ($inserted === 0 && $checkpoint->started_at?->gt(now()->subMinutes(10))) {
            throw new ProspectIntelligenceException(
                'provider_call_in_progress',
                'This provider operation is already running.',
            );
        }

        if ($checkpoint->started_at?->lt(now()->subMinutes(10))) {
            $checkpoint->forceFill([
                'status' => 'ambiguous',
                'error_code' => 'stale_checkpoint',
                'error_message' => 'The previous provider attempt did not record a definitive outcome.',
                'finished_at' => now(),
            ])->save();

            throw new ProspectIntelligenceException(
                'provider_checkpoint_ambiguous',
                'A previous provider call has an unknown outcome and requires reconciliation.',
            );
        }

        try {
            $result = $callback();
            $checkpoint->forceFill([
                'status' => 'succeeded',
                'result' => $result,
                'cost_usd' => $result['cost_usd'],
                'cost_basis' => $result['cost_usd'] === null ? 'price_unknown' : 'provider_reported',
                'finished_at' => now(),
            ])->save();

            return $result;
        } catch (Throwable $exception) {
            $ambiguous = $exception instanceof ProfileOptimizationException
                && in_array($exception->category, ['provider_unavailable', 'network_error', 'timeout'], true);
            $checkpoint->forceFill([
                'status' => $ambiguous ? 'ambiguous' : 'failed',
                'error_code' => $exception instanceof ProfileOptimizationException
                    ? $exception->category
                    : 'provider_failure',
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
                'finished_at' => now(),
            ])->save();

            throw $exception;
        }
    }
}
