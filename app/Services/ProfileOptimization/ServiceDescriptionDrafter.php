<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiBrainFeature;
use App\Models\ProfileSnapshot;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use Throwable;

/**
 * Drafts a concise, factual Google service description from confirmed business
 * facts. The draft is never published automatically; the owner reviews it as
 * part of the service action.
 */
class ServiceDescriptionDrafter
{
    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
        private readonly PromptRegistryService $prompts,
    ) {}

    public function draft(ProfileSnapshot $snapshot, string $serviceName, string $notes = ''): ?string
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->first();

        $prompt = $feature !== null ? $this->prompts->activeFor($feature, 'service_description_draft') : null;

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return null;
        }

        $intelligence = app(BusinessIntelligenceContext::class);
        $declined = $intelligence->declinedServices($snapshot->location);

        // A service the owner said they do not offer is never described for marketing.
        if ($intelligence->without([$serviceName], $declined) === []) {
            return null;
        }
        $task = app(AiTaskResolver::class)->resolveOrNull($prompt->key, $prompt);
        if ($task === null) {
            return null;
        }
        $provider = $task->provider;
        $model = $task->model;
        $reservation = null;
        $parts = $this->prompts->composeParts($prompt, [
            'language' => data_get($snapshot->normalized, 'address.regionCode') === 'RO' ? 'Romanian' : 'American English',
            'business_name' => (string) data_get($snapshot->normalized, 'business_name', ''),
            'category' => (string) data_get($snapshot->normalized, 'primary_category.displayName', ''),
            'city' => (string) data_get($snapshot->normalized, 'address.locality', ''),
            'service' => $serviceName,
            'sibling_services' => implode(', ', $intelligence->without(array_values(array_filter(array_map(
                fn (mixed $item): ?string => data_get($item, 'freeFormServiceItem.label.displayName'),
                (array) data_get($snapshot->normalized, 'service_items', []),
            ))), $declined)),
            'owner_notes' => trim($notes) ?: 'None',
        ]);

        try {
            $reservation = $this->budgets->reserveOperation(
                $feature,
                'service_description_draft',
                $provider,
                is_string($model) ? $model : null,
                3000,
                projectedInputTokens: 1200,
                operationCap: 0.02,
            );
            $result = $this->router->run($provider, is_string($model) ? $model : null, [
                'instructions' => $parts['system'],
                'prompt' => $parts['user'],
            ], [
                'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['description'], 'properties' => ['description' => ['type' => 'string']]],
                'schema_name' => 'service_description_draft',
                'max_output_tokens' => $task->tokens(3000),
                'reasoning_effort' => $task->effort('low'),
                'timeout' => 60,
            ]);
            $this->budgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->budgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            return null;
        }

        $text = trim((string) data_get($result->structured, 'description'));

        return $text !== '' && mb_strlen($text) <= 300 && ! $intelligence->mentionsAny($text, $declined) ? $text : null;
    }
}
