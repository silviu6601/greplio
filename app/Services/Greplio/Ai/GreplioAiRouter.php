<?php

namespace App\Services\Greplio\Ai;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\Contracts\GreplioAiTextProvider;
use App\Services\Greplio\Ai\Providers\DeepSeekTextProvider;
use App\Services\Greplio\Ai\Providers\OpenAiTextProvider;

/**
 * Greplio AI gateway for manager/domain services.
 *
 * Managers request a business task (GreplioAiTask) and receive a normalized
 * GreplioAiResult. Provider selection is configuration-driven
 * (services.greplio.ai_manager): DEV defaults to DeepSeek Flash, production
 * sets the provider to openai. There is intentionally no automatic fallback:
 * a configured provider failure fails safely and visibly.
 *
 * Image generation is not routed through this gateway; Greplio retains the
 * existing OpenAI image pipeline (GooglePostImageGenerator) as its image
 * provider.
 */
class GreplioAiRouter
{
    public function __construct(
        private readonly DeepSeekTextProvider $deepSeekTextProvider,
        private readonly OpenAiTextProvider $openAiTextProvider,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $options
     */
    public function run(string $task, array $input, array $options = []): GreplioAiResult
    {
        if (! in_array($task, GreplioAiTask::supported(), true)) {
            throw GreplioAiException::unsupportedTask($task);
        }

        /*
         * Explicit provider override for callers whose provider selection is
         * owned outside the ai_manager task map (e.g. Greplio corporate
         * marketing reads services.greplio.marketing.text.*). The default
         * per-task/global resolution is unchanged.
         */
        $provider = is_string($options['provider'] ?? null) && filled($options['provider'])
            ? (string) $options['provider']
            : $this->resolveProvider($task);

        $adapter = $this->resolveAdapter($provider);

        $taskConfig = config("services.greplio.ai_manager.tasks.{$task}", []);
        if (is_array($taskConfig) && filled($taskConfig['model'] ?? null) && blank($options['model'] ?? null)) {
            $options['model'] = $taskConfig['model'];
        }

        return $adapter->run($task, $input, $options);
    }

    private function resolveProvider(string $task): string
    {
        $taskProvider = config("services.greplio.ai_manager.tasks.{$task}.provider");

        return is_string($taskProvider) && filled($taskProvider)
            ? $taskProvider
            : (string) config('services.greplio.ai_manager.provider', 'deepseek');
    }

    private function resolveAdapter(string $provider): GreplioAiTextProvider
    {
        return match ($provider) {
            'deepseek' => $this->deepSeekTextProvider,
            'openai' => $this->openAiTextProvider,
            default => throw new GreplioAiException(
                GreplioAiException::CATEGORY_NOT_CONFIGURED,
                "AI provider '{$provider}' is not supported.",
            ),
        };
    }
}
