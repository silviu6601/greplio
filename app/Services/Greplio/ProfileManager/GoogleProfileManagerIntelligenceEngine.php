<?php

namespace App\Services\Greplio\ProfileManager;

use App\Constants\GoogleProfileManager;
use App\Constants\GreplioAiTask;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Support\Greplio\ProfileManager\GoogleProfileActionRules;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 28A — Google Profile Manager Intelligence (shadow).
 *
 * Deterministic code supplies the verified profile facts; this engine asks the
 * configured model (GreplioAiRouter, DEV: DeepSeek deepseek-v4-pro) what
 * matters most for the customer, then enforces the bounded vocabulary and the
 * honest action capability before persisting a shadow plan.
 *
 * Shadow only: it writes google_profile_manager_analyses rows and never changes
 * the production Profile Health decisions, profile data or Google.
 */
class GoogleProfileManagerIntelligenceEngine
{
    /**
     * v2 (Step 28A.1) — KISS calibration: one top action, at most three next
     * actions, conditional claim-state wording, internal data conflicts kept
     * out of the customer plan and other workflows (reviews) kept separate.
     */
    public const PROMPT_VERSION = 'google-profile-manager:v2';

    public function __construct(
        private readonly GreplioAiRouter $router,
        private readonly GoogleProfileFactsBuilder $facts,
        private readonly GoogleProfilePlaybookService $playbook,
    ) {}

