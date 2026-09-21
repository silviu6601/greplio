<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GreplioAiTask;
use App\Models\LocalVisibilityIntelligence;
use App\Models\Location;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 31A — shadow Local Visibility Analyst.
 *
 * Deterministic measurement data owns every fact. DeepSeek only explains,
 * prioritises, synthesises and recommends the next step, using the supplied
 * metrics and playbook. It never sees a raw provider payload and it can never
 * emit a position Greplio did not observe.
 *
 * Nothing here runs on a page render: the caller decides when to analyse, and
 * an unchanged fingerprint reuses the stored result instead of paying again.
 */
class LocalVisibilityIntelligenceEngine
{
    public const PROMPT_VERSION = 'local-visibility-intelligence:v1';

    public const STATUS_OK = 'ok';

    public const STATUS_FAILED = 'failed';

    /** Step 31C — deterministic stored-analysis states. */
    public const STATE_CURRENT = 'current';

    public const STATE_STALE = 'stale_context';

    public const STATE_FAILED = 'failed';

    public const STATE_MISSING = 'missing';

    /** Action types tied to real Greplio workflows (no new subsystem). */
    public const ACTION_REFRESH_MEASUREMENTS = 'REFRESH_MEASUREMENTS';

    public const ACTION_PROFILE_HEALTH = 'PROFILE_HEALTH';

    public const ACTION_CONTENT_IDEA = 'CONTENT_IDEA';

    public const ACTION_REVIEW_GROWTH = 'REVIEW_GROWTH';

    public const ACTION_TRACK_SEARCH = 'TRACK_SEARCH';

    public const ACTION_MONITOR = 'MONITOR';

    public const ACTION_NO_ACTION = 'NO_ACTION';

