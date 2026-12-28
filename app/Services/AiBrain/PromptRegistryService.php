<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use Closure;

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
     * The version a feature may run. Only an approved, active one outside a development
     * deployment; there, the draft the caller offers runs until a version is approved.
     *
     * @param  Closure(): AiBrainPrompt  $draft
     */
    public function runnable(AiBrainFeature $feature, string $key, Closure $draft): AiBrainPrompt
    {
        if ($active = $this->activeFor($feature, $key)) {
            return $active;
        }
        if (! app(SimulatedExecutionGuard::class)->isDevelopmentDeployment()) {
            throw new AiBrainException('prompt_not_approved', "No approved version of {$key} is active.");
        }

        return $draft();
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    public function compose(AiBrainPrompt $prompt, array $variables): string
    {
        $parts = $this->composeParts($prompt, $variables);

        return trim("SYSTEM\n".$parts['system']."\n\nUSER\n".$parts['user']);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array{system: string, user: string}
     */
    public function composeParts(AiBrainPrompt $prompt, array $variables): array
    {
        foreach ((array) $prompt->variables as $name) {
            if (! is_string($name) || ! array_key_exists($name, $variables)) {
                throw new AiBrainException('invalid_prompt_variables', 'A required prompt variable is missing or invalid: '.(string) $name);
            }
        }

        $replace = static function (string $template) use ($variables): string {
            return preg_replace_callback('/\{\{([A-Za-z_][A-Za-z0-9_]*)\}\}/', static function (array $match) use ($variables): string {
                $name = $match[1];

                if (! array_key_exists($name, $variables)) {
                    throw new AiBrainException('invalid_prompt_variables', 'A template references a missing prompt variable.');
                }

                $value = $variables[$name];

                return is_scalar($value) || $value === null
                    ? (string) $value
                    : json_encode($value, JSON_THROW_ON_ERROR);
            }, $template);
        };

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
