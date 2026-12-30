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
        $parts = $this->prompts->composeParts($prompt, [
            'language' => data_get($profile, 'address.regionCode') === 'RO' ? 'Romanian' : 'American English',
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
            }

            return null;
        }

        $text = trim((string) data_get($result->structured, 'description'));

        return $text !== '' && mb_strlen($text) <= 750 && $this->descriptions->validatePrepared($text) === []
            && ! app(BusinessIntelligenceContext::class)->mentionsAny($text, app(BusinessIntelligenceContext::class)->declinedServices($snapshot->location)) ? $text : null;
    }
}
