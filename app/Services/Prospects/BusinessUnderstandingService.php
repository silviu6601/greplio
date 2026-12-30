<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one business-understanding contract shared by the public Growth Audit,
 * the connected free audit and the paid Business AI Manager.
 *
 * Code owns every fact; the model only reads supplied evidence and interprets
 * it under the strict epistemic statuses of the contract. The deterministic
 * fallback is always available and never invents an offering, customer or
 * market.
 */
class BusinessUnderstandingService
{
    public function __construct(
        private readonly PromptRegistryService $prompts,
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $aiBudgets,
        private readonly ProspectBudgetService $prospectBudgets,
        private readonly ProspectSettingsService $settings,
    ) {}

    /**
     * Produce the shared understanding. For public reports the operation also
     * consumes the report budget; connected and paid paths use only the AI
     * brain budget, matching the ProfileAnalysisEngine convention.
     *
     * @param  array<string, mixed>  $listing
     * @param  array<string, mixed>  $coverage
     * @param  array<string, mixed>  $enrichment
     * @return array<string, mixed>
     */
    public function analyze(
        ?ProspectReport $report,
        string $mode,
        array $listing,
        array $websiteEvidence,
        array $coverage,
        array $enrichment = [],
        bool $internalValidation = false,
        ?array $fallback = null,
    ): array {
        $fallback ??= $this->deterministic($listing, $mode);

        if (! $this->settings->aiEnabled()) {
            return $fallback;
        }

        $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->first();
        $prompt = $feature ? $this->prompts->activeFor($feature, 'business_understanding') : null;

        if (! $feature instanceof AiBrainFeature || $prompt === null) {
            return $fallback;
        }

        $parts = $this->prompts->composeParts($prompt, [
            'business_name' => (string) ($listing['business_name'] ?? 'this business'),
            'public_observation' => $listing,
            'website_evidence' => $websiteEvidence,
            'comprehensive_audit' => $coverage,
            'review_themes' => $enrichment['review_themes'] ?? [],
            'customer_search_terms' => $enrichment['customer_search_terms'] ?? [],
            'competitor_comparison' => $enrichment['competitor_comparison'] ?? [],
            'visibility' => $enrichment['visibility'] ?? [],
            'approved_knowledge' => $feature->activeKnowledgeVersion()?->content ?? [],
        ]);
        $task = app(AiTaskResolver::class)->resolveOrNull($prompt->key, $prompt);
        if ($task === null) {
            return $fallback;
        }
        $provider = $task->provider;
        $model = $task->model;
        $operation = $mode === 'connected' ? 'connected_business_understanding' : 'prospect_business_understanding';
        $reference = 'report-business-understanding:'.($report?->uuid ?? 'no-report');
        $operationCap = (float) config('services.prospect_intelligence.ai_cost_limit_usd', 0.02);

        if ($mode === 'public') {
            try {
                $this->prospectBudgets->reserve($operationCap, $reference, 'ai', $internalValidation);
            } catch (Throwable) {
                return $fallback;
            }
        }

        $reservation = null;

        try {
            $reservation = $this->aiBudgets->reserve(
                $feature,
                $operation,
                $provider,
                is_string($model) ? $model : null,
                6000,
                projectedInputTokens: 12000,
                operationCap: $operationCap,
            );
        } catch (Throwable) {
            if ($mode === 'public') {
                $this->prospectBudgets->settle($reference, 0, $report);
            }

            return $fallback;
        }

        try {
            $result = $this->runWithRetry(
                $feature,
                $operation,
                $provider,
                is_string($model) ? $model : null,
                6000,
                $reservation,
                $operationCap,
                fn (int $tokens): AiProviderResult => $this->router->run(
                    $provider,
                    is_string($model) ? $model : null,
                    ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                    [
                        'schema' => ProspectIntelligenceSchemas::businessUnderstanding(),
                        'schema_name' => 'prospect_business_understanding',
                        'max_output_tokens' => $task->tokens($tokens),
                        'reasoning_effort' => $task->effort('low'),
                        'timeout' => 120,
                    ],
                ),
            );

            if ($mode === 'public') {
                $this->prospectBudgets->settle($reference, $result->estimatedCost, $report);
            }

            $output = $this->normalize((array) $result->structured);
            $valid = $this->validated($output);
            $execution = AiExecution::query()->create([
                'ai_brain_feature_id' => $feature->getKey(),
                'ai_brain_prompt_id' => $prompt->getKey(),
                'ai_knowledge_version_id' => $feature->activeKnowledgeVersion()?->getKey(),
                'ai_cost_reservation_id' => $reservation->getKey(),
                'operation' => $operation,
                'provider' => $result->provider,
                'model' => $result->model,
                'status' => $valid ? 'success' : 'invalid',
                'input_summary' => ['report_business' => (string) ($listing['business_name'] ?? '')],
                'output_summary' => $valid ? $output : ['fallback' => true, 'candidate' => $output],
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_cost' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
                'retention_expires_at' => now()->addDay(),
            ]);

            if (! $valid) {
                return $fallback;
            }

            return [
                'mode' => 'completed_with_ai',
                'prompt_id' => $prompt->getKey(),
                'prompt_version' => $prompt->version,
                'execution_id' => $execution->getKey(),
                'provider' => $result->provider,
                'model' => $result->model,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_ai_cost_usd' => $result->estimatedCost,
                'dimensions' => $output,
            ];
        } catch (Throwable $exception) {
            if ($mode === 'public') {
                $this->prospectBudgets->settle($reference, null, $report);
            }

            Log::warning('Prospect business understanding AI failed.', [
                'report_uuid' => $report?->uuid,
                'mode' => $mode,
                'error' => mb_substr($exception->getMessage(), 0, 300),
            ]);

            return $fallback;
        }
    }

