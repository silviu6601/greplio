<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Throwable;

/**
 * Interprets deterministic geographic ranking evidence. Measurements remain
 * code-owned; the AI can only add a plain-language summary and propose
 * investigations that a later package can act on.
 */
class RankingInterpretationService
{
    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $budgets,
        private readonly LocalVisibilityService $visibility,
    ) {}

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     * @return array<string, mixed>
     */
    public function interpret(array $business, array $searchVisibility, array $searchDemand): array
    {
        $feature = AiBrainFeature::query()->where('key', 'local_ranking')->first();
        $prompt = $feature?->prompts()
            ->where('key', 'ranking_interpretation')
            ->where('status', 'active')
            ->where('is_active', true)
            ->latest('version')
            ->first();

        if ($feature === null || $prompt === null || ! config('services.ai_brain.enabled', true)) {
            return $this->fallback($business, $searchVisibility, $searchDemand);
        }

        $probe = new ProspectReport([
            'business_name' => $business['business_name'] ?? '',
            'category' => $business['category'] ?? null,
            'business_snapshot' => $business,
            'search_visibility' => $searchVisibility,
            'search_demand' => $searchDemand,
            'service_inventory' => $business['service_inventory'] ?? null,
        ]);
        $perKeyword = $this->visibility->perKeywordRankings($searchVisibility);
        $offering = $this->visibility->offeringRanking($probe);
        $patterns = $this->visibility->geographicPatterns($searchVisibility);
        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($business['business_name'] ?? ''),
            'scan_profile' => json_encode($this->visibility->scanProfile($business), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'per_keyword' => json_encode($perKeyword, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'offering_visibility' => json_encode($offering, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'geographic_patterns' => json_encode($patterns, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $provider = (string) data_get($prompt->model_settings, 'provider', config('services.ai_brain.generation_provider', 'deepseek'));
        $model = data_get($prompt->model_settings, 'model', config('services.ai_brain.generation_model'));
        $maxOutputTokens = (int) config('services.ai_brain.generation_max_output_tokens', 2000);

        try {
            $reservation = $this->budgets->reserveOperation(
                $feature,
                'ranking_interpretation',
                $provider,
                is_string($model) ? $model : null,
                $maxOutputTokens,
                projectedInputTokens: 8000,
                operationCap: (float) config('services.prospect_intelligence.ranking_ai_cost_limit_usd', 0.05),
            );
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                [
                    'schema' => ProspectIntelligenceSchemas::rankingInterpretation(),
                    'schema_name' => 'ranking_interpretation',
                    'max_output_tokens' => $maxOutputTokens,
                    'thinking' => 'disabled',
                    'timeout' => 90,
                ],
            );
            $this->budgets->settleSuccess($reservation, $result);

            return [
                'mode' => 'adaptive',
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'provider' => $result->provider,
                'model' => $result->model,
                ...(array) ($result->structured ?? []),
            ];
        } catch (Throwable $exception) {
            if (isset($reservation)) {
                $this->budgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            return [
                ...$this->fallback($business, $searchVisibility, $searchDemand),
                'mode' => 'fallback',
                'reason' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<string, mixed>  $searchDemand
     * @return array<string, mixed>
     */
    private function fallback(array $business, array $searchVisibility, array $searchDemand): array
    {
        $probe = new ProspectReport([
            'business_name' => $business['business_name'] ?? '',
            'category' => $business['category'] ?? null,
            'business_snapshot' => $business,
            'search_visibility' => $searchVisibility,
            'search_demand' => $searchDemand,
            'service_inventory' => $business['service_inventory'] ?? null,
        ]);
        $narrative = $this->deterministicNarrative(
            $business,
            $searchVisibility,
            $this->visibility->perKeywordRankings($searchVisibility),
            $this->visibility->offeringRanking($probe),
            $this->visibility->geographicPatterns($searchVisibility),
        );

        return [...$narrative, 'mode' => 'deterministic'];
    }

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $searchVisibility
     * @param  array<int, array<string, mixed>>  $perKeyword
     * @param  array<string, mixed>  $offeringVisibility
     * @param  array<int, array<string, mixed>>  $patterns
     * @return array<string, mixed>
     */
    private function deterministicNarrative(
        array $business,
        array $searchVisibility,
        array $perKeyword,
        array $offeringVisibility,
        array $patterns,
    ): array {
        $base = app(ProspectReportPresentation::class)->rankingNarrative($perKeyword, $offeringVisibility);
        $measured = collect($perKeyword)->filter(fn (array $row): bool => ($row['valid_points'] ?? 0) > 0)->values();
        $direction = collect($patterns)->firstWhere('pattern', 'stronger_with_distance');

        if ($direction !== null) {
            $base['summary'] = trim((string) $base['summary']).' Visibility for “'.$direction['keyword'].'” was stronger in the outer half of the sampled area, so the immediate trade area may not be where this business is being found.'
                .' This is a directional observation, not a ranking change.';
        } elseif ($measured->isNotEmpty()) {
            $base['summary'] = trim((string) $base['summary']).' Sampled points are a snapshot only and cannot show whether visibility changed over time.';
        }

        $base['patterns'] = $patterns;
        $base['mode'] = 'deterministic';

        return $base;
    }
}
