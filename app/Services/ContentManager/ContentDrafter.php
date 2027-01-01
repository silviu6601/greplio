<?php

namespace App\Services\ContentManager;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Throwable;

class ContentDrafter
{
    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
        private readonly PromptRegistryService $prompts,
    ) {}

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $evidence
     * @param  array<int, string>  $history
     * @return array<string, mixed>
     */
    public function draftPost(array $business, array $evidence, array $history = []): array
    {
        $feature = AiBrainFeature::query()->where('key', 'content')->first();
        $prompt = $feature !== null ? $this->prompts->activeFor($feature, 'gbp_post_draft') : null;

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            throw new AiBrainException('prompt_missing', 'Content drafting is not configured.');
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'category' => (string) ($business['category'] ?? ''),
            'city' => (string) ($business['city'] ?? ''),
            'services' => (string) ($business['services'] ?? ''),
            'language' => (string) ($business['language'] ?? 'American English'),
            'topic' => (string) ($evidence['topic'] ?? ''),
            'purpose' => (string) ($evidence['purpose'] ?? ''),
            'audience' => (string) ($evidence['audience'] ?? 'local customers'),
            'related_service' => (string) ($evidence['related_service'] ?? ''),
            'keyword_cluster' => json_encode((array) ($evidence['keyword_cluster'] ?? []), JSON_UNESCAPED_UNICODE),
            'demand_evidence' => (string) ($evidence['demand_evidence'] ?? ''),
            'allowed_claims' => implode(', ', (array) ($business['allowed_claims'] ?? [])),
            'recent_content' => implode("\n\n", $history),
        ]);
        if ((array) ($business['verified_facts'] ?? []) !== []) {
            $parts['user'] .= "\n\nVerified business facts (use only when relevant):\n"
                .implode("\n", (array) $business['verified_facts']);
        }
        $parts['user'] .= "\n\nEvidence limits:\n"
            .'Do not infer dine-in, takeaway, delivery, table service, daily-changing specials, meal combinations, meat options, professional roles, treatment frequency, prices, promotions, guarantees or unsupported contact channels unless those facts are explicitly supplied above. Never expose an internal confirmation process or use confirmed/unconfirmed wording. Do not tell customers to visit, come in or be on site unless on-site service is explicitly supplied above.';
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
        $provider = $task->provider;
        $model = $task->model;
        $reservation = $this->budgets->reserveOperation(
            $feature,
            'gbp_post_draft',
            $provider,
            is_string($model) ? $model : null,
            2500,
            projectedInputTokens: 2200,
            operationCap: 0.03,
        );

        try {
            $result = $this->router->run($provider, is_string($model) ? $model : null, [
                'instructions' => $parts['system'],
                'prompt' => $parts['user'],
            ], [
                'schema' => $this->postSchema(),
                'schema_name' => 'gbp_post_draft',
                'max_output_tokens' => $task->tokens(2500),
                'reasoning_effort' => $task->effort('low'),
                'timeout' => 90,
            ]);
            $this->budgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception, recordResearch: false);

            throw $exception;
        }

        return [
            'draft' => (array) ($result->structured ?? []),
            'provider' => $result->provider,
            'model' => $result->model,
            'prompt_version' => $prompt->version,
            'effective_prompt' => implode("\n\n", $parts),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'cost_usd' => $result->estimatedCost,
            'duration_ms' => $result->durationMs,
            'provider_request_id' => $result->requestId,
            'business_evidence' => [
                'topic' => (string) ($evidence['topic'] ?? ''),
                'related_service' => (string) ($evidence['related_service'] ?? ''),
                'keyword_cluster' => (array) ($evidence['keyword_cluster'] ?? []),
                'demand_evidence' => (string) ($evidence['demand_evidence'] ?? ''),
                'verified_facts' => (array) ($business['verified_facts'] ?? []),
                'confirmed_products' => (array) ($business['confirmed_products'] ?? []),
                'contact_channels' => (array) ($business['contact_channels'] ?? []),
                'market' => (array) ($business['market'] ?? []),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    public function draftWebsiteArticle(array $business, array $evidence): array
    {
        $feature = AiBrainFeature::query()->where('key', 'content')->first();
        $prompt = $feature !== null ? $this->prompts->activeFor($feature, 'website_article_draft') : null;

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            throw new AiBrainException('prompt_missing', 'Website article drafting is not configured.');
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'category' => (string) ($business['category'] ?? ''),
            'city' => (string) ($business['city'] ?? ''),
            'services' => (string) ($business['services'] ?? ''),
            'language' => (string) ($business['language'] ?? 'American English'),
            'topic' => (string) ($evidence['topic'] ?? ''),
            'purpose' => (string) ($evidence['purpose'] ?? ''),
            'related_service' => (string) ($evidence['related_service'] ?? ''),
            'audience' => (string) ($evidence['audience'] ?? 'local customers'),
        ]);
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
        $provider = $task->provider;
        $model = $task->model;
        $reservation = $this->budgets->reserveOperation(
            $feature,
            'website_article_draft',
            $provider,
            is_string($model) ? $model : null,
            5000,
            projectedInputTokens: 1800,
            operationCap: 0.08,
        );

        try {
            $result = $this->router->run($provider, is_string($model) ? $model : null, [
                'instructions' => $parts['system'],
                'prompt' => $parts['user'],
            ], [
                'schema' => $this->articleSchema(),
                'schema_name' => 'website_article_draft',
                'max_output_tokens' => $task->tokens(5000),
                'reasoning_effort' => $task->effort('low'),
                'timeout' => 120,
            ]);
            $this->budgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception, recordResearch: false);

            throw $exception;
        }

        return [
            'draft' => (array) ($result->structured ?? []),
            'model' => $result->model,
            'prompt_version' => $prompt->version,
            'effective_prompt' => implode("\n\n", $parts),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'cost_usd' => $result->estimatedCost,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function postSchema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['headline', 'body', 'call_to_action'],
            'properties' => [
                'headline' => $string,
                'body' => $string,
                'call_to_action' => $string,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function articleSchema(): array
    {
        $string = ['type' => 'string'];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['title', 'summary', 'outline', 'article'],
            'properties' => [
                'title' => $string,
                'summary' => $string,
                'outline' => ['type' => 'array', 'items' => $string],
                'article' => $string,
            ],
        ];
    }
}
