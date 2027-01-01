<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiCostReservation;
use App\Models\AiExecution;
use App\Models\ProfileSnapshot;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\BusinessTwin\BusinessMarketResolver;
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
        private readonly BusinessMarketResolver $market,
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
        $market = $this->market->resolve($snapshot->location);
        $parts = $this->prompts->composeParts($prompt, [
            'language' => $this->languageName((string) $market['language']),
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
                $this->record($feature, $prompt, $reservation, null, $exception);
            }

            return null;
        }

        $text = trim((string) data_get($result->structured, 'description'));
        $this->record($feature, $prompt, $reservation, $result);

        return $text !== '' && mb_strlen($text) <= 300 && ! $intelligence->mentionsAny($text, $declined) ? $text : null;
    }

    private function languageName(string $code): string
    {
        return match ($code) {
            'ro' => 'Romanian',
            'de' => 'German',
            'es' => 'Spanish',
            'fr' => 'French',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'nl' => 'Dutch',
            'pl' => 'Polish',
            default => 'American English',
        };
    }

    private function record(AiBrainFeature $feature, AiBrainPrompt $prompt, AiCostReservation $reservation, mixed $result, ?Throwable $error = null): void
    {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => 'service_description_draft',
            'provider' => $result?->provider ?? $reservation->provider,
            'model' => $result?->model ?? (string) $reservation->model,
            'status' => $result === null ? 'failed' : 'success',
            'input_summary' => ['prompt_version' => $prompt->version],
            'output_summary' => $result === null ? null : ['description' => (string) data_get($result->structured, 'description')],
            'duration_ms' => $result?->durationMs,
            'input_tokens' => $result?->inputTokens,
            'output_tokens' => $result?->outputTokens,
            'estimated_cost' => $result?->estimatedCost,
            'cost_basis' => $reservation->cost_basis ?? 'unavailable',
            'error_category' => $error === null ? null : 'unknown_error',
        ]);
    }
}
