<?php

namespace App\Services\ProfileOptimization;

use App\Models\AiBrainFeature;
use App\Models\ProfileSnapshot;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use Throwable;

/**
 * Drafts a concise, factual Google service description from confirmed business
 * facts. The draft is never published automatically; the owner reviews it as
 * part of the service action.
 */
class ServiceDescriptionDrafter
{
    private const PROMPT = <<<'TXT'
Write one Google Business Profile service description for the supplied service.
Use only the supplied facts. Do not invent prices, guarantees, response times,
certifications, awards, service areas, 24/7 availability or other claims.
Do not stuff keywords, repeat the service name, or use promotional superlatives.
Write naturally in the requested language, at most 300 characters.
TXT;

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
    ) {}

    public function draft(ProfileSnapshot $snapshot, string $serviceName, string $notes = ''): ?string
    {
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->first();

        if ($feature === null || ! config('services.ai_brain.enabled', true)) {
            return null;
        }

        $provider = (string) config('services.ai_brain.generation_provider', 'deepseek');
        $model = config('services.ai_brain.generation_model');
        $reservation = null;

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
                'instructions' => self::PROMPT,
                'prompt' => json_encode([
                    'language' => data_get($snapshot->normalized, 'address.regionCode') === 'RO' ? 'Romanian' : 'American English',
                    'business_name' => data_get($snapshot->normalized, 'business_name'),
                    'category' => data_get($snapshot->normalized, 'primary_category.displayName'),
                    'city' => data_get($snapshot->normalized, 'address.locality'),
                    'service' => $serviceName,
                    'sibling_services' => array_values(array_filter(array_map(
                        fn (mixed $item): ?string => data_get($item, 'freeFormServiceItem.label.displayName'),
                        (array) data_get($snapshot->normalized, 'service_items', []),
                    ))),
                    'owner_notes' => trim($notes) ?: null,
                ], JSON_UNESCAPED_UNICODE),
            ], [
                'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['description'], 'properties' => ['description' => ['type' => 'string']]],
                'schema_name' => 'service_description_draft',
                'max_output_tokens' => 3000,
                'reasoning_effort' => 'low',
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

        return $text !== '' && mb_strlen($text) <= 300 ? $text : null;
    }
}
