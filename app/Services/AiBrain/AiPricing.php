<?php

namespace App\Services\AiBrain;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class AiPricing
{
    /**
     * Quote a conservative worst-case reservation. Input is priced at the
     * model's peak cache-miss rate and output at the peak rate, so a cache
     * saving never causes the reservation to under-reserve.
     *
     * @return array{provider: string, model: string, input_rate: float, output_rate: float, status: string, source: ?string, checked_at: ?string, pricing_version: ?string, reserved_cost_usd: float}
     */
    public function quote(string $provider, ?string $model, int $projectedInputTokens, int $maxOutputTokens): array
    {
        $config = (array) config("services.ai_brain.providers.{$provider}", []);
        $model = trim((string) ($model ?: ($config['model'] ?? '')));
        [$inputRate, $outputRate, $pricingVersion] = $this->rates($config, $model, peak: true);

        if ($model === '' || $inputRate === null || $outputRate === null) {
            throw new AiBrainException(
                'pricing_unknown',
                "Pricing is not verified for provider '{$provider}' and model '{$model}'. The paid request was not sent.",
            );
        }

        return [
            'provider' => $provider,
            'model' => $model,
            'input_rate' => $inputRate,
            'output_rate' => $outputRate,
            'status' => (string) ($config['pricing_status'] ?? 'configured_estimate'),
            'source' => filled($config['pricing_source'] ?? null) ? (string) $config['pricing_source'] : null,
            'checked_at' => filled($config['pricing_checked_at'] ?? null) ? (string) $config['pricing_checked_at'] : null,
            'pricing_version' => $pricingVersion,
            'reserved_cost_usd' => round(
                ($projectedInputTokens / 1_000_000 * $inputRate)
                + ($maxOutputTokens / 1_000_000 * $outputRate),
                6,
            ),
        ];
    }

    /**
     * Calculate the actual estimated cost from observed usage, applying
     * cached/uncached input rates and peak/off-peak billing.
     *
     * @param  array<string, mixed>  $usage
     */
    public function calculateCost(string $provider, ?string $model, array $usage, ?CarbonInterface $at = null): ?float
    {
        $config = (array) config("services.ai_brain.providers.{$provider}", []);
        $model = trim((string) ($model ?: ($config['model'] ?? '')));
        $at ??= Carbon::now('UTC');
        $peak = $this->isPeakHour($at);

        $pricing = is_array($config['model_pricing'][$model] ?? null) ? $config['model_pricing'][$model] : null;

        if ($pricing === null) {
            [$inputRate, $outputRate] = $this->rates($config, $model, $peak);
            $inputTokens = $this->numeric($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null);
            $outputTokens = $this->numeric($usage['output_tokens'] ?? $usage['completion_tokens'] ?? null);

            if ($inputTokens === null || $outputTokens === null || $inputRate === null || $outputRate === null) {
                return null;
            }

            return round(
                ($inputTokens / 1_000_000 * $inputRate)
                + ($outputTokens / 1_000_000 * $outputRate),
                6,
            );
        }

        $hitRate = $this->tierRate($pricing['input_cache_hit_per_1m'], $peak);
        $missRate = $this->tierRate($pricing['input_cache_miss_per_1m'], $peak);
        $outputRate = $this->tierRate($pricing['output_per_1m'], $peak);
        $hit = $this->numeric($usage['cache_hit_tokens'] ?? null) ?? 0;
        $miss = $this->numeric($usage['cache_miss_tokens'] ?? null);
        $inputTokens = $this->numeric($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null);
        $outputTokens = $this->numeric($usage['output_tokens'] ?? $usage['completion_tokens'] ?? null);

        if ($miss === null && $inputTokens !== null) {
            $miss = max(0, $inputTokens - $hit);
        }

        if ($miss === null || $outputTokens === null || $hitRate === null || $missRate === null || $outputRate === null) {
            return null;
        }

        return round(
            ($hit / 1_000_000 * $hitRate)
            + ($miss / 1_000_000 * $missRate)
            + ($outputTokens / 1_000_000 * $outputRate),
            6,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: ?float, 1: ?float, 2: ?string}
     */
    private function rates(array $config, string $model, bool $peak): array
    {
        $pricing = is_array($config['model_pricing'][$model] ?? null) ? $config['model_pricing'][$model] : null;

        if ($pricing !== null) {
            return [
                $this->tierRate($pricing['input_cache_miss_per_1m'], $peak),
                $this->tierRate($pricing['output_per_1m'], $peak),
                (string) ($pricing['pricing_version'] ?? null),
            ];
        }

        return [
            is_numeric($config['input_price_per_1m'] ?? null) ? (float) $config['input_price_per_1m'] : null,
            is_numeric($config['output_price_per_1m'] ?? null) ? (float) $config['output_price_per_1m'] : null,
            null,
        ];
    }

    /**
     * @param  array{peak: float|int, offpeak: float|int}  $tier
     */
    private function tierRate(array $tier, bool $peak): ?float
    {
        $value = $peak ? ($tier['peak'] ?? null) : ($tier['offpeak'] ?? null);

        return is_numeric($value) ? (float) $value : null;
    }

    public function isPeakHour(CarbonInterface $at): bool
    {
        if (! $at->isWeekday()) {
            return false;
        }

        $time = (int) $at->format('Hi');

        return ($time >= 100 && $time < 400) || ($time >= 600 && $time < 1000);
    }

    public function pricingVersion(string $provider, ?string $model): ?string
    {
        $config = (array) config("services.ai_brain.providers.{$provider}", []);
        $model = trim((string) ($model ?: ($config['model'] ?? '')));

        return is_array($config['model_pricing'][$model] ?? null)
            ? (string) ($config['model_pricing'][$model]['pricing_version'] ?? null)
            : null;
    }

    private function numeric(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
