<?php

namespace App\Services\AiBrain;

use App\Models\AiExecution;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** The providers and models an administrator can choose from. Never returns a key or header. */
class AiProviderInventory
{
    /** @return array<string, array<string, mixed>> */
    public function providers(): array
    {
        return collect((array) config('services.ai_brain.providers'))->map(fn (array $config, string $key): array => [
            'key' => $key,
            'configured' => filled($config['api_key'] ?? null),
            'models' => (array) ($config['models'] ?? []),
            'test' => Cache::get("ai-provider-test:{$key}"),
            'last_success' => AiExecution::query()->where('provider', $key)->where('status', 'success')->latest('id')->value('created_at'),
            'last_failure' => AiExecution::query()->where('provider', $key)->where('status', 'failed')->latest('id')->first(['created_at', 'error_category']),
        ])->all();
    }

    /** @return array<string, string> "provider/model" => label, only what a task with these needs can run on */
    public function choices(array $needs = []): array
    {
        $choices = [];
        foreach ((array) config('services.ai_brain.providers') as $key => $config) {
            if (blank($config['api_key'] ?? null)) {
                continue;
            }
            foreach ((array) ($config['models'] ?? []) as $model => $details) {
                if (array_diff($needs, (array) $details['supports']) === []) {
                    $choices["{$key}/{$model}"] = "{$key} / {$model}";
                }
            }
        }

        return $choices;
    }

    public function model(string $provider, ?string $model): ?array
    {
        return config("services.ai_brain.providers.{$provider}.models")[$model] ?? null;
    }

    /** Lists the models the configured key can reach. Free: no model is run. */
    public function test(string $provider): array
    {
        $config = (array) config("services.ai_brain.providers.{$provider}", []);
        $result = ['at' => now()->toIso8601String(), 'ok' => false, 'status' => null, 'reachable_models' => []];

        if (filled($config['api_key'] ?? null)) {
            try {
                $response = Http::baseUrl(rtrim((string) $config['base_url'], '/'))->withToken($config['api_key'])->acceptJson()->timeout(20)->connectTimeout(5)->get('/models');
                $result = [...$result, 'ok' => $response->successful(), 'status' => $response->status(),
                    'reachable_models' => array_values(array_intersect(array_column((array) $response->json('data'), 'id'), array_keys((array) ($config['models'] ?? []))))];
            } catch (Throwable) {
                $result['status'] = 'no connection';
            }
        }
        Cache::forever("ai-provider-test:{$provider}", $result);

        return $result;
    }
}
