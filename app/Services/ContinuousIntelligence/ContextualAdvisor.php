<?php

namespace App\Services\ContinuousIntelligence;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiExecution;
use App\Models\GrowthOpportunity;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\BusinessTwin\BusinessIntelligenceContext;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use App\Services\Prospects\ProspectSettingsService;
use Throwable;

/**
 * Explains and orders opportunities for this business, using the approved knowledge of the AI Brain.
 * Facts, scores and priorities stay with the rules; wording that claims more than them is dropped.
 */
class ContextualAdvisor
{
    public const FEATURE = 'action_planning';

    public const PROMPT = 'weekly_action_advice';

    private const SYSTEM = <<<'TEXT'
        You advise one local business on a short list of opportunities that were already measured and scored.
        Use only the supplied business context, opportunities and approved principles. For each opportunity give
        a rank (1 is what this business should look at first) and one or two plain sentences, in American English,
        saying why it matters for this particular business. Speak to the owner as "you" and about yourself as "I".
        Add no number, service, competitor or fact that is not in that opportunity. Never promise customers,
        rankings, reviews or revenue. You cannot change or publish anything, so never say that you will.
        List the ids of the principles you relied on.
        TEXT;

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $budgets,
        private readonly PromptRegistryService $prompts,
        private readonly ProspectSettingsService $settings,
        private readonly SimulatedExecutionGuard $deployment,
    ) {}

    /**
     * Never throws: without a usable answer the rule order stands. Unchanged input keeps the stored answer.
     *
     * @param  array<string, mixed>  $observation
     * @param  array<int, array<string, mixed>>  $opportunities  scored, most valuable first
     * @param  array<int, array<string, mixed>>  $stored  earlier advice sections, newest first
     * @return array<string, mixed>
     */
    public function advise(array $observation, array $opportunities, array $stored, int $locationId): array
    {
        $none = ['mode' => 'rules', 'notes' => []];
        $feature = AiBrainFeature::query()->where('key', self::FEATURE)->first();
        if (! config('continuous_intelligence.ai_enabled') || $feature === null || $opportunities === [] || ! $this->settings->aiEnabled()
            || ($observation['business']['operating']['eligible'] ?? true) === false) {
            return $none;
        }

        try {
            $prompt = $this->prompt($feature);
            if ($prompt === null) {
                return $none;
            }
            [$principles, $versions] = $this->knowledge();
            $items = array_map(fn (array $o): array => ['key' => $o['opportunity_key'], 'title' => $o['title'], 'priority' => $o['priority'],
                'summary' => $o['summary'], 'why_it_matters' => $o['why_it_matters'], 'next_step' => $o['recommended_improvement'],
                'type' => $o['type'] ?? null, 'owner_involvement' => $o['owner_involvement'] ?? null],
                array_slice($opportunities, 0, config('continuous_intelligence.limits.advice')));
            $input = [
                'business' => ['name' => $observation['business']['name'], 'categories' => $observation['business']['categories'], 'city' => $observation['city']]
                    + array_filter(array_intersect_key((array) ($observation['owner'] ?? []), array_flip(['offered_services', 'declined_services', 'objectives', 'operational_constraints']))),
                'opportunities' => $items,
                'principles' => $principles,
            ];
            $hash = hash('sha256', json_encode([$prompt->getKey(), $versions, $input], JSON_THROW_ON_ERROR));

            foreach ($stored as $earlier) {
                if (($earlier['hash'] ?? null) === $hash) {
                    return $earlier;
                }
            }

            $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt);
            $provider = $task->provider;
            $model = $task->model;
            $parts = $this->prompts->composeParts($prompt, $input);
            $reservation = $this->budgets->reserveOperation($feature, self::PROMPT, $provider, $model, 10000, projectedInputTokens: 5000, operationCap: 0.06);

            try {
                $result = $this->router->run($provider, $model, ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                    ['schema' => self::schema(), 'schema_name' => self::PROMPT, 'max_output_tokens' => $task->tokens(10000), 'reasoning_effort' => $task->effort('low'), 'timeout' => 120]);
                $this->budgets->settleSuccess($reservation, $result);
            } catch (Throwable $exception) {
                $this->budgets->settleFailure($reservation, $exception, recordResearch: false);
                throw $exception;
            }

            $rejected = [];
            $notes = $this->validated((array) (((array) $result->structured)['advice'] ?? []), $items, array_column($principles, 'id'), $rejected, (array) ($observation['owner']['declined_services'] ?? []));
            $execution = AiExecution::query()->create([
                'ai_brain_feature_id' => $feature->getKey(), 'ai_brain_prompt_id' => $prompt->getKey(),
                'ai_knowledge_version_id' => $feature->activeKnowledgeVersion()?->getKey(), 'ai_cost_reservation_id' => $reservation->getKey(),
                'operation' => self::PROMPT, 'provider' => $result->provider, 'model' => $result->model,
                'status' => $notes === [] ? 'invalid' : 'success',
                'input_summary' => ['location_id' => $locationId, 'knowledge_versions' => $versions, 'composed_prompt' => $parts],
                'output_summary' => ['output' => (array) $result->structured, 'rejected' => $rejected],
                'duration_ms' => $result->durationMs, 'input_tokens' => $result->inputTokens, 'output_tokens' => $result->outputTokens,
                'estimated_cost' => $result->estimatedCost, 'cost_basis' => $reservation->cost_basis, 'retention_expires_at' => now()->addDays(30),
            ]);

            return $notes === [] ? $none : [
                'mode' => 'ai', 'hash' => $hash, 'notes' => $notes, 'rejected' => count($rejected), 'prompt_version' => $prompt->version,
                'knowledge_versions' => $versions, 'execution_id' => $execution->getKey(), 'model' => $result->model, 'cost_usd' => $result->estimatedCost,
            ];
        } catch (Throwable $exception) {
            report($exception);

            // Said to the owner; no hash is stored, so the next check asks again.
            return [...$none, 'failed' => true];
        }
    }

    /** Keeps the advice beside each opportunity; the measured fields are not touched. */
    public function apply(array $advice, int $tenantId, int $locationId): void
    {
        foreach (GrowthOpportunity::query()->where('tenant_id', $tenantId)->where('location_id', $locationId)->whereNull('superseded_at')->whereNotNull('evidence->monitor')->get() as $row) {
            $evidence = (array) $row->evidence;
            unset($evidence['advice']);
            if ($note = $advice['notes'][$row->opportunity_key] ?? null) {
                $evidence['advice'] = $note;
            }
            $row->update(['evidence' => $evidence]);
        }
    }

    private function prompt(AiBrainFeature $feature): mixed
    {
        $active = $this->prompts->activeFor($feature, self::PROMPT);
        if ($active !== null || ! $this->deployment->isDevelopmentDeployment()) {
            return $active;
        }

        // On development the latest draft of the current wording runs until a version is approved.
        return $this->register($feature);
    }

    /** The current wording as a draft, so it can be proposed for approval on any deployment. */
    public function register(AiBrainFeature $feature): AiBrainPrompt
    {
        $latest = $feature->prompts()->where('key', self::PROMPT)->where('status', 'draft')->latest('version')->first();

        return $latest?->system_template === self::SYSTEM ? $latest : $this->prompts->createDraft($feature, self::PROMPT, [
            'title' => 'Weekly manager: action advice', 'system_template' => self::SYSTEM,
            'user_template' => "Business:\n{{business}}\n\nOpportunities:\n{{opportunities}}\n\nApproved principles:\n{{principles}}",
            'variables' => ['business', 'opportunities', 'principles'],
            'model_settings' => ['provider' => 'deepseek', 'model' => 'deepseek-flash'],
        ]);
    }

    /** @return array{0: array<int, array{id: string, text: string}>, 1: array<string, int>} */
    private function knowledge(): array
    {
        $principles = [];
        $versions = [];
        foreach (AiBrainFeature::query()->whereIn('key', config('continuous_intelligence.knowledge_modules'))->orderBy('key')->get() as $feature) {
            $version = $feature->activeKnowledgeVersion();
            if ($version === null) {
                continue;
            }
            $versions[$feature->key] = $version->version;
            foreach (array_slice((array) ($version->content['principles'] ?? []), 0, 6) as $i => $principle) {
                $principles[] = ['id' => "{$feature->key}:v{$version->version}:".($i + 1), 'text' => is_string($principle) ? $principle : (string) ($principle['statement'] ?? json_encode($principle))];
            }
        }

        return [$principles, $versions];
    }

    /** @return array<string, array{rank: int, note: string, principles: array<int, string>}> */
    public function validated(array $rows, array $items, array $principleIds, array &$rejected, array $declined = []): array
    {
        $byKey = array_column($items, null, 'key');
        $numbers = function (string $text): array {
            preg_match_all('/\d+/', str_replace(',', '', $text), $m);

            return $m[0];
        };
        $notes = [];
        foreach ($rows as $row) {
            $key = (string) ($row['key'] ?? '');
            $note = trim((string) ($row['note'] ?? ''));
            $source = $byKey[$key] ?? null;
            if ($source === null || $note === '' || mb_strlen($note) > 400
                || app(BusinessIntelligenceContext::class)->mentionsAny($note, $declined)
                || array_diff($numbers($note), $numbers(implode(' ', $source))) !== []
                || preg_match('/guarantee|\bwill (increase|boost|rank|bring|get you|attract|double)\b|#\s?1\b|number one|before I update|profile update|\bI(’ll| will| can) (update|change|publish|add)\b/iu', $note) === 1
                // Asking for approval is only true when the item itself asks for it.
                || (preg_match('/\bapprov/i', $note) === 1 && preg_match('/\bapprov/i', implode(' ', $source)) !== 1
                    && ($source['owner_involvement'] ?? null) !== 'approval')) {
                $rejected[] = ['key' => $key, 'note' => mb_substr($note, 0, 400)];

                continue;
            }
            $notes[$key] = ['rank' => max(1, (int) ($row['rank'] ?? 99)), 'note' => $note,
                'principles' => array_values(array_intersect((array) ($row['principle_ids'] ?? []), $principleIds))];
        }

        return $notes;
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['advice'], 'properties' => ['advice' => ['type' => 'array', 'items' => [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['key', 'rank', 'note', 'principle_ids'],
            'properties' => ['key' => ['type' => 'string'], 'rank' => ['type' => 'integer'], 'note' => ['type' => 'string'], 'principle_ids' => ['type' => 'array', 'items' => ['type' => 'string']]]]]]];
    }
}
