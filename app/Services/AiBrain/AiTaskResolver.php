<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;

/**
 * The one place that decides which provider and model a task uses, for the
 * runtime and for the admin screens. A choice saved on the prompt version wins;
 * otherwise the default of the task's role applies. There is no silent fallback.
 */
class AiTaskResolver
{
    public function __construct(private readonly AiTaskRegistry $tasks) {}

    public function resolve(string $key, ?AiBrainPrompt $prompt = null): AiTaskConfig
    {
        $settings = (array) $prompt?->model_settings;
        $route = $this->tasks->find($key)['route'] ?? 'generation';
        $routeProvider = (string) config("services.ai_brain.{$route}_provider", 'deepseek');
        $provider = (string) ($settings['provider'] ?? $routeProvider);
        $model = $settings['model']
            ?? ($provider === $routeProvider ? config("services.ai_brain.{$route}_model") : config("services.ai_brain.providers.{$provider}.model"));
        $source = isset($settings['provider']) || isset($settings['model']) ? 'task' : "{$route}_default";

        return new AiTaskConfig($key, $provider, is_string($model) && $model !== '' ? $model : null, $settings, $source);
    }
}
