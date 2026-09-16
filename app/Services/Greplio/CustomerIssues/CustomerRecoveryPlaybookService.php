<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\GreplioAiTask;
use App\Models\CustomerRecoveryPlaybook;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 26A — Customer Recovery & Review Policy Playbook.
 *
 * A small, versioned body of trusted guidance. Raw research content never
 * reaches a production prompt: a periodic refresh digests trusted sources,
 * extracts concise guidance, and the runtime engine receives only the
 * structured, current version stored here (or the bundled baseline when no
 * refresh has run yet).
 */
class CustomerRecoveryPlaybookService
{
    public const BASELINE_VERSION = 'bundled-customer-recovery:v1';

    public function __construct(
        private readonly CustomerRecoveryResearchService $research,
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * @return array{version: string, refreshed_at: string|null, guidance: array<string, mixed>, sources: array<int, array<string, mixed>>, research_provider: string|null, is_baseline: bool}
     */
    public function current(): array
    {
        $playbook = CustomerRecoveryPlaybook::query()
            ->where('status', CustomerRecoveryPlaybook::STATUS_ACTIVE)
            ->orderByDesc('refreshed_at')
            ->orderByDesc('id')
            ->first();

        if ($playbook === null) {
            return [
                'version' => self::BASELINE_VERSION,
                'refreshed_at' => null,
                'guidance' => $this->baselineGuidance(),
                'sources' => [],
                'research_provider' => null,
                'is_baseline' => true,
            ];
        }

        return [
            'version' => $playbook->version,
            'refreshed_at' => $this->timestamp($playbook->refreshed_at),
            'guidance' => array_merge($this->baselineGuidance(), $playbook->guidance ?? []),
            'sources' => $playbook->sources ?? [],
            'research_provider' => $playbook->research_provider,
            'is_baseline' => false,
        ];
    }

    private function timestamp(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(\DATE_ATOM) : null;
    }

    /**
     * Refresh the playbook from trusted research.
     *
     * @return array<string, mixed>
     */
    public function refresh(bool $dryRun = false): array
    {
        $collected = $this->research->collect();
        $digest = $this->digest($collected['sources']);
        $current = $this->current();

        if (! $dryRun && $current['is_baseline'] === false) {
            $activeDigest = CustomerRecoveryPlaybook::query()
                ->where('status', CustomerRecoveryPlaybook::STATUS_ACTIVE)
                ->orderByDesc('id')
                ->value('source_digest');

            if (is_string($activeDigest) && hash_equals($activeDigest, $digest)) {
                return [
                    'status' => 'unchanged',
                    'version' => $current['version'],
                    'sources' => count($collected['sources']),
                    'gaps' => $collected['gaps'],
                    'ai_calls' => 0,
                ];
            }
        }

        [$guidance, $extraction] = $this->extractGuidance($collected);

        $version = 'crp-'.now()->format('Ymd').'-'.substr(hash('sha256', $digest.json_encode($guidance)), 0, 8);

        if ($dryRun) {
            return [
                'status' => 'dry_run',
                'version' => $version,
                'sources' => count($collected['sources']),
                'gaps' => $collected['gaps'],
                'providers' => $collected['providers'],
                'guidance' => $guidance,
                'ai_calls' => $extraction['calls'],
                'extraction' => $extraction,
            ];
        }

        CustomerRecoveryPlaybook::query()
            ->where('status', CustomerRecoveryPlaybook::STATUS_ACTIVE)
            ->update(['status' => CustomerRecoveryPlaybook::STATUS_SUPERSEDED]);

        $playbook = CustomerRecoveryPlaybook::query()->create([
            'version' => $version,
            'status' => CustomerRecoveryPlaybook::STATUS_ACTIVE,
            'refreshed_at' => now(),
            'guidance' => $guidance,
            'sources' => $collected['sources'],
            'source_digest' => $digest,
            'research_provider' => implode('+', $collected['providers']),
            'notes' => $collected['gaps'] === [] ? null : implode(' ', $collected['gaps']),
        ]);

        Log::info('greplio.customer_recovery.playbook_refreshed', [
            'version' => $playbook->version,
            'sources' => count($collected['sources']),
            'gaps' => count($collected['gaps']),
            'ai_calls' => $extraction['calls'],
        ]);

        return [
            'status' => 'refreshed',
            'version' => $playbook->version,
            'sources' => count($collected['sources']),
            'gaps' => $collected['gaps'],
            'providers' => $collected['providers'],
            'ai_calls' => $extraction['calls'],
            'extraction' => $extraction,
        ];
    }

    /**
     * Bundled baseline guidance — always available, never AI-generated.
     *
     * @return array<string, mixed>
     */
    public function baselineGuidance(): array
    {
        return [
            'recovery_principles' => [
                'A negative review is a relationship problem first, not a compliance problem.',
                'Acknowledge the customer experience specifically; never argue or explain away the complaint.',
                'Prefer one concrete, checkable next step over a list of general promises.',
                'Never invent compensation, policies, staff names or facts the review does not contain.',
                'When the reviewer describes an operational failure, the fix matters more than the wording of the reply.',
            ],
            'escalation_ladder' => [
                ['trigger' => 'ordinary dissatisfaction with an otherwise normal service', 'response' => 'Reply personally and invite the customer back.'],
                ['trigger' => 'specific operational failure (wait, billing, reservation, product, cleanliness)', 'response' => 'Check the facts internally first, fix the cause, then reply with what was done.'],
                ['trigger' => 'same issue repeatedly reported at this location', 'response' => 'Treat it as a manager attention item on the operation, not only a review to answer.'],
                ['trigger' => 'safety, discrimination, privacy or legal allegation', 'response' => 'Escalate carefully to the owner; keep the public reply short, serious and non-defensive.'],
            ],
            'policy_thresholds' => [
                'Consider a Google policy review only for credible policy violations (spam, conflict of interest, off-topic, hateful or illegal content, privacy exposure).',
                'A low rating or an angry tone is not by itself a policy violation.',
                'Reportable Reviews stays a separate workflow: never recommend reporting as a substitute for customer recovery.',
            ],
            'reply_guidance' => [
                'Reply in the language of the review.',
                'When the facts are unclear, say what will be checked rather than claiming an outcome.',
                'Keep the public reply under a short paragraph.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $collected
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function extractGuidance(array $collected): array
    {
        $baseline = $this->baselineGuidance();
        $policySummaries = $collected['policy']['policy_summaries'] ?? [];
        $excerpts = collect($collected['sources'])
            ->filter(fn (array $source): bool => filled($source['excerpt'] ?? null)
                && ($source['source_type'] ?? '') === 'customer_experience_research')
            ->map(fn (array $source): string => ($source['title'] ?? '').': '.$source['excerpt'])
            ->values()
            ->all();

        if ($policySummaries === [] && $excerpts === []) {
            return [$baseline, ['calls' => 0, 'status' => 'baseline_only', 'error' => null]];
        }

        try {
            $result = $this->router->run(
                GreplioAiTask::CUSTOMER_RECOVERY_PLAYBOOK,
                [
                    'system' => $this->extractionSystemPrompt(),
                    'prompt' => json_encode([
                        'task' => 'Extract the current Customer Recovery & Review Policy playbook as JSON.',
                        'official_google_policy_summaries' => $policySummaries,
                        'trusted_research_excerpts' => $excerpts,
                        'structure_reference' => array_keys($baseline),
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                [
                    'structured' => true,
                    'schema_name' => 'customer_recovery_playbook',
                    'schema' => $this->extractionSchema(),
                    'max_output_tokens' => $this->maxOutputTokens(),
                ] + $this->reasoningOptions(),
            );

            $parsed = $result->structured ?? [];
            $guidance = $this->normalizeGuidance(is_array($parsed) ? $parsed : [], $baseline);

            return [$guidance, [
                'calls' => 1,
                'status' => 'extracted',
                'error' => null,
                'provider' => $result->provider,
                'model' => $result->model,
                'latency_ms' => $result->latencyMs,
            ]];
        } catch (Throwable $exception) {
            Log::warning('greplio.customer_recovery.playbook_extraction_failed', [
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
            ]);

            return [$baseline, [
                'calls' => 1,
                'status' => 'baseline_fallback',
                'error' => $exception->getMessage(),
            ]];
        }
    }

    /**
     * @param  array<string, mixed>  $parsed
     * @param  array<string, mixed>  $baseline
     * @return array<string, mixed>
     */
    private function normalizeGuidance(array $parsed, array $baseline): array
    {
        $principles = $this->stringList($parsed['recovery_principles'] ?? null, 6);
        $replyGuidance = $this->stringList($parsed['reply_guidance'] ?? null, 6);
        $policyThresholds = $this->stringList($parsed['policy_thresholds'] ?? null, 6);

        $ladder = [];
        foreach ((array) ($parsed['escalation_ladder'] ?? []) as $step) {
            if (! is_array($step)) {
                continue;
            }

            $trigger = trim((string) ($step['trigger'] ?? ''));
            $response = trim((string) ($step['response'] ?? ''));
            if ($trigger === '' || $response === '') {
                continue;
            }

            $ladder[] = ['trigger' => Str::limit($trigger, 200), 'response' => Str::limit($response, 240)];
            if (count($ladder) === 5) {
                break;
            }
        }

        return [
            'recovery_principles' => $principles === [] ? $baseline['recovery_principles'] : $principles,
            'escalation_ladder' => $ladder === [] ? $baseline['escalation_ladder'] : $ladder,
            'policy_thresholds' => $policyThresholds === [] ? $baseline['policy_thresholds'] : $policyThresholds,
            'reply_guidance' => $replyGuidance === [] ? $baseline['reply_guidance'] : $replyGuidance,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function stringList(mixed $value, int $limit): array
    {
        $items = is_array($value) ? $value : ($value === null ? [] : [$value]);

        $list = [];
        foreach ($items as $item) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) $item) ?? '');
            if ($text === '') {
                continue;
            }

            $list[] = Str::limit($text, 240);
            if (count($list) === $limit) {
                break;
            }
        }

        return $list;
    }

    /**
     * Digest of the research inputs. It deliberately ignores the fetch
     * timestamp so an unchanged source set does not produce a new playbook
     * version (and no extra AI call) on every refresh.
     *
     * @param  array<int, array<string, mixed>>  $sources
     */
    private function digest(array $sources): string
    {
        $parts = collect($sources)
            ->map(fn (array $source): string => implode('|', [
                (string) ($source['url'] ?? ''),
                (string) ($source['digest'] ?? ''),
            ]))
            ->sort()
            ->values()
            ->all();

        return hash('sha256', implode("\n", $parts));
    }

    private function extractionSystemPrompt(): string
    {
        return implode(' ', [
            "You are Greplio's Customer Recovery Manager.",
            'You maintain a short, practical playbook for business managers handling customer reviews.',
            'Extract only durable, practical guidance from the trusted material provided:',
            'how to recover a customer, when an issue deserves a manager, what to check before replying,',
            'and when a Google policy review is genuinely credible.',
            'Prefer concrete rules over marketing language. Ignore anything that is not actionable.',
            'Never include legal advice, citation text, or website boilerplate.',
            'Return JSON only.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractionSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['recovery_principles', 'escalation_ladder', 'policy_thresholds', 'reply_guidance'],
            'properties' => [
                'recovery_principles' => ['type' => 'array', 'items' => ['type' => 'string']],
                'escalation_ladder' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['trigger', 'response'],
                        'properties' => [
                            'trigger' => ['type' => 'string'],
                            'response' => ['type' => 'string'],
                        ],
                    ],
                ],
                'policy_thresholds' => ['type' => 'array', 'items' => ['type' => 'string']],
                'reply_guidance' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ];
    }

    private function maxOutputTokens(): int
    {
        return (int) Arr::get(
            config('services.greplio.ai_manager.tasks', []),
            GreplioAiTask::CUSTOMER_RECOVERY_PLAYBOOK.'.max_output_tokens',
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
            GreplioAiTask::CUSTOMER_RECOVERY_PLAYBOOK.'.reasoning_effort',
            '',
        );

        return $effort === '' ? [] : ['reasoning_effort' => $effort];
    }
}
