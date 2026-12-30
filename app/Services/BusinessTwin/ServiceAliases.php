<?php

namespace App\Services\BusinessTwin;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiCostReservation;
use App\Models\AiExecution;
use App\Models\BusinessFact;
use App\Models\Location;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskConfig;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessManager\ServiceIdentity;
use Throwable;

/**
 * Other ways of naming one service: synonyms, plain paraphrases and translations. They are
 * asked for once, when the owner says no, and stored so that matching stays deterministic.
 */
class ServiceAliases
{
    public const TASK = 'service_alias_expansion';

    public const CATEGORY = 'service_alias';

    private const LIMIT = 30;

    public function __construct(
        private readonly PromptRegistryService $prompts,
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
    ) {}

    /**
     * @param  array<int, string>  $names
     * @return array<int, string> the names followed by their stored aliases
     */
    public function terms(Location $location, array $names): array
    {
        if ($names === []) {
            return [];
        }
        $stored = BusinessFact::query()->whereBelongsTo($location)->current()->where('category', self::CATEGORY)
            ->whereIn('key', array_map($this->key(...), $names))->get()
            ->flatMap(fn (BusinessFact $fact): array => (array) ($fact->value['aliases'] ?? []));

        return array_values(array_unique([...$names, ...$stored]));
    }

    /** @return array<int, string>|null null when nothing could be asked */
    public function generate(Location $location, string $service, string $category): ?array
    {
        $feature = AiBrainFeature::query()->where('key', 'service_intelligence')->first();

        if ($feature === null || ! config('services.ai_brain.enabled', true)) {
            return null;
        }
        $prompt = $this->prompts->ensure($feature, self::TASK, self::prompt());
        $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
        if (blank(config("services.ai_brain.providers.{$task->provider}.api_key"))) {
            return null;
        }
        $parts = $this->prompts->composeParts($prompt, ['service' => $service, 'category' => $category]);
        $reservation = $this->budgets->reserveOperation($feature, self::TASK, $task->provider, $task->model, $task->tokens(2000), projectedInputTokens: 500, operationCap: 0.05);

        try {
            $result = $this->router->run($task->provider, $task->model, ['instructions' => $parts['system'], 'prompt' => $parts['user']], [
                'schema' => self::schema(), 'schema_name' => self::TASK, 'max_output_tokens' => $task->tokens(2000),
                'reasoning_effort' => $task->effort('low'), 'timeout' => 60,
            ]);
            $this->budgets->settleSuccess($reservation, $result);
        } catch (Throwable $exception) {
            $this->budgets->settleFailure($reservation, $exception, recordResearch: false);
            $this->record($feature, $prompt, $location, $reservation, $task, null, $exception);

            throw $exception;
        }
        $this->record($feature, $prompt, $location, $reservation, $task, $result);
        $aliases = $this->clean((array) ($result->structured['aliases'] ?? []), $service, $category);
        $key = $this->key($service);
        $current = BusinessFact::query()->whereBelongsTo($location)->where('key', $key);
        $version = (int) (clone $current)->max('version');
        $current->whereNull('superseded_at')->update(['superseded_at' => now()]);
        BusinessFact::query()->create([
            'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'key' => $key, 'version' => $version + 1,
            'category' => self::CATEGORY, 'value' => ['service' => $service, 'aliases' => $aliases, 'prompt_version' => $prompt->version, 'model' => $task->model],
            'source_type' => BusinessFact::AI_HYPOTHESIS, 'observed_at' => now(), 'verification_status' => 'unverified',
        ]);

        return $aliases;
    }

    private function record(AiBrainFeature $feature, AiBrainPrompt $prompt, Location $location, AiCostReservation $reservation, AiTaskConfig $task, ?AiProviderResult $result, ?Throwable $error = null): void
    {
        AiExecution::query()->create([
            'ai_brain_feature_id' => $feature->getKey(), 'ai_brain_prompt_id' => $prompt->getKey(), 'ai_cost_reservation_id' => $reservation->getKey(),
            'operation' => self::TASK, 'provider' => $result?->provider ?? $task->provider, 'model' => $result?->model ?? (string) $task->model,
            'status' => $result === null ? 'failed' : 'success',
            'input_summary' => ['location_id' => $location->getKey(), 'prompt_version' => $prompt->version],
            'duration_ms' => $result?->durationMs, 'input_tokens' => $result?->inputTokens, 'output_tokens' => $result?->outputTokens,
            'estimated_cost' => $result?->estimatedCost, 'cost_basis' => $reservation->cost_basis ?? 'unavailable',
            'error_category' => $error === null ? null : ($error instanceof AiBrainException ? $error->category : 'unknown_error'),
        ]);
    }

    /**
     * An alias that is only part of the service or the business category would hide too much.
     *
     * @param  array<int, mixed>  $aliases
     * @return array<int, string>
     */
    private function clean(array $aliases, string $service, string $category): array
    {
        $context = app(BusinessIntelligenceContext::class);
        $broad = [...explode(' ', $context->folded($service)), ...explode(' ', $context->folded($category))];

        return collect($aliases)->filter(fn (mixed $alias): bool => is_string($alias))
            ->map(fn (string $alias): string => trim($alias))
            ->filter(function (string $alias) use ($context, $broad): bool {
                $words = explode(' ', $context->folded($alias));

                return mb_strlen($alias) >= 4 && mb_strlen($alias) <= 60 && (count($words) > 1 || ! in_array($words[0], $broad, true));
            })
            ->unique()->take(self::LIMIT)->values()->all();
    }

    private function key(string $service): string
    {
        return 'service_aliases:'.mb_substr(ServiceIdentity::canonical($service), 0, 150);
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['aliases'],
            'properties' => ['aliases' => ['type' => 'array', 'items' => ['type' => 'string']]]];
    }

    /** @return array<string, mixed> */
    public static function prompt(): array
    {
        return [
            'title' => 'Other names for a service', 'purpose' => 'Recognise a service the owner declined when it is worded differently.',
            'system_template' => 'You list other ways to name one service of a local business, so that software can recognise it in text. Include synonyms, the wording customers search with, plain paraphrases such as a verb form, and translations into Spanish, Romanian, French, German, Italian and Portuguese. Every entry must mean that same service: never a broader category, a related but different service, a single generic word, or repair when the service is installation. At most 25 short entries.',
            'user_template' => "Business category: {{category}}\nService: {{service}}",
            'variables' => ['category', 'service'],
        ];
    }
}
