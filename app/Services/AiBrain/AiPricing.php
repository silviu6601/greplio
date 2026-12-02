<?php

namespace App\Services\AiBrain;

class AiPricing
{
    /**
     * @return array{provider: string, model: string, input_rate: float, output_rate: float, status: string, source: ?string, checked_at: ?string, reserved_cost_usd: float}
     */
    public function quote(string $provider, ?string $model, int $projectedInputTokens, int $maxOutputTokens): array
    {
        $config = (array) config("services.ai_brain.providers.{$provider}", []);
        $model = trim((string) ($model ?: ($config['model'] ?? '')));
        $inputRate = $config['input_price_per_1m'] ?? null;
        $outputRate = $config['output_price_per_1m'] ?? null;

        if ($model === '' || ! is_numeric($inputRate) || ! is_numeric($outputRate)) {
            throw new AiBrainException(
                'pricing_unknown',
                "Pricing is not verified for provider '{$provider}' and model '{$model}'. The paid request was not sent.",
            );
        }

        return [
            'provider' => $provider,
            'model' => $model,
            'input_rate' => (float) $inputRate,
            'output_rate' => (float) $outputRate,
            'status' => (string) ($config['pricing_status'] ?? 'configured_estimate'),
            'source' => filled($config['pricing_source'] ?? null) ? (string) $config['pricing_source'] : null,
            'checked_at' => filled($config['pricing_checked_at'] ?? null) ? (string) $config['pricing_checked_at'] : null,
            'reserved_cost_usd' => round(
                ($projectedInputTokens / 1_000_000 * (float) $inputRate)
                + ($maxOutputTokens / 1_000_000 * (float) $outputRate),
                6,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $usage
     */
    public function estimatedCost(string $provider, ?string $model, array $usage): ?float
    {
        $inputTokens = $usage['input_tokens'] ?? null;
        $outputTokens = $usage['output_tokens'] ?? null;

        if (! is_numeric($inputTokens) || ! is_numeric($outputTokens)) {
            return null;
        }

        $quote = $this->quote($provider, $model, 0, 0);

        return round(
            ((int) $inputTokens / 1_000_000 * $quote['input_rate'])
            + ((int) $outputTokens / 1_000_000 * $quote['output_rate']),
            6,
        );
    }
}
