<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;

/**
 * The one place that decides which provider and model a task uses, for the
 * runtime and for the admin screens. A choice saved on the prompt version wins;
 * otherwise the default of the task's role applies. There is no silent fallback: a task
 * with private data is refused on a processor that is not approved for it.
 */
class AiTaskResolver
{
    public function __construct(private readonly AiTaskRegistry $tasks) {}

    /** @param  bool  $invented  true only for previews and tests on invented input */
    public function resolve(string $key, ?AiBrainPrompt $prompt = null, bool $invented = false): AiTaskConfig
    {
        $settings = (array) $prompt?->model_settings;
        $private = in_array($key, AiTaskRegistry::PRIVATE_DATA, true);
        $route = $private ? 'private' : ($this->tasks->find($key)['route'] ?? 'generation');
        $routeProvider = (string) config("services.ai_brain.{$route}_provider", 'deepseek');
        $provider = (string) ($settings['provider'] ?? $routeProvider);
        $model = $settings['model']
            ?? ($provider === $routeProvider ? config("services.ai_brain.{$route}_model") : config("services.ai_brain.providers.{$provider}.model"));
        $source = isset($settings['provider']) || isset($settings['model']) ? 'task' : "{$route}_default";

        if ($private && ! $invented && ! $this->eligible($provider)) {
            throw new AiBrainException('processor_not_eligible', "'{$key}' handles private data and '{$provider}' is not approved for it. Nothing was sent.");
        }

        return new AiTaskConfig($key, $provider, is_string($model) && $model !== '' ? $model : null, $settings, $source);
    }

    public function eligible(string $provider): bool
    {
        return (bool) config("services.ai_brain.providers.{$provider}.private_data", false);
    }
}