    public function analyze(Location $location, bool $persist = true): GoogleProfileManagerResult
    {
        $playbook = $this->playbook->active();
        $context = $this->facts->build($location, $playbook['hash'] ?? null, self::PROMPT_VERSION);

        $meta = [
            'prompt_version' => self::PROMPT_VERSION,
            'playbook_version' => $playbook['version'] ?? null,
            'playbook_hash' => $playbook['hash'] ?? null,
            'context_fingerprint' => $context['fingerprint'],
        ];

        try {
            $response = $this->router->run(
                GreplioAiTask::GOOGLE_PROFILE_MANAGER,
                [
                    'system' => $this->systemPrompt(),
                    'prompt' => json_encode([
                        'task' => 'Build one prioritized Google Business Profile improvement plan for this location. Return JSON only.',
                        'playbook' => $this->promptPlaybook($playbook),
                        'verified_facts' => $context['facts'],
                        'source_warnings' => $context['warnings'],
                        'vocabulary' => [
                            'profile_state' => GoogleProfileManager::states(),
                            'priority' => GoogleProfileManager::priorities(),
                            'action_capability' => GoogleProfileManager::capabilities(),
                            'known_issue_codes' => array_keys(GoogleProfileActionRules::CODES),
                        ],
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                [
                    'structured' => true,
                    'schema_name' => 'google_profile_manager',
                    'schema' => $this->schema(),
                    'max_output_tokens' => $this->maxOutputTokens(),
                ] + $this->reasoningOptions(),
            );

            $parsed = $response->structured;

            if (! is_array($parsed)) {
                throw new \RuntimeException('google_profile_manager_empty_structured_output');
            }

            $result = GoogleProfileManagerResult::fromStructured($parsed, $meta + [
                'provider' => $response->provider,
                'model' => $response->model,
                'input_tokens' => $response->inputTokens,
                'output_tokens' => $response->outputTokens,
                'latency_ms' => $response->latencyMs,
            ], $context['facts'] + ['warnings' => $context['warnings']]);
        } catch (Throwable $exception) {
            Log::warning('greplio.google_profile_manager.failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            /*
             * The router category (for example insufficient_balance or
             * empty_response) is the safe, useful reason for the human review.
             */
            $reason = $exception instanceof GreplioAiException
                ? $exception->errorCategory
                : $exception->getMessage();

            $result = GoogleProfileManagerResult::failed($reason, $meta + [
                'provider' => null,
                'model' => null,
            ]);
        }

        if (! $persist) {
            return $result;
        }

        $this->persist($location, $result, $context, $parsed ?? null);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>|null  $rawResponse
     */
    public function persist(Location $location, GoogleProfileManagerResult $result, array $context, ?array $rawResponse = null): GoogleProfileManagerAnalysis
    {
        $meta = $result->meta;

        /*
         * A transient provider failure must never destroy an existing valid
         * plan: the shadow store keeps the last good intelligence and the
         * failure stays visible in the run summary and logs.
         */
        $existing = GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('prompt_version', self::PROMPT_VERSION)
            ->first();

        if (! $result->contractValid && $existing !== null && $existing->contract_valid) {
            Log::warning('greplio.google_profile_manager.kept_last_good_plan', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'failure_reason' => $result->failureReason,
            ]);

            return $existing;
        }

        return GoogleProfileManagerAnalysis::query()->updateOrCreate(
            [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'prompt_version' => self::PROMPT_VERSION,
            ],
            [
                'playbook_version' => $meta['playbook_version'] ?? null,
                'playbook_hash' => $meta['playbook_hash'] ?? null,
                'context_fingerprint' => $context['fingerprint'] ?? null,
                'provider' => $meta['provider'] ?? null,
                'model' => $meta['model'] ?? null,
                'profile_state' => $result->state(),
                'top_action' => $result->topAction,
                'other_actions' => $result->otherActions,
                'deferred_actions' => $result->deferredActions,
                'context_signals' => $result->contextSignals,
                'what_is_good' => $result->whatIsGood,
                'warnings' => $this->mergeWarnings((array) ($context['warnings'] ?? []), $result->warnings),
                'facts' => $context['facts'] ?? null,
                'capability_audit' => $result->capabilityAudit,
                'raw_response' => $rawResponse,
                'contract_valid' => $result->contractValid,
                'capability_corrected' => ((int) ($result->capabilityAudit['corrected'] ?? 0)) > 0,
                'failure_reason' => $result->failureReason,
                'input_tokens' => $meta['input_tokens'] ?? null,
                'output_tokens' => $meta['output_tokens'] ?? null,
                'latency_ms' => isset($meta['latency_ms']) ? (int) round((float) $meta['latency_ms']) : null,
                'analyzed_at' => now(),
            ],
        );
    }

    /**
     * The model often echoes a supplied warning; the manager must not read the
     * same caveat twice.
     *
     * @param  array<int, array<string, mixed>>  $supplied
     * @param  array<int, array<string, mixed>>  $generated
     * @return array<int, array<string, mixed>>
     */
    private function mergeWarnings(array $supplied, array $generated): array
    {
        $merged = [];
        $seen = [];
        $suppliedCodes = [];

        foreach ($supplied as $warning) {
            if (is_array($warning) && ($warning['code'] ?? null) !== null) {
                $suppliedCodes[(string) $warning['code']] = true;
            }
        }

        foreach ($supplied as $warning) {
            if (is_array($warning)) {
                $merged[] = $warning;
            }
        }

        foreach ($generated as $warning) {
            if (! is_array($warning)) {
                continue;
            }

            /*
             * The supplied provenance warning is authoritative: the model's
             * re-worded echo of the same code adds no information.
             */
            if (isset($suppliedCodes[(string) ($warning['code'] ?? '')])) {
                continue;
            }

            $key = mb_strtolower((string) ($warning['code'] ?? '').'|'.(string) ($warning['message'] ?? ''));

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $merged[] = $warning;
        }

        return $merged;
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            "You are Greplio's Google Business Profile Manager.",
            'Help a busy business owner keep their Google Business Profile accurate, complete, useful to customers and well maintained.',
            'Use only the supplied verified profile facts and the supplied current Google profile guidance.',
            'Prioritize the improvements that matter most for customers and profile quality.',
            'Be practical and concise.',
            'Do not promise rankings.',
            'Do not invent missing information.',
            'Do not recommend keyword stuffing or unsupported SEO tricks.',
            'When possible, prefer an action Greplio can actually perform. Otherwise clearly tell the customer what they need to change in Google.',
            '',
            'Prioritization rules:',
            '- Return ONE plan for the whole location, not one equal-weight row per missing field.',
            '- Exactly one top_action and at most 3 other_actions. Choose the smallest set that materially improves the profile and stop there.',
            '- Never invent an action just because a field could theoretically be better. If the profile is fine, say so with an empty other_actions list.',
            '- Generally put incorrect or missing essential customer information first, then profile enrichment, then freshness or optional enhancements.',
            '- Let the business type decide what matters: a restaurant, dentist, hotel, law firm and service-area business do not need identical advice.',
            '- Only recommend features the supplied facts show Google supports for this business.',
            '- A mostly complete profile can be UP_TO_DATE with no FIX_FIRST action.',
            '- Titles and actions must be plain customer language: never use internal taxonomy words like "address-only", "unhelpful", "field", "attribute" or "SEO".',
            '',
            'Honesty rules:',
            '- fact_basis must reference the supplied verified facts only. Never invent a fact, a field value or a business detail.',
            '- action_capability must be honest: GREPLIO_CAN_DO only when Greplio actually performs that action (currently only Google Post publishing through the connected Business Profile workflow); OPEN_GOOGLE when the customer edits the profile in Google; NEEDS_CUSTOMER_INFO when Greplio first needs information from the business.',
            '- Google Posts: only use GREPLIO_CAN_DO when verified_facts.capabilities.can_publish_google_post is true; otherwise the honest state is OPEN_GOOGLE.',
            '- Never claim Greplio can edit hours, phone, categories, photos, the logo or the description.',
            '- Claim/verification: the supplied claimed_evidence is a third-party snapshot with medium trust. Never state that the profile is unclaimed or not verified as a fact; use conditional wording such as "If you do not already manage this profile, claim and verify it."',
            '- Reviews and replies belong to the Reviews workflow, never to this plan: do not create a review-reply action. The supplied context signal exists so you can acknowledge it in warnings only.',
            '- When a supplied warning has customer_action_safe: false, it is an internal Greplio data question: never turn it into a "fix Google" action. Surface it as a warning and leave it out of the plan.',
            '',
            'Grounded wording (no SEO mythology):',
            '- Say things like "Google recommends keeping business information complete and accurate.", "This can help customers understand when and how to visit.", "Your primary category helps Google understand what the business does.", "Recent updates can help customers see current information."',
            '- Never say that posting weekly improves ranking, that adding photos will move the business higher, or that completing something guarantees more visibility.',
            '- Describe local-visibility relevance carefully, and leave it null when it is not genuinely supported.',
            '',
            'Output: profile_state, exactly one top_action, at most 3 ordered other_actions, 0-3 what_is_good strengths, and any warnings.',
        ]);
    }

    /**
     * The exact prompt contract, exposed for the forensic artifact so the
     * human review sees what the model was actually asked.
     *
     * @return array<string, mixed>
     */
    public function promptForArtifact(): array
    {
        $provider = (string) config('services.greplio.ai_manager.provider', '');

        return [
            'prompt_version' => self::PROMPT_VERSION,
            'system' => $this->systemPrompt(),
            'rules' => (array) ($this->playbook->active()['prompt_rules'] ?? []),
            'output_schema' => $this->schema(),
            'provider_routing' => [
                'note' => 'Provider and model come from services.greplio.ai_manager configuration, never from this engine.',
                'task' => GreplioAiTask::GOOGLE_PROFILE_MANAGER,
                'configured_provider' => $provider,
                'configured_model' => config("services.greplio.ai_manager.providers.{$provider}.model"),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $playbook
     * @return array<string, mixed>
     */
    private function promptPlaybook(array $playbook): array
    {
        return [
            'version' => $playbook['version'] ?? null,
            'source_status' => $playbook['source_status'] ?? null,
            'sections' => array_map(fn (array $section): array => [
                'code' => $section['code'] ?? null,
                'title' => $section['title'] ?? null,
                'why_it_matters' => $section['why_it_matters'] ?? null,
                'guidance' => $section['guidance'] ?? [],
                'default_capability' => $section['default_capability'] ?? null,
            ], (array) ($playbook['sections'] ?? [])),
            'rules' => $playbook['prompt_rules'] ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $action = [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'issue_code',
                'title',
                'why_it_matters',
                'recommended_action',
                'action_type',
                'priority',
                'fact_basis',
                'customer_impact',
                'local_visibility_relevance',
                'action_capability',
            ],
            'properties' => [
                'issue_code' => ['type' => 'string'],
                'title' => ['type' => 'string'],
                'why_it_matters' => ['type' => 'string'],
                'recommended_action' => ['type' => 'string'],
                'action_type' => ['type' => 'string'],
                'priority' => [
                    'type' => 'string',
                    'enum' => GoogleProfileManager::priorities(),
                ],
                'fact_basis' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => 5,
                ],
                'customer_impact' => ['type' => 'string'],
                'local_visibility_relevance' => ['type' => ['string', 'null']],
                'action_capability' => [
                    'type' => 'string',
                    'enum' => GoogleProfileManager::capabilities(),
                ],
            ],
        ];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['profile_state', 'top_action', 'other_actions', 'what_is_good', 'warnings'],
            'properties' => [
                'profile_state' => [
                    'type' => 'string',
                    'enum' => GoogleProfileManager::states(),
                ],
                'top_action' => $action,
                'other_actions' => [
                    'type' => 'array',
                    'items' => $action,
                    'maxItems' => GoogleProfileManagerResult::MAX_OTHER_ACTIONS,
                ],
                'what_is_good' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => 3,
                ],
                'warnings' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['code', 'message'],
                        'properties' => [
                            'code' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function maxOutputTokens(): int
    {
        return (int) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::GOOGLE_PROFILE_MANAGER.'.max_output_tokens',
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
            GreplioAiTask::GOOGLE_PROFILE_MANAGER.'.reasoning_effort',
            '',
        );

        return $effort === '' ? [] : ['reasoning_effort' => $effort];
    }
}
