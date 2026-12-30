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
    public function compose(AiBrainPrompt $prompt, array $variables, array $conditions = []): string
    {
        $parts = $this->composeParts($prompt, $variables, $conditions);

        return trim("SYSTEM\n".$parts['system']."\n\nUSER\n".$parts['user']);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @param  array<string, string|array<string, string>>  $conditions  guardrail placeholder values, keyed by name;
     *                                                                   a condition is on when its name is present
     * @return array{system: string, user: string}
     */
    public function composeParts(AiBrainPrompt $prompt, array $variables, array $conditions = []): array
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

        $parts = [
            'system' => trim($replace((string) ($prompt->system_template ?: $prompt->body))),
            'user' => trim($replace((string) ($prompt->user_template ?: '{{prompt}}'))),
        ];

        foreach (app(AiTaskGuardrails::class)->for($prompt->key) as $guardrail) {
            if ($guardrail['when'] !== null && ! array_key_exists($guardrail['when'], $conditions)) {
                continue;
            }
            $parts[$guardrail['part']] .= "\n\n".preg_replace_callback('/\{([a-z_]+)\}/', fn (array $match): string => (string) ($conditions[$match[1]] ?? $match[0]), $guardrail['text']);
        }
        if ($prompt->exists) {
            app(AiRunContext::class)->composed($prompt, array_keys($conditions));
        }

        return $parts;
    }

    /** A task that ships with the application and has no stored version yet gets one; a stored one is never changed. */
    public function ensure(AiBrainFeature $feature, string $key, array $attributes): AiBrainPrompt
    {
        return $this->activeFor($feature, $key) ?? $feature->prompts()->firstOrCreate(['key' => $key, 'version' => 1], [
            'body' => (string) ($attributes['user_template'] ?? ''),
            'title' => $attributes['title'], 'purpose' => $attributes['purpose'] ?? null,
            'system_template' => $attributes['system_template'], 'user_template' => $attributes['user_template'],
            'variables' => $attributes['variables'], 'model_settings' => [], 'output_schema' => $attributes['output_schema'] ?? null,
            'status' => 'active', 'is_active' => true,
        ]);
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
