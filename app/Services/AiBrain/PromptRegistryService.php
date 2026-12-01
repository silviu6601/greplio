<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;

class PromptRegistryService
{
    public function activeFor(AiBrainFeature $feature, string $key): ?AiBrainPrompt
    {
        return $feature->prompts()
            ->where('key', $key)
            ->where('status', 'active')
            ->where('is_active', true)
            ->latest('version')
            ->first();
    }

    /**
     * @param  array<string, scalar|null>  $variables
     */
    public function compose(AiBrainPrompt $prompt, array $variables): string
    {
        $parts = $this->composeParts($prompt, $variables);

        return trim("SYSTEM\n".$parts['system']."\n\nUSER\n".$parts['user']);
    }

    /**
     * @param  array<string, scalar|null>  $variables
     * @return array{system: string, user: string}
     */
    public function composeParts(AiBrainPrompt $prompt, array $variables): array
    {
        $replace = fn (string $template): string => collect($variables)
            ->mapWithKeys(fn (mixed $value, string $key): array => [
                '{{'.$key.'}}' => is_scalar($value) || $value === null ? (string) $value : json_encode($value),
            ])
            ->reduce(fn (string $carry, string $value, string $key): string => str_replace($key, $value, $carry), $template);

        return [
            'system' => trim($replace((string) ($prompt->system_template ?: $prompt->body))),
            'user' => trim($replace((string) ($prompt->user_template ?: '{{prompt}}'))),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createDraft(AiBrainFeature $feature, string $key, array $attributes): AiBrainPrompt
    {
        $latestVersion = (int) $feature->prompts()->where('key', $key)->max('version');

        return $feature->prompts()->create([
            'key' => $key,
            'version' => $latestVersion + 1,
            'title' => $attributes['title'] ?? $key,
            'body' => $attributes['user_template'] ?? $attributes['body'] ?? '',
            'purpose' => $attributes['purpose'] ?? null,
            'system_template' => $attributes['system_template'] ?? null,
            'user_template' => $attributes['user_template'] ?? null,
            'variables' => $attributes['variables'] ?? [],
            'model_settings' => $attributes['model_settings'] ?? [],
            'output_schema' => $attributes['output_schema'] ?? null,
            'status' => 'draft',
            'is_active' => false,
        ]);
    }
}
