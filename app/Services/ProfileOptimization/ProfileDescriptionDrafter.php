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
 * Drafts a business description from the facts on the connected profile only.
 * The draft goes into the owner's text box; nothing is proposed or published
 * until they read it.
 */
class ProfileDescriptionDrafter
{
    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
        private readonly PromptRegistryService $prompts,
        private readonly DescriptionPreparationService $descriptions,
        private readonly BusinessMarketResolver $market,
    ) {}

    /**
     * Whether there is enough to say without padding or guessing.
     */
    public function hasEnoughFacts(ProfileSnapshot $snapshot, string $notes): bool
    {
        $profile = (array) $snapshot->normalized;

        return mb_strlen(trim($notes)) >= 30
            || filled($profile['service_items'] ?? null)
            || filled($profile['secondary_categories'] ?? null);
    }

    public function draft(ProfileSnapshot $snapshot, string $notes = ''): ?string
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->first();

        $prompt = $feature !== null ? $this->prompts->activeFor($feature, 'business_description_draft') : null;

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return null;
        }

        $profile = (array) $snapshot->normalized;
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
            'name' => (string) ($profile['business_name'] ?? ''),
            'category' => (string) data_get($profile, 'primary_category.displayName', ''),
            'additional_categories' => implode(', ', array_column((array) ($profile['secondary_categories'] ?? []), 'displayName')),
            'city' => (string) data_get($profile, 'address.locality', ''),
            'services' => implode(', ', app(BusinessIntelligenceContext::class)->without(
                array_values(array_filter(array_map(fn (mixed $item): ?string => data_get($item, 'freeFormServiceItem.label.displayName'), (array) ($profile['service_items'] ?? [])))),
                app(BusinessIntelligenceContext::class)->declinedServices($snapshot->location),
            )),
            'current_description' => (string) ($profile['description'] ?? ''),
            'owner_notes' => trim($notes) ?: 'None',
        ]);
        $inputSummary = [
            'language' => $this->languageName((string) $market['language']),
            'category' => (string) data_get($profile, 'primary_category.displayName', ''),
            'additional_categories' => implode(', ', array_column((array) ($profile['secondary_categories'] ?? []), 'displayName')),
            'city' => (string) data_get($profile, 'address.locality', ''),
            'services' => implode(', ', app(BusinessIntelligenceContext::class)->without(
                array_values(array_filter(array_map(fn (mixed $item): ?string => data_get($item, 'freeFormServiceItem.label.displayName'), (array) ($profile['service_items'] ?? [])))),
                app(BusinessIntelligenceContext::class)->declinedServices($snapshot->location),
            )),
        ];

        try {
            $reservation = $this->budgets->reserveOperation($feature, 'profile_description_draft', $provider, is_string($model) ? $model : null, 4000, projectedInputTokens: 1500, operationCap: 0.02);
            $result = $this->router->run($provider, is_string($model) ? $model : null, [
                'instructions' => $parts['system'],
                'prompt' => $parts['user'],
            ], [
                'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['description'], 'properties' => ['description' => ['type' => 'string']]],
                'schema_name' => 'profile_description_draft', 'max_output_tokens' => $task->tokens(4000), 'reasoning_effort' => $task->effort('low'), 'timeout' => 60,
            ]);
            $this->budgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->budgets->settleFailure($reservation, $exception, recordResearch: false);
                $this->record($feature, $prompt, $reservation, null, $exception, $inputSummary);
            }

            return null;
        }

        $text = trim((string) data_get($result->structured, 'description'));
        $this->record($feature, $prompt, $reservation, $result, null, $inputSummary);

        return $text !== '' && mb_strlen($text) <= 750 && $this->descriptions->validatePrepared($text) === []
            && ! app(BusinessIntelligenceContext::class)->mentionsAny($text, app(BusinessIntelligenceContext::class)->declinedServices($snapshot->location)) ? $text : null;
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

    private function record(AiBrainFeature $feature, AiBrainPrompt $prompt, AiCostReservation $reservation, mixed $result, ?Throwable $error, array $inputSummary): void
    {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'ai_brain_prompt_id' => $prompt->getKey(),
            'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => 'profile_description_draft',
            'provider' => $result?->provider ?? $reservation->provider,
            'model' => $result?->model ?? (string) $reservation->model,
            'status' => $result === null ? 'failed' : 'success',
            'input_summary' => ['prompt_version' => $prompt->version, ...$inputSummary],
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