    /**
     * The deterministic reading, used when AI is disabled, unavailable or
     * returns an invalid contract. It shares the exact same dimensions.
     *
     * @param  array<string, mixed>  $listing
     * @return array<string, mixed>
     */
    public function deterministic(array $listing, string $mode = 'public', array $gaps = [], ?string $summary = null): array
    {
        $services = collect((array) ($listing['services'] ?? []))
            ->map(fn (mixed $service): string => trim((string) (is_array($service) ? ($service['name'] ?? '') : $service)))
            ->filter()
            ->values()
            ->all();

        return [
            'mode' => $mode === 'connected' ? 'deterministic_connected' : 'deterministic_fallback',
            'prompt_id' => null,
            'prompt_version' => null,
            'execution_id' => null,
            'provider' => null,
            'model' => null,
            'input_tokens' => null,
            'output_tokens' => null,
            'estimated_ai_cost_usd' => null,
            'dimensions' => [
                'business_identity' => [
                    'value' => $listing['business_name'] ?? null,
                    'status' => filled($listing['business_name'] ?? null) ? 'confirmed_fact' : 'unknown',
                    'note' => $mode === 'connected' ? 'Supplied by the authorized Google Business Profile.' : 'Selected by the customer or benchmark input.',
                ],
                'services_products' => [
                    'value' => $services,
                    'status' => $services === [] ? 'unknown' : 'observed_evidence',
                    'note' => $services === [] ? 'No structured services were supplied.' : 'Derived from the supplied structured services.',
                ],
                'category' => [
                    'value' => $listing['category'] ?? null,
                    'status' => filled($listing['category'] ?? null) ? 'observed_evidence' : 'unknown',
                    'note' => $mode === 'connected' ? 'Authorized primary category.' : 'Public listing category.',
                ],
                'target_customers' => ['value' => null, 'status' => 'unknown', 'note' => 'Not derived deterministically.'],
                'business_model' => ['value' => null, 'status' => 'unknown', 'note' => 'Not derived deterministically.'],
                'how_customers_choose' => ['value' => null, 'status' => 'unknown', 'note' => 'Not derived deterministically.'],
                'customer_information_needs' => ['value' => null, 'status' => 'unknown', 'note' => 'Not derived deterministically.'],
                'geographic_market' => [
                    'value' => $listing['address'] ?? null,
                    'status' => filled($listing['address'] ?? null) ? 'observed_evidence' : 'unknown',
                    'note' => $mode === 'connected' ? 'Authorized profile address.' : 'Public listing address.',
                ],
                'language_country' => [
                    'value' => $listing['language_country'] ?? null,
                    'status' => filled($listing['language_country'] ?? null) ? 'observed_evidence' : 'unknown',
                    'note' => $mode === 'connected' ? 'Authorized profile country and language.' : 'Not derived deterministically.',
                ],
                'differentiators' => ['value' => null, 'status' => 'unknown', 'note' => 'Not derived deterministically.'],
                'gaps' => $gaps,
                'summary' => $summary ?? (filled($listing['description'] ?? null)
                    ? (string) $listing['description']
                    : 'No structured summary available deterministically.'),
            ],
        ];
    }

