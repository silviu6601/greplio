<?php

namespace App\Services\Greplio\Marketing;

use App\Models\BlogPost;
use App\Models\MarketingGenerationRun;
use App\Models\MarketingPost;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Marketing-scoped wrapper around the shared GreplioAiRouter.
 *
 * Marketing tasks share the router, providers, structured-output contract and
 * observability with the rest of Greplio. What differs is provider/model
 * selection (services.greplio.marketing.text.*), the optional fallback and the
 * generation-run evidence recorded for every call.
 */
class MarketingAiGateway
{
    public function __construct(private readonly GreplioAiRouter $router) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $options
     * @return array{ok: bool, result: ?GreplioAiResult, error: ?string, category: ?string}
     */
    public function generate(
        string $task,
        array $input,
        array $options = [],
        ?MarketingPost $post = null,
        ?BlogPost $blogPost = null,
    ): array {
        $attempts = $this->providerAttempts();
        $lastError = null;
        $lastCategory = null;

        foreach ($attempts as $index => [$provider, $model]) {
            $attemptOptions = $options;
            $attemptOptions['provider'] = $provider;

            if (filled($model)) {
                $attemptOptions['model'] = $model;
            }

            $startedAt = microtime(true);

            try {
                $result = $this->router->run($task, $input, $attemptOptions);

                $this->record($task, $post, $blogPost, $result->provider, $result->model, 'succeeded', [
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'latency_ms' => (int) round($result->latencyMs ?? ((microtime(true) - $startedAt) * 1000)),
                    'failure_reason' => null,
                ]);

                return ['ok' => true, 'result' => $result, 'error' => null, 'category' => null];
            } catch (GreplioAiException $exception) {
                $lastError = $exception->getMessage();
                $lastCategory = $exception->errorCategory;
            } catch (Throwable $exception) {
                $lastError = 'Marketing AI generation failed.';
                $lastCategory = GreplioAiException::CATEGORY_UNKNOWN;
                report($exception);
            }

            $this->record($task, $post, $blogPost, $provider, $model ?: null, 'failed', [
                'input_tokens' => null,
                'output_tokens' => null,
                'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'failure_reason' => $lastCategory.($index + 1 < count($attempts) ? ' (fallback next)' : ''),
            ]);

            Log::warning('greplio.marketing.ai_failed', [
                'task' => $task,
                'provider' => $provider,
                'category' => $lastCategory,
                'marketing_post_uuid' => $post?->uuid,
            ]);
        }

        return ['ok' => false, 'result' => null, 'error' => $lastError, 'category' => $lastCategory];
    }

    /**
     * Provider/model attempts in order: primary then (optionally) fallback.
     *
     * Provider strings are never hardcoded here; blank means "inherit the
     * shared ai_manager provider", which the router resolves.
     *
     * @return array<int, array{0: string, 1: ?string}>
     */
    private function providerAttempts(): array
    {
        $primaryProvider = (string) (config('services.greplio.marketing.text.provider')
            ?: config('services.greplio.ai_manager.provider', 'deepseek'));
        $primaryModel = config('services.greplio.marketing.text.model');

        $attempts = [[$primaryProvider, is_string($primaryModel) && filled($primaryModel) ? $primaryModel : null]];

        $fallbackProvider = config('services.greplio.marketing.text.fallback_provider');

        if (is_string($fallbackProvider) && filled($fallbackProvider) && $fallbackProvider !== $primaryProvider) {
            $fallbackModel = config('services.greplio.marketing.text.fallback_model');
            $attempts[] = [$fallbackProvider, is_string($fallbackModel) && filled($fallbackModel) ? $fallbackModel : null];
        }

        return $attempts;
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function record(
        string $task,
        ?MarketingPost $post,
        ?BlogPost $blogPost,
        string $provider,
        ?string $model,
        string $status,
        array $metrics,
    ): void {
        try {
            MarketingGenerationRun::query()->create([
                'marketing_post_id' => $post?->getKey(),
                'blog_post_id' => $blogPost?->getKey(),
                'task' => $task,
                'provider' => $provider,
                'model' => $model,
                'status' => $status,
                'input_tokens' => Arr::get($metrics, 'input_tokens'),
                'output_tokens' => Arr::get($metrics, 'output_tokens'),
                'latency_ms' => Arr::get($metrics, 'latency_ms'),
                'failure_reason' => Arr::get($metrics, 'failure_reason'),
                'context' => ['platform_count' => null],
            ]);
        } catch (Throwable $exception) {
            // Evidence logging must never break generation.
            report($exception);
        }
    }
}