    public const ACTION_TYPES = [
        self::ACTION_REFRESH_MEASUREMENTS,
        self::ACTION_PROFILE_HEALTH,
        self::ACTION_CONTENT_IDEA,
        self::ACTION_REVIEW_GROWTH,
        self::ACTION_TRACK_SEARCH,
        self::ACTION_MONITOR,
        self::ACTION_NO_ACTION,
    ];

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly LocalVisibilityMetricsService $metrics,
        private readonly LocalVisibilityPlaybook $playbook,
    ) {}

    /**
     * @param  array<string, mixed>|null  $metrics
     * @return array{status: string, payload: array<string, mixed>|null, meta: array<string, mixed>, failure_reason: ?string}
     */
    public function analyze(Location $location, ?array $metrics = null, bool $persist = true): array
    {
        $metrics = $metrics ?? $this->metrics->forLocation($location);
        $fingerprint = $this->fingerprint($metrics);
        $meta = [
            'prompt_version' => self::PROMPT_VERSION,
            'context_fingerprint' => $fingerprint,
            'playbook_version' => LocalVisibilityPlaybook::VERSION,
            'playbook_hash' => $this->playbook->hash(),
        ];

        /*
         * Not measured, or too few observations to describe a pattern: Greplio
         * states that honestly and does not pay for an invented analysis.
         */
        if (
            $metrics['data_state'] === LocalVisibilityMetricsService::DATA_NOT_MEASURED
            || (int) $metrics['observations_count'] < LocalVisibilityMetricsService::MIN_OBSERVATIONS_FOR_JUDGEMENT
        ) {
            return [
                'status' => self::STATUS_OK,
                'payload' => $this->insufficientPayload((string) $metrics['data_state']),
                'meta' => $meta + ['skipped_provider_call' => true],
                'failure_reason' => null,
            ];
        }

        try {
            $response = $this->router->run(
                GreplioAiTask::LOCAL_VISIBILITY_INTELLIGENCE,
                [
                    'system' => $this->systemPrompt(),
                    'prompt' => json_encode([
                        'task' => 'Explain this location\'s measured local visibility. Return JSON only.',
                        'measured_metrics' => $metrics,
                        'playbook' => $this->playbook->guidance(),
                        'allowed_action_types' => self::ACTION_TYPES,
                        'limits' => [
                            'what_i_found_max' => 3,
                            'competitors_max' => 3,
                            'recommended_next_step_max' => 1,
                        ],
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                [
                    'structured' => true,
                    'schema_name' => 'local_visibility_intelligence',
                    'schema' => $this->schema(),
                    'max_output_tokens' => $this->maxOutputTokens(),
                ] + $this->reasoningOptions(),
            );

            $payload = $this->normalize(is_array($response->structured) ? $response->structured : [], $metrics);

            if ($payload === null) {
                throw new \RuntimeException('local_visibility_empty_structured_output');
            }

            $meta += [
                'provider' => $response->provider,
                'model' => $response->model,
                'input_tokens' => $response->inputTokens,
                'output_tokens' => $response->outputTokens,
                'latency_ms' => $response->latencyMs,
                'skipped_provider_call' => false,
            ];
        } catch (Throwable $exception) {
            Log::warning('greplio.local_visibility_intelligence.failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            $reason = $exception instanceof GreplioAiException
                ? $exception->errorCategory
                : $exception->getMessage();

            if ($persist) {
                /* The last good analysis survives a provider failure. */
                $this->persistFailure($location, $meta, $reason);
            }

            return ['status' => self::STATUS_FAILED, 'payload' => null, 'meta' => $meta, 'failure_reason' => $reason];
        }

        if ($persist) {
            $this->persist($location, $payload, $meta);
        }

        return ['status' => self::STATUS_OK, 'payload' => $payload, 'meta' => $meta, 'failure_reason' => null];
    }

    /**
     * Fingerprint: the measurement dataset, history, competitor evidence,
     * verified context, playbook and prompt version.
     *
     * @param  array<string, mixed>  $metrics
     */
    public function fingerprint(array $metrics): string
    {
        return hash('sha256', json_encode([
            self::PROMPT_VERSION,
            LocalVisibilityPlaybook::VERSION,
            $this->playbook->hash(),
            /* Step 31B.1 — changing the trusted geography invalidates the analysis. */
            [
                'location_id' => $metrics['location_id'],
                'location' => $metrics['location'],
                'trusted_geography' => $metrics['trusted_geography'] ?? null,
                'location_truth_state' => $metrics['location_truth_state'] ?? null,
            ],
            /*
             * Step 31C — the canonical measurement context. A repaired
             * tracked-search set, an invalidated observation or a different
             * current dataset must invalidate the stored analysis instead of
             * leaving stale market text on screen.
             */
            [
                'search_set' => $metrics['search_set'] ?? null,
                'invalidated_observations' => $metrics['invalidated_observations'] ?? null,
                'measurement_failures' => $metrics['measurement_failures'] ?? null,
            ],
            [
                'data_state' => $metrics['data_state'],
                'last_measured_at' => $metrics['last_measured_at'],
                'observations' => $metrics['observations_count'],
                'found' => $metrics['found_observations'],
                'top3' => $metrics['top_3_observations'],
                'top10' => $metrics['top_10_observations'],
                'near_business' => $metrics['near_business'],
                'broader_area' => $metrics['broader_area'],
                'searches' => $metrics['searches'],
                'trend' => $metrics['trend'],
                'competitors' => $metrics['competitors'],
                'origins' => $metrics['origins_used'],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function storedFor(Location $location): ?LocalVisibilityIntelligence
    {
        return LocalVisibilityIntelligence::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();
    }

    public function storedIsCurrent(Location $location, string $fingerprint): bool
    {
        $stored = $this->storedFor($location);

        return $stored !== null
            && $stored->status === self::STATUS_OK
            && $stored->prompt_version === self::PROMPT_VERSION
            && $stored->context_fingerprint === $fingerprint;
    }

    /**
     * Step 31C — the only payload a customer-facing surface may render.
     *
     * The analysis is usable while the canonical context (trusted geography,
     * tracked-search set, invalidated observations, current dataset, playbook
     * and prompt version) is unchanged. A context change invalidates it: the
     * caller must show deterministic language and queue a fresh analysis
     * instead of displaying last week's market.
     *
     * @param  array<string, mixed>  $metrics
     */
    public function currentPayload(Location $location, array $metrics): ?array
    {
        if (! $this->storedIsCurrent($location, $this->fingerprint($metrics))) {
            return null;
        }

        $payload = $this->storedFor($location)?->payload;

        return is_array($payload) ? $payload : null;
    }

    /**
     * Deterministic intelligence state for one location: current, stale
     * (a stored analysis exists but the context moved), failed or missing.
     *
     * @param  array<string, mixed>  $metrics
     */
    public function storedState(Location $location, array $metrics): string
    {
        $stored = $this->storedFor($location);

        if ($stored === null) {
            return self::STATE_MISSING;
        }

        if ($this->storedIsCurrent($location, $this->fingerprint($metrics))) {
            return self::STATE_CURRENT;
        }

        return $stored->status === self::STATUS_OK ? self::STATE_STALE : self::STATE_FAILED;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $meta
     */
    private function persist(Location $location, array $payload, array $meta): void
    {
        LocalVisibilityIntelligence::query()->updateOrCreate(
            ['tenant_id' => $location->tenant_id, 'location_id' => $location->id],
            [
                'prompt_version' => self::PROMPT_VERSION,
                'context_fingerprint' => (string) $meta['context_fingerprint'],
                'status' => self::STATUS_OK,
                'provider' => $meta['provider'] ?? null,
                'model' => $meta['model'] ?? null,
                'payload' => $payload,
                'raw' => $payload,
                'input_tokens' => $meta['input_tokens'] ?? null,
                'output_tokens' => $meta['output_tokens'] ?? null,
                'latency_ms' => $meta['latency_ms'] ?? null,
                'failure_reason' => null,
                'generated_at' => now(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function persistFailure(Location $location, array $meta, string $reason): void
    {
        $stored = $this->storedFor($location);

        if ($stored === null) {
            LocalVisibilityIntelligence::query()->create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'prompt_version' => self::PROMPT_VERSION,
                'context_fingerprint' => (string) $meta['context_fingerprint'],
                'status' => self::STATUS_FAILED,
                'failure_reason' => $reason,
            ]);

            return;
        }

        /* Keep the last good payload and only record the failure beside it. */
        $stored->forceFill([
            'status' => $stored->payload === null ? self::STATUS_FAILED : self::STATUS_OK,
            'failure_reason' => $reason,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>|null
     */
    private function normalize(array $raw, array $metrics): ?array
    {
        $headline = trim((string) ($raw['headline'] ?? ''));
        $meaning = trim((string) ($raw['what_it_means'] ?? ''));

        if ($headline === '' || $meaning === '') {
            return null;
        }

        $found = [];

        foreach ((array) ($raw['what_i_found'] ?? []) as $item) {
            $text = trim((string) $item);

            if ($text !== '') {
                $found[] = $text;
            }
        }

        $step = is_array($raw['recommended_next_step'] ?? null) ? $raw['recommended_next_step'] : [];
        $actionType = strtoupper(trim((string) ($step['action_type'] ?? self::ACTION_MONITOR)));

        if (! in_array($actionType, self::ACTION_TYPES, true)) {
            $actionType = self::ACTION_MONITOR;
        }

        return [
            'headline' => $headline,
            'what_i_found' => array_slice($found, 0, 3),
            'what_it_means' => $meaning,
            'strongest_area' => $this->nullableString($raw['strongest_area'] ?? null),
            'biggest_opportunity' => $this->nullableString($raw['biggest_opportunity'] ?? null),
            'competitors_to_watch' => array_slice(array_values(array_filter(
                array_map(fn (mixed $item): ?array => $this->normalizeCompetitor($item), (array) ($raw['competitors_to_watch'] ?? [])),
            )), 0, 3),
            'recommended_next_step' => $step === [] ? null : [
                'title' => (string) ($step['title'] ?? ''),
                'why' => (string) ($step['why'] ?? ''),
                'action_type' => $actionType,
                'action_capability' => $this->nullableString($step['action_capability'] ?? null),
                'evidence' => array_values(array_filter(array_map(
                    fn (mixed $item): string => trim((string) $item),
                    (array) ($step['evidence'] ?? []),
                ))),
            ],
            'data_warning' => $this->nullableString($raw['data_warning'] ?? null),
            'deterministic' => [
                'data_state' => $metrics['data_state'],
                'visibility_state' => $this->metrics->visibilityState($metrics),
                'trend' => $this->metrics->trendLabel($metrics['trend']['state'] ?? ''),
                'observations' => $metrics['observations_count'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalizeCompetitor(mixed $item): ?array
    {
        if (! is_array($item)) {
            return null;
        }

        $name = trim((string) ($item['name'] ?? ''));

        return $name === '' ? null : [
            'name' => $name,
            'recurrence' => (int) ($item['recurrence'] ?? 0),
            'best_observed_position' => isset($item['best_observed_position']) ? (int) $item['best_observed_position'] : null,
            'rating' => isset($item['rating']) ? (float) $item['rating'] : null,
            'review_count' => isset($item['review_count']) ? (int) $item['review_count'] : null,
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /**
     * @return array<string, mixed>
     */
    public function insufficientPayload(string $dataState): array
    {
        return [
            'headline' => 'Not enough measured data yet',
            'what_i_found' => [],
            'what_it_means' => $dataState === LocalVisibilityMetricsService::DATA_NOT_MEASURED
                ? 'Greplio has not measured local searches for this location yet.'
                : 'Greplio has measured this location, but there are too few observations to describe a pattern.',
            'strongest_area' => null,
            'biggest_opportunity' => null,
            'competitors_to_watch' => [],
            'recommended_next_step' => [
                'title' => 'Refresh measurements',
                'why' => 'Visibility can only be described once local searches have been measured.',
                'action_type' => self::ACTION_REFRESH_MEASUREMENTS,
                'action_capability' => 'measure',
                'evidence' => ['No usable observations stored yet.'],
            ],
            'data_warning' => 'Not enough measured data yet.',
            'deterministic' => ['data_state' => $dataState, 'visibility_state' => LocalVisibilityMetricsService::VISIBILITY_NOT_ENOUGH_DATA, 'trend' => 'NOT_ENOUGH_HISTORY', 'observations' => 0],
        ];
    }

    public function systemPrompt(): string
    {
        return implode("\n", [
            "You are Greplio's Local Visibility Analyst.",
            'Explain measured local Google visibility to a busy business owner.',
            'Use only the supplied measured search observations, historical changes, competitor recurrence, verified business context and supported Greplio workflows.',
            'Identify what matters most.',
            'Separate measured facts from possible opportunities.',
            'Never invent ranking positions.',
            'Never claim you know why Google ranks a business at a given position unless the supplied evidence genuinely establishes it.',
            'Never promise that an action will improve rankings.',
            'Prefer one practical next step over a long SEO checklist.',
            '',
            'Rules:',
            '- what_i_found: at most 3 short facts, each traceable to the supplied numbers.',
            '- what_it_means: one concise explanation in plain language, no SEO jargon.',
            '- competitors_to_watch: only businesses that recur in the supplied sample, at most 3, and never explain their position as a cause of yours.',
            '- recommended_next_step.action_type must be one of the allowed action types and must be genuinely supported by the evidence.',
            '- If data_state is INSUFFICIENT_DATA, say so honestly, keep what_i_found empty and recommend refreshing measurements.',
            '- Never mention internal terms such as near_premises, market_reference or origin roles. Say "near your business" or "across your area".',
            '',
            'Output: JSON with headline, what_i_found, what_it_means, strongest_area, biggest_opportunity, competitors_to_watch, recommended_next_step and data_warning.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function promptForArtifact(): array
    {
        $provider = (string) config('services.greplio.ai_manager.provider', '');

        return [
            'prompt_version' => self::PROMPT_VERSION,
            'system' => $this->systemPrompt(),
            'output_schema' => $this->schema(),
            'provider_routing' => [
                'note' => 'Provider and model come from services.greplio.ai_manager, never from this engine.',
                'task' => GreplioAiTask::LOCAL_VISIBILITY_INTELLIGENCE,
                'configured_provider' => $provider,
                'configured_model' => config("services.greplio.ai_manager.providers.{$provider}.model"),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'headline',
                'what_i_found',
                'what_it_means',
                'strongest_area',
                'biggest_opportunity',
                'competitors_to_watch',
                'recommended_next_step',
                'data_warning',
            ],
            'properties' => [
                'headline' => ['type' => 'string'],
                'what_i_found' => ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string']],
                'what_it_means' => ['type' => 'string'],
                'strongest_area' => ['type' => ['string', 'null']],
                'biggest_opportunity' => ['type' => ['string', 'null']],
                'competitors_to_watch' => [
                    'type' => 'array',
                    'maxItems' => 3,
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['name', 'recurrence', 'best_observed_position', 'rating', 'review_count'],
                        'properties' => [
                            'name' => ['type' => 'string'],
                            'recurrence' => ['type' => 'integer'],
                            'best_observed_position' => ['type' => ['integer', 'null']],
                            'rating' => ['type' => ['number', 'null']],
                            'review_count' => ['type' => ['integer', 'null']],
                        ],
                    ],
                ],
                'recommended_next_step' => [
                    /* The provider schema accepts only primitive unions, so the step is always an object. */
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'why', 'action_type', 'action_capability', 'evidence'],
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'why' => ['type' => 'string'],
                        'action_type' => ['type' => 'string', 'enum' => self::ACTION_TYPES],
                        'action_capability' => ['type' => ['string', 'null']],
                        'evidence' => ['type' => 'array', 'maxItems' => 3, 'items' => ['type' => 'string']],
                    ],
                ],
                'data_warning' => ['type' => ['string', 'null']],
            ],
        ];
    }

    private function maxOutputTokens(): int
    {
        return (int) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::LOCAL_VISIBILITY_INTELLIGENCE.'.max_output_tokens',
            4000,
        );
    }

    /**
     * @return array<string, string>
     */
    private function reasoningOptions(): array
    {
        $effort = (string) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::LOCAL_VISIBILITY_INTELLIGENCE.'.reasoning_effort',
            '',
        );

        return $effort === '' ? [] : ['reasoning_effort' => $effort];
    }
}