    /**
     * What the AI understanding actually depended on, for immutable
     * versioning. Provider evidence such as timestamps is excluded.
     *
     * @param  array<string, mixed>  $listing
     * @param  array<string, mixed>  $enrichment
     * @return array<int, mixed>
     */
    public function input(array $listing, array $websiteEvidence, array $enrichment): array
    {
        return [
            Arr::except($listing, ['observed_at']),
            $websiteEvidence,
            $this->canonicalEnrichment($enrichment),
        ];
    }

    /**
     * A bounded, deterministic enrichment bundle built only from evidence the
     * pipeline already computed. No provider call happens here.
     *
     * @param  array<string, mixed>  $business
     * @return array<string, mixed>
     */
    public function enrichment(
        array $business,
        ?array $comparison = null,
        ?array $visibility = null,
        ?array $searchDemand = null,
    ): array {
        return [
            'review_themes' => $this->reviewThemes($business),
            'customer_search_terms' => $this->customerSearchTerms($searchDemand),
            'competitor_comparison' => $this->competitorComparison($comparison),
            'visibility' => $this->visibility($visibility),
        ];
    }

    /**
     * @param  array<string, mixed>  $output
     */
    public function validated(array $output): bool
    {
        foreach (['business_identity', 'services_products', 'category', 'target_customers', 'business_model', 'how_customers_choose', 'customer_information_needs', 'geographic_market', 'language_country', 'differentiators', 'gaps', 'summary'] as $key) {
            if (! array_key_exists($key, $output)) {
                return false;
            }
        }

        $allowed = ['confirmed_fact', 'observed_evidence', 'hypothesis', 'unknown'];

        foreach (['business_identity', 'services_products', 'category', 'target_customers', 'business_model', 'how_customers_choose', 'customer_information_needs', 'geographic_market', 'language_country', 'differentiators'] as $key) {
            $status = data_get($output, "{$key}.status");

            if (! is_string($status) || ! in_array($status, $allowed, true)) {
                return false;
            }
        }

        return is_array(data_get($output, 'gaps', []));
    }

    /**
     * Keep the model's wording but enforce the evidence statuses the contract
     * promises. Customer-decision readings are inferences by definition, and
     * topic-derived offerings are candidates until the business confirms them.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function normalize(array $output): array
    {
        foreach (['how_customers_choose', 'customer_information_needs'] as $key) {
            $value = data_get($output, "{$key}.value");
            $hasValue = is_string($value)
                ? trim($value) !== ''
                : (is_array($value) && $value !== []);

            data_set($output, "{$key}.status", $hasValue ? 'hypothesis' : 'unknown');

            if (! $hasValue) {
                data_set($output, "{$key}.value", null);
            }
        }

        $services = data_get($output, 'services_products.value');

        if ($services === []) {
            data_set($output, 'services_products.status', 'unknown');
            data_set($output, 'services_products.value', null);
        } elseif (is_array($services) && data_get($output, 'services_products.status') === 'observed_evidence') {
            $topicItems = array_filter($services, fn (mixed $service): bool => is_string($service)
                && preg_match('/review topic|place topic|topic mention/i', $service) === 1);

            if ($topicItems !== []) {
                data_set($output, 'services_products.status', 'hypothesis');
                $note = trim((string) data_get($output, 'services_products.note', ''));
                data_set(
                    $output,
                    'services_products.note',
                    trim(($note !== '' ? $note.' ' : '').'Place/review-topic candidates are popularity signals, not confirmed offerings.'),
                );
            }
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $reservation
     */
    private function runWithRetry(
        AiBrainFeature $feature,
        string $operation,
        string $provider,
        ?string $model,
        int $tokens,
        mixed &$reservation,
        float $operationCap,
        callable $run,
    ): AiProviderResult {
        try {
            $result = $run($tokens);
            $this->aiBudgets->settleSuccess($reservation, $result);

            return $result;
        } catch (AiBrainException $exception) {
            if (! in_array($exception->category, ['empty_response', 'invalid_response'], true)) {
                throw $exception;
            }

            $this->aiBudgets->settleFailure($reservation, $exception);
            $retryTokens = (int) round($tokens * 1.7);
            $reservation = $this->aiBudgets->reserve(
                $feature,
                $operation,
                $provider,
                $model,
                $retryTokens,
                projectedInputTokens: 12000,
                operationCap: $operationCap,
            );
            $result = $run($retryTokens);
            $this->aiBudgets->settleSuccess($reservation, $result);

            return $result;
        }
    }

