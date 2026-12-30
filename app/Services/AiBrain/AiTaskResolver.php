<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainPrompt;
use App\Models\AiExecution;

/**
 * The one place that decides which provider and model a task uses, for the runtime and for the admin
 * screens. Every task runs on the owner's standard route; a different route saved on a version counts only
 * with the owner's recorded approval. There is no fallback: a task with private data is refused on a
 * processor that is not approved for it.
 */
class AiTaskResolver
{
    public function __construct(private readonly AiTaskRegistry $tasks, private readonly AiProviderPolicy $policy) {}

    /**
     * What would run, without sending anything. For admin screens, version hashes and history rows.
     */
    public function route(string $key, ?AiBrainPrompt $prompt = null): AiTaskConfig
    {
        $settings = (array) $prompt?->model_settings;
        [$provider, $model] = $this->proposed($prompt);
        $exception = ! $this->policy->isStandard($provider, $model) && $this->policy->hasRouteApproval($prompt, $provider, $model);
        if (! $exception) {
            [$provider, $model] = [AiProviderPolicy::PROVIDER, AiProviderPolicy::MODEL];
        }
        $definition = $this->tasks->find($key);

        return new AiTaskConfig($key, $provider, $model, $settings, $exception ? 'owner_exception' : 'standard', $definition['thinking'] ?? 'enabled');
    }

    /**
     * The route stored on a version, which may not be permitted to run.
     *
     * @return array{0: string, 1: string}
     */
    public function proposed(?AiBrainPrompt $prompt): array
    {
        $provider = (string) (data_get($prompt?->model_settings, 'provider') ?: AiProviderPolicy::PROVIDER);
        $model = data_get($prompt?->model_settings, 'model')
            ?: ($provider === AiProviderPolicy::PROVIDER ? AiProviderPolicy::MODEL : config("services.ai_brain.providers.{$provider}.model"));

        return [$provider, (string) $model];
    }

    /** @param  bool  $invented  true only for previews and tests on invented input */
    public function resolve(string $key, ?AiBrainPrompt $prompt = null, bool $invented = false): AiTaskConfig
    {
        $task = $this->route($key, $prompt);

        if (! $invented && $this->blocked($key, $task->provider)) {
            $message = "'{$key}' handles private data and '{$task->provider}' is not approved for it. Nothing was sent.";
            AiExecution::query()->create([
                'ai_brain_feature_id' => $prompt?->ai_brain_feature_id, 'ai_brain_prompt_id' => $prompt?->getKey(), 'operation' => $key,
                'provider' => $task->provider, 'model' => (string) $task->model, 'status' => 'blocked', 'cost_basis' => 'unavailable',
                'input_summary' => ['policy' => AiProviderPolicy::VERSION], 'error_category' => 'processor_not_eligible', 'error_message' => $message,
            ]);

            // Customer screens show this message, so the task and provider names stay in the history row.
            throw new AiBrainException('processor_not_eligible', __('This AI step is not available yet. Nothing was sent to any AI service.'));
        }

        return $task;
    }

    /** For callers with a deterministic fallback: null when the task is blocked, which is recorded. */
    public function resolveOrNull(string $key, ?AiBrainPrompt $prompt = null): ?AiTaskConfig
    {
        try {
            return $this->resolve($key, $prompt);
        } catch (AiBrainException $exception) {
            if ($exception->category !== 'processor_not_eligible') {
                throw $exception;
            }

            return null;
        }
    }

    /** True when real input for this task may not be sent to its processor. */
    public function blocked(string $key, ?string $provider = null): bool
    {
        return AiTaskRegistry::isPrivate($key) && ! $this->eligible($provider ?? AiProviderPolicy::PROVIDER);
    }

    public function eligible(string $provider): bool
    {
        return (bool) config("services.ai_brain.providers.{$provider}.private_data", false);
    }
}
