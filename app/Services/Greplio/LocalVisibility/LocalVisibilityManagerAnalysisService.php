<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GreplioAiTask;
use App\Constants\SocialPlatform;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\GoogleContentManagerPreparationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 4B.2 — bounded AI visibility explanation + recommendation.
 *
 * This service consumes the deterministic
 * LocalVisibilityManagerDecisionService decision, builds a compact evidence
 * packet (the ONLY source of truth for the AI), fingerprints it, reuses the
 * latest accepted analysis when the fingerprint is unchanged, otherwise
 * requests ONE manager_reasoning call through GreplioAiRouter (never a
 * provider directly), validates the output deterministically, rechecks the
 * decision immediately before persistence, and stores normalized text +
 * usage metadata. Page render never calls AI; it reads stored accepted
 * analysis and falls back to the deterministic Step 4B.1 language.
 */
class LocalVisibilityManagerAnalysisService
{
    public const PROMPT_VERSION = 'local-visibility-manager-v1';

    public const STATUS_PREPARED = 'prepared';

    public const STATUS_REUSED = 'reused_current_analysis';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_FAILED = 'failed';

    public const STATUS_STALE = 'stale_decision';

    public const STATUS_DRY_RUN = 'dry_run';

    public function __construct(
        private readonly LocalVisibilityManagerDecisionService $decisionService,
        private readonly GreplioAiRouter $router,
        private readonly LocalVisibilityManagerAnalysisValidator $validator,
        private readonly LocationSocialDestinationResolver $destinationResolver,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function prepare(Tenant $tenant, Location $location, bool $dryRun = false): array
    {
        $decision = $this->decisionService->decisionFor($location);

        if ($decision['state'] === LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA
            || $decision['priority_query'] === null) {
            return [
                'status' => self::STATUS_BLOCKED,
                'reason' => 'insufficient_data',
                'ai_calls' => 0,
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
            ];
        }

        $evidence = $this->evidencePacket($location, $decision);
        $fingerprint = $this->fingerprint($evidence);
        $current = $this->latestAccepted((int) $tenant->id, (int) $location->id);

        if ($current !== null && $current['decision_fingerprint'] === $fingerprint) {
            return [
                'status' => self::STATUS_REUSED,
                'ai_calls' => 0,
                'new_analyses' => 0,
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'decision_fingerprint' => $fingerprint,
                'analysis' => $current,
            ];
        }

        if ($dryRun) {
            return $this->dryRun($location, $decision, $evidence, $fingerprint);
        }

        try {
            $result = $this->router->run(
                GreplioAiTask::MANAGER_REASONING,
                [
                    'system' => $this->systemPrompt($this->languageFor($location)),
                    'messages' => [[
                        'role' => 'user',
                        'content' => json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'local_visibility_manager_analysis',
                    'schema' => $this->responseSchema(),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.manager_reasoning.max_output_tokens', 1600),
                ],
            );
        } catch (GreplioAiException $exception) {
            $failure = 'provider_'.$exception->errorCategory;
            $this->persistFailure($tenant, $location, $fingerprint, $failure);

            return $this->failed($tenant, $location, $failure);
        } catch (Throwable $exception) {
            $this->persistFailure($tenant, $location, $fingerprint, 'unknown');

            return $this->failed($tenant, $location, 'unknown');
        }

        $structured = is_array($result->structured) ? $result->structured : $this->decodeContent($result->content);
        $validation = $this->validator->validate($evidence, $structured);

        if (! $validation['ok']) {
            $failure = 'validation_'.implode(',', $validation['errors']);
            Log::warning('greplio.local_visibility.analysis_validation_failed', [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'errors' => $validation['errors'],
                'structured_output' => array_map(
                    fn (mixed $value): string => mb_strimwidth((string) $value, 0, 500, '…'),
                    $validation['output'],
                ),
            ]);
            $this->persistFailure($tenant, $location, $fingerprint, $failure, $result);

            return $this->failed($tenant, $location, $failure);
        }

        $freshDecision = $this->decisionService->decisionFor($location);
        $freshFingerprint = $this->fingerprint($this->evidencePacket($location, $freshDecision));
        if ($freshFingerprint !== $fingerprint) {
            return [
                'status' => self::STATUS_STALE,
                'ai_calls' => 1,
                'new_analyses' => 0,
                'location_id' => (int) $location->id,
                'location_name' => (string) $location->name,
                'decision_fingerprint' => $fingerprint,
            ];
        }

        $analysis = $this->persistAccepted($tenant, $location, $fingerprint, $validation['output'], $result);

        return [
            'status' => self::STATUS_PREPARED,
            'ai_calls' => 1,
            'new_analyses' => 1,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'decision_fingerprint' => $fingerprint,
            'analysis' => $analysis,
            'usage' => $this->usage($result),
        ];
    }

    /**
     * Compact immutable evidence packet: the only facts the AI may use.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function evidencePacket(Location $location, array $decision): array
    {
        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'priority_query' => $decision['priority_query'],
            'query_provenance' => $decision['evidence_packet']['query_provenance'] ?? null,
            'priority_reason_code' => $decision['priority_reason_code'],
            'near_position' => $decision['near_position'],
            'market_position' => $decision['market_position'],
            'position_gap' => $decision['position_gap'],
            'market_trend' => $decision['market_trend'],
            'previous_market_position' => $decision['previous_market_position'],
            'observation_freshness' => $decision['observation_freshness'],
            'strong_comparison_queries' => $decision['strong_comparison_queries'] ?? [],
            'our_public_metrics' => [
                'our_rating' => $decision['evidence_packet']['our_rating'] ?? null,
                'our_review_count' => $decision['evidence_packet']['our_review_count'] ?? null,
            ],
            'relevant_competitors' => $decision['relevant_competitors'],
            'controllable_differences' => $this->compactDifferences($decision['controllable_differences']),
            'recommendation_type' => $decision['recommendation_type'],
            'can_greplio_prepare_action' => $decision['can_greplio_prepare_action'],
            'future_action_type' => $decision['future_action_type'],
            'cross_manager_facts' => $this->crossManagerFacts($location),
        ];
    }

    /**
     * @param  array<string, mixed>  $evidence
     */
    public function fingerprint(array $evidence): string
    {
        return hash('sha256', json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).self::PROMPT_VERSION);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestAccepted(int $tenantId, int $locationId): ?array
    {
        $row = LocalVisibilityManagerAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $locationId)
            ->where('status', LocalVisibilityManagerAnalysis::STATUS_ACCEPTED)
            ->latest('generated_at')
            ->first();

        return $row?->toArray();
    }

    /**
     * Attach the current accepted AI analysis to each decision when the
     * fingerprint still matches; otherwise the caller falls back to the
     * deterministic Step 4B.1 text.
     *
     * @param  Collection<int, array<string, mixed>>  $decisions
     * @return Collection<int, array<string, mixed>>
     */
    public function attachToDecisions(Collection $decisions): Collection
    {
        return $decisions->map(function (array $decision): array {
            if ($decision['priority_query'] === null) {
                $decision['ai'] = null;

                return $decision;
            }

            $location = Location::query()->find((int) $decision['location_id']);
            if ($location === null) {
                $decision['ai'] = null;

                return $decision;
            }

            $fingerprint = $this->fingerprint($this->evidencePacket($location, $decision));
            $accepted = $this->latestAccepted((int) $location->tenant_id, (int) $location->id);

            if ($accepted !== null && $accepted['decision_fingerprint'] === $fingerprint) {
                $decision['ai'] = [
                    'summary' => $accepted['summary'],
                    'why_it_matters' => $accepted['why_it_matters'],
                    'recommendation' => $accepted['recommendation'],
                    'greplio_next_step' => $accepted['greplio_next_step'],
                    'caveat' => $accepted['caveat'],
                    'provider' => $accepted['provider'],
                    'model' => $accepted['model'],
                    'generated_at' => $accepted['generated_at'],
                ];
            } else {
                $decision['ai'] = null;
            }

            /** @var array<string, mixed> */
            return $decision;
        });
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    private function dryRun(Location $location, array $decision, array $evidence, string $fingerprint): array
    {
        return [
            'status' => self::STATUS_DRY_RUN,
            'ai_calls' => 0,
            'expected_ai_calls' => 1,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'decision_fingerprint' => $fingerprint,
            'priority_query' => $decision['priority_query'],
            'priority_reason' => $decision['priority_reason_code'],
            'near_position' => $decision['near_position'],
            'market_position' => $decision['market_position'],
            'position_gap' => $decision['position_gap'],
            'market_trend' => $decision['market_trend'],
            'competitors' => array_column($decision['relevant_competitors'], 'business_name'),
            'controllable_differences' => array_column($decision['controllable_differences'], 'type'),
            'recommendation_type' => $decision['recommendation_type'],
            'can_greplio_prepare_action' => $decision['can_greplio_prepare_action'],
            'cross_manager_facts' => $evidence['cross_manager_facts'],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $differences
     * @return array<int, array<string, mixed>>
     */
    private function compactDifferences(array $differences): array
    {
        $compact = [];

        foreach ($differences as $difference) {
            $row = ['type' => $difference['type'] ?? null];

            foreach (['competitor', 'our_business', 'competitor_value', 'difference', 'significant', 'days_since_latest_post', 'missing_fields'] as $key) {
                if (array_key_exists($key, $difference)) {
                    $row[$key] = $difference[$key];
                }
            }

            $compact[] = $row;
        }

        return $compact;
    }

    /**
     * @return array<string, mixed>
     */
    private function crossManagerFacts(Location $location): array
    {
        $preparedPost = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', ['draft', 'ready'])
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->exists();

        try {
            $this->destinationResolver->resolvePrimaryDestination($location, SocialPlatform::GOOGLE_BUSINESS);
            $googleConnected = true;
        } catch (Throwable) {
            $googleConnected = false;
        }

        return [
            'content_manager_prepared_post' => $preparedPost,
            'google_connection_verified' => $googleConnected,
        ];
    }

    private function languageFor(Location $location): string
    {
        return (string) config('services.greplio.local_visibility.language_name', 'English');
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            // Strict provider schemas require every property to be required.
            'required' => ['summary', 'why_it_matters', 'recommendation', 'greplio_next_step', 'caveat'],
            'properties' => [
                'summary' => ['type' => 'string'],
                'why_it_matters' => ['type' => 'string'],
                'recommendation' => ['type' => 'string'],
                'greplio_next_step' => ['type' => 'string'],
                'caveat' => ['type' => 'string'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeContent(string $content): array
    {
        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function usage(GreplioAiResult $result): array
    {
        return [
            'provider' => $result->provider,
            'model' => $result->model,
            'protocol' => $result->protocol,
            'task' => $result->task,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'visible_output_tokens' => $result->outputTokens !== null && $result->reasoningTokens !== null
                ? max(0, $result->outputTokens - $result->reasoningTokens)
                : null,
            'latency_ms' => $result->latencyMs,
            'request_id' => $result->requestId,
        ];
    }

    private function systemPrompt(string $language): string
    {
        return implode("\n", [
            'You explain one deterministic local-visibility decision for a business in plain, concise,',
            'business-friendly language. Return ONLY a JSON object matching the schema with the fields',
            'summary, why_it_matters, recommendation, greplio_next_step, caveat.',
            '',
            'Rules:',
            '- Ground EVERY statement strictly in the supplied evidence packet. Never invent',
            '  measurements, positions, ratings, review counts, competitors, services, causes, or',
            '  recommendations.',
            '- The priority query, reason, positions, competitors, recommendation type, and future',
            '  action type are decided by Greplio deterministic manager. Do NOT change, second-guess,',
            '  or expand them.',
            '- Do NOT claim to know Google ranking algorithm and do NOT claim any cause for a',
            '  position (no "because", "outranks you because", "caused your").',
            '- Do NOT promise or guarantee ranking improvement (no "will move you", "more reviews',
            '  will").',
            '- Do NOT recommend keyword stuffing, category changes, paid ads, link building,',
            '  citations, or website redesigns unless the evidence recommendation_type says so.',
            '- Do NOT say "get N reviews" or imply review volume is the gap when the evidence shows',
            '  our business already has more reviews than the listed competitors; instead state that',
            '  review quantity does not appear to be the obvious gap in this sample when that is true.',
            '- When the reason is strong_near_weak_market, preserve BOTH truths: strong',
            '  near/specific performance AND weaker broader-market performance. Never collapse to',
            '  "your visibility is bad" or "you dominate local search".',
            '- If content_manager_prepared_post is true, do NOT recommend preparing another post;',
            '  say Greplio already has content prepared and the next step is review (and reconnecting',
            '  Google when google_connection_verified is false). If it is false, Greplio may prepare',
            '  relevant content in a later step - do not generate it now.',
            '- Keep each field short: summary 1-2 sentences, why_it_matters 1-2 sentences,',
            '  recommendation 1-2 sentences, greplio_next_step 1 sentence, caveat one short optional',
            '  sentence.',
            '- Write in '.$language.'.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function persistAccepted(
        Tenant $tenant,
        Location $location,
        string $fingerprint,
        array $output,
        GreplioAiResult $result,
    ): array {
        $row = LocalVisibilityManagerAnalysis::create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'decision_fingerprint' => $fingerprint,
            'prompt_version' => self::PROMPT_VERSION,
            'status' => LocalVisibilityManagerAnalysis::STATUS_ACCEPTED,
            'summary' => $output['summary'],
            'why_it_matters' => $output['why_it_matters'],
            'recommendation' => $output['recommendation'],
            'greplio_next_step' => $output['greplio_next_step'],
            'caveat' => $output['caveat'] ?? null,
            'provider' => $result->provider,
            'model' => $result->model,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'latency_ms' => $result->latencyMs !== null ? (int) round($result->latencyMs) : null,
            'request_id' => $result->requestId,
            'generated_at' => now(),
            'metadata' => [
                'task' => $result->task,
                'protocol' => $result->protocol,
                'finish_reason' => $result->finishReason,
            ],
        ]);

        Log::info('greplio.local_visibility.analysis_prepared', [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'analysis_id' => (int) $row->id,
            'task' => $result->task,
            'provider' => $result->provider,
            'model' => $result->model,
            'protocol' => $result->protocol,
            'latency_ms' => (int) round($result->latencyMs ?? 0),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'request_id' => $result->requestId,
        ]);

        return $row->toArray();
    }

    private function persistFailure(
        Tenant $tenant,
        Location $location,
        string $fingerprint,
        string $failureCode,
        ?GreplioAiResult $result = null,
    ): void {
        try {
            LocalVisibilityManagerAnalysis::create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'decision_fingerprint' => $fingerprint,
                'prompt_version' => self::PROMPT_VERSION,
                'status' => LocalVisibilityManagerAnalysis::STATUS_FAILED,
                'provider' => $result?->provider,
                'model' => $result?->model,
                'input_tokens' => $result?->inputTokens,
                'output_tokens' => $result?->outputTokens,
                'reasoning_tokens' => $result?->reasoningTokens,
                'latency_ms' => $result?->latencyMs !== null ? (int) round($result->latencyMs) : null,
                'request_id' => $result?->requestId,
                'generated_at' => now(),
                'failure_code' => $failureCode,
                'metadata' => ['prompt_version' => self::PROMPT_VERSION],
            ]);
        } catch (Throwable $persistException) {
            Log::warning('greplio.local_visibility.analysis_failure_persist_failed', [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'failure_code' => $failureCode,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(Tenant $tenant, Location $location, string $failureCode): array
    {
        return [
            'status' => self::STATUS_FAILED,
            'failure_code' => $failureCode,
            'ai_calls' => 1,
            'new_analyses' => 0,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'deterministic_manager_intact' => true,
        ];
    }
}