    /**
     * @param  array<string, mixed>  $business
     * @return array<int, array<string, mixed>>
     */
    private function reviewThemes(array $business): array
    {
        return collect((array) data_get($business, 'reviews_activity.themes.themes', []))
            ->map(fn (array $theme): array => [
                'theme' => $theme['theme'] ?? null,
                'sentiment' => $theme['sentiment'] ?? null,
                'latest_date' => $theme['latest_date'] ?? null,
                'quote' => $theme['excerpt_english'] ?? $theme['excerpt'] ?? null,
                'note' => $theme['note'] ?? null,
            ])
            ->filter(function (array $theme): bool {
                if (blank($theme['latest_date'] ?? null)) {
                    return true;
                }

                try {
                    return Carbon::parse($theme['latest_date'])->diffInMonths(now(), true) <= 24;
                } catch (Throwable) {
                    return true;
                }
            })
            ->take(8)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $searchDemand
     * @return array<string, mixed>
     */
    private function customerSearchTerms(?array $searchDemand): array
    {
        $acquisition = collect((array) data_get($searchDemand, 'acquisition_keywords', []))
            ->pluck('keyword')
            ->filter(fn (mixed $keyword): bool => is_string($keyword) && $keyword !== '')
            ->unique()
            ->take(8)
            ->values()
            ->all();
        $candidates = collect((array) data_get($searchDemand, 'candidate_services', []))
            ->map(fn (mixed $candidate): ?string => is_array($candidate)
                ? (string) ($candidate['keyword'] ?? $candidate['name'] ?? '')
                : (string) $candidate)
            ->filter(fn (string $candidate): bool => $candidate !== '')
            ->unique()
            ->take(8)
            ->values()
            ->all();

        return [
            'searches_customers_use' => $acquisition,
            'offering_candidates' => array_map(
                fn (string $candidate): array => ['candidate' => $candidate, 'requires_confirmation' => true],
                $candidates,
            ),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $comparison
     * @return array<string, mixed>
     */
    private function competitorComparison(?array $comparison): array
    {
        $business = (array) data_get($comparison, 'business', []);
        $competitors = collect((array) data_get($comparison, 'competitors', []))
            ->map(fn (array $competitor): array => Arr::only($competitor, ['name', 'category', 'rating', 'review_count', 'selection_reason']))
            ->take(6)
            ->values()
            ->all();

        return [
            'business' => Arr::only($business, ['rating', 'review_count', 'description_present', 'hours_present']),
            'competitors' => $competitors,
            'scope' => data_get($comparison, 'scope'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $visibility
     * @return array<string, mixed>
     */
    private function visibility(?array $visibility): array
    {
        $measured = app(LocalVisibilityService::class)->currentMeasurement($visibility ?? [])['measured'] ?? [];

        return [
            'measured' => $measured,
            'scope' => data_get($visibility, 'scope'),
        ];
    }

    /**
     * @param  array<string, mixed>  $enrichment
     * @return array<string, mixed>
     */
    private function canonicalEnrichment(array $enrichment): array
    {
        return array_map(fn (mixed $value): mixed => $value, $enrichment);
    }
}
