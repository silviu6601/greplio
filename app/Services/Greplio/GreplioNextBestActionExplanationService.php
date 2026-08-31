<?php

namespace App\Services\Greplio;

use App\Constants\GreplioAiTask;
use App\Models\Location;
use App\Models\NextBestActionExplanation;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Step 5B — bounded Next Best Action executive explanation.
 *
 * The deterministic GreplioNextBestActionService owns the winner. This
 * service builds a PII-minimized evidence packet for the ALREADY-SELECTED
 * action, requests ONE manager_reasoning explanation through the shared
 * GreplioAiRouter, validates it deterministically, fingerprints it, reuses
 * the latest accepted explanation when unchanged, rechecks the winner
 * before persistence, and stores normalized text + usage. Dashboard renders
 * only stored accepted explanations; everything else falls back to
 * deterministic Step 5A copy.
 */
class GreplioNextBestActionExplanationService
{
    public const PROMPT_VERSION = 'next-best-action-executive-v1';

    public const STATUS_PREPARED = 'prepared';

    public const STATUS_REUSED = 'reused_current_explanation';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_FAILED = 'failed';

    public const STATUS_STALE = 'stale_decision';

    public const STATUS_DRY_RUN = 'dry_run';

    public function __construct(
        private readonly GreplioNextBestActionService $nextBestAction,
        private readonly GreplioAiRouter $router,
        private readonly GreplioNextBestActionExplanationValidator $validator,
        private readonly GreplioTrustSummaryService $trust,
        private readonly ManagerSignalResolver $signals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function prepare(Tenant $tenant, User $user, bool $dryRun = false): array
    {
        $nba = $this->nextBestAction->determineFor($tenant, $user);

        if ($nba['winner'] === null) {
            return [
                'status' => self::STATUS_BLOCKED,
                'reason' => 'no_winner',
                'ai_calls' => 0,
                'tenant_id' => (int) $tenant->id,
            ];
        }

        $evidence = $this->evidencePacket($tenant, $nba);
        $fingerprint = $this->fingerprint($evidence);
        $current = $this->latestAccepted((int) $tenant->id);

        if ($current !== null && $current['decision_fingerprint'] === $fingerprint) {
            return [
                'status' => self::STATUS_REUSED,
                'ai_calls' => 0,
                'new_analyses' => 0,
                'tenant_id' => (int) $tenant->id,
                'decision_fingerprint' => $fingerprint,
                'explanation' => $current,
            ];
        }

        if ($dryRun) {
            return [
                'status' => self::STATUS_DRY_RUN,
                'ai_calls' => 0,
                'expected_ai_calls' => 1,
                'tenant_id' => (int) $tenant->id,
                'decision_fingerprint' => $fingerprint,
                'winner' => $nba['winner'],
                'runner_up' => $nba['runner_up'],
                'why_winner_beat_runner_up' => $nba['why_winner_beat_runner_up'],
            ];
        }

        try {
            $result = $this->router->run(
                GreplioAiTask::MANAGER_REASONING,
                [
                    'system' => $this->systemPrompt(),
                    'messages' => [[
                        'role' => 'user',
                        'content' => json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'next_best_action_executive_explanation',
                    'schema' => $this->responseSchema(),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.manager_reasoning.max_output_tokens', 2000),
                ],
            );
        } catch (GreplioAiException $exception) {
            $failure = 'provider_'.$exception->errorCategory;
            $this->persistFailure($tenant, $fingerprint, $failure);

            return $this->failed($tenant, $failure);
        } catch (Throwable $exception) {
            $this->persistFailure($tenant, $fingerprint, 'unknown');

            return $this->failed($tenant, 'unknown');
        }

        $structured = is_array($result->structured) ? $result->structured : $this->decodeContent($result->content);
        $validation = $this->validator->validate($evidence, $structured);

        if (! $validation['ok']) {
            $failure = 'validation_'.implode(',', $validation['errors']);
            $this->persistFailure($tenant, $fingerprint, $failure, $result);

            return $this->failed($tenant, $failure);
        }

        // Race safety: recompute the winner immediately before persistence.
        $fresh = $this->nextBestAction->determineFor($tenant, $user);
        $freshFingerprint = $fresh['winner'] === null
            ? null
            : $this->fingerprint($this->evidencePacket($tenant, $fresh));
        if ($fresh['winner'] === null || $freshFingerprint !== $fingerprint) {
            return [
                'status' => self::STATUS_STALE,
                'ai_calls' => 1,
                'new_analyses' => 0,
                'tenant_id' => (int) $tenant->id,
                'decision_fingerprint' => $fingerprint,
            ];
        }

        $explanation = $this->persistAccepted($tenant, $nba['winner'], $fingerprint, $validation['output'], $result);

        return [
            'status' => self::STATUS_PREPARED,
            'ai_calls' => 1,
            'new_analyses' => 1,
            'tenant_id' => (int) $tenant->id,
            'decision_fingerprint' => $fingerprint,
            'explanation' => $explanation,
            'usage' => $this->usage($result),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestAccepted(int $tenantId): ?array
    {
        $row = NextBestActionExplanation::query()
            ->where('tenant_id', $tenantId)
            ->where('status', NextBestActionExplanation::STATUS_ACCEPTED)
            ->latest('generated_at')
            ->first();

        return $row?->toArray();
    }

    /**
     * Attach the accepted explanation to the dashboard brief when the
     * fingerprint still matches the current winner.
     *
     * @param  array<string, mixed>  $nba
     * @return array<string, mixed>|null
     */
    public function explanationForBrief(Tenant $tenant, array $nba): ?array
    {
        if ($nba['winner'] === null) {
            return null;
        }

        $fingerprint = $this->fingerprint($this->evidencePacket($tenant, $nba));
        $accepted = $this->latestAccepted((int) $tenant->id);

        if ($accepted === null || $accepted['decision_fingerprint'] !== $fingerprint) {
            return null;
        }

        return [
            'priority_summary' => $accepted['priority_summary'],
            'why_now' => $accepted['why_now'],
            'greplio_already_did' => $accepted['greplio_already_did'],
            'after_you_act' => $accepted['after_you_act'],
            'caveat' => $accepted['caveat'],
            'provider' => $accepted['provider'],
            'model' => $accepted['model'],
            'generated_at' => $accepted['generated_at'],
        ];
    }

    /**
     * @param  array<string, mixed>  $nba
     * @return array<string, mixed>
     */
    public function evidencePacket(Tenant $tenant, array $nba): array
    {
        $winner = $nba['winner'];

        if ($winner === null) {
            return [
                'tenant_id' => (int) $tenant->id,
                'winner' => null,
            ];
        }

        return [
            'tenant' => [
                'id' => (int) $tenant->id,
                'name' => (string) $tenant->name,
            ],
            'winner' => [
                'source_manager' => $winner['source_manager'],
                'action_owner' => $winner['action_owner'],
                'action_type' => $winner['action_type'],
                'priority_class' => $winner['priority_class'],
                'reason_code' => $winner['reason_code'],
                'location_id' => $winner['target_location_id'],
                'location_name' => $winner['target_location_name'],
                'needs_human' => $winner['needs_human'],
                'prepared_work_exists' => $winner['prepared_work_exists'],
                'blocks_existing_value' => $winner['blocks_existing_value'],
                'freshness' => $winner['freshness'],
                'deep_link' => $winner['deep_link'],
                'stable_key' => $winner['stable_key'],
                'title' => $winner['title'],
            ],
            'why_now_deterministic' => $winner['why_now'],
            'runner_up' => $nba['runner_up'] === null ? null : [
                'source_manager' => $nba['runner_up']['source_manager'],
                'action_type' => $nba['runner_up']['action_type'],
                'priority_class' => $nba['runner_up']['priority_class'],
                'location_name' => $nba['runner_up']['target_location_name'],
            ],
            'why_winner_beat_runner_up' => $nba['why_winner_beat_runner_up'],
            'owner_facts' => $this->ownerFacts($tenant, $winner),
            'greplio_already_did' => $this->alreadyDid($tenant, $winner),
            'customer_action' => [
                'title' => $winner['title'],
                'deep_link' => $winner['deep_link'],
            ],
            'trust_context' => $this->trust->summaryFor($tenant),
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
     * Bounded, PII-minimized owner facts for the current winner type.
     *
     * @param  array<string, mixed>  $winner
     * @return array<string, mixed>
     */
    private function ownerFacts(Tenant $tenant, array $winner): array
    {
        if ($winner['action_type'] !== 'review_human_decision') {
            return [
                'action_type' => $winner['action_type'],
                'note' => 'Bounded owner facts only; no raw manager internals.',
            ];
        }

        $decisionIds = $this->signals->needsHumanDecisionReviewIds($tenant, $this->tenantLocationIds($tenant));
        $review = $decisionIds->isEmpty()
            ? null
            : Review::query()->whereIn('id', $decisionIds->all())->orderBy('reviewed_at')->first();

        return [
            'action_type' => 'review_human_decision',
            'review_rating' => $review?->rating,
            'review_age_days' => $review?->reviewed_at !== null
                ? max(0, (int) Carbon::parse($review->reviewed_at)->diffInDays(now(), false))
                : null,
            'classification' => 'risky_or_reportable_needs_human_decision',
            'reply_prepared' => $review !== null
                && ReviewReplyDraft::query()->where('review_id', $review->id)->exists(),
            'pii_minimized' => true,
            'note' => 'No review text, reviewer identity, email, or internal notes are included.',
        ];
    }

    /**
     * @param  array<string, mixed>  $winner
     * @return array<string, mixed>
     */
    private function alreadyDid(Tenant $tenant, array $winner): array
    {
        if ($winner['action_type'] === 'review_human_decision') {
            $decisionIds = $this->signals->needsHumanDecisionReviewIds($tenant, $this->tenantLocationIds($tenant));
            $prepared = $decisionIds->isNotEmpty()
                && ReviewReplyDraft::query()
                    ->whereIn('review_id', $decisionIds->all())
                    ->exists();

            return [
                'review_analyzed' => true,
                'reply_prepared' => $prepared,
                'note' => 'Greplio has analyzed the review and prepared the relevant next step where supported.',
            ];
        }

        return [
            'prepared_work_exists' => (bool) $winner['prepared_work_exists'],
        ];
    }

    /**
     * @return array<int, int>
     */
    private function tenantLocationIds(Tenant $tenant): array
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    private function systemPrompt(): string
    {
        return implode("\n", [
            'You write ONE concise executive explanation for the ALREADY-SELECTED',
            'Greplio Next Best Action. Return ONLY a JSON object matching the',
            'schema: priority_summary, why_now, greplio_already_did, after_you_act,',
            'caveat.',
            '',
            'Rules:',
            '- The winner, priority class, action type, location, deep link, and',
            '  runner-up are decided deterministically. Do NOT change, second-guess,',
            '  or promote a different action.',
            '- Explain WHAT TO DO, WHY NOW, WHAT GREPLIO ALREADY DID, and WHAT',
            '  HAPPENS AFTER THE HUMAN ACTS.',
            '- Never claim revenue, ROI, probabilities, guaranteed outcomes, or',
            '  guaranteed business harm.',
            '- For a review decision: say the review "needs your decision" or "may',
            '  involve a reportable/policy issue". Do NOT claim a confirmed Google',
            '  policy violation.',
            '- Never say Greplio published, posted, sent, or submitted anything.',
            '  Greplio prepares; a human approves and executes.',
            '- Do not include review text, reviewer identity, emails, phones, or',
            '  internal notes.',
            '- Keep each field short: priority_summary 1-2 sentences, why_now 1-2',
            '  sentences, greplio_already_did 1 sentence, after_you_act 1 sentence,',
            '  caveat one short optional sentence.',
            '- Use the runner-up only to explain why now (e.g. "a prepared post',
            '  waits on Google, but the review decision takes priority").',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['priority_summary', 'why_now', 'greplio_already_did', 'after_you_act', 'caveat'],
            'properties' => [
                'priority_summary' => ['type' => 'string'],
                'why_now' => ['type' => 'string'],
                'greplio_already_did' => ['type' => 'string'],
                'after_you_act' => ['type' => 'string'],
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

    /**
     * @param  array<string, mixed>  $winner
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function persistAccepted(
        Tenant $tenant,
        array $winner,
        string $fingerprint,
        array $output,
        GreplioAiResult $result,
    ): array {
        $row = NextBestActionExplanation::create([
            'tenant_id' => $tenant->id,
            'winner_stable_key' => (string) $winner['stable_key'],
            'decision_fingerprint' => $fingerprint,
            'prompt_version' => self::PROMPT_VERSION,
            'status' => NextBestActionExplanation::STATUS_ACCEPTED,
            'priority_summary' => $output['priority_summary'],
            'why_now' => $output['why_now'],
            'greplio_already_did' => $output['greplio_already_did'],
            'after_you_act' => $output['after_you_act'],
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

        Log::info('greplio.next_best_action.explanation_prepared', [
            'tenant_id' => $tenant->id,
            'winner_stable_key' => (string) $winner['stable_key'],
            'explanation_id' => (int) $row->id,
            'provider' => $result->provider,
            'model' => $result->model,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'reasoning_tokens' => $result->reasoningTokens,
            'latency_ms' => (int) round($result->latencyMs ?? 0),
            'request_id' => $result->requestId,
        ]);

        return $row->toArray();
    }

    private function persistFailure(
        Tenant $tenant,
        string $fingerprint,
        string $failureCode,
        ?GreplioAiResult $result = null,
    ): void {
        try {
            NextBestActionExplanation::create([
                'tenant_id' => $tenant->id,
                'winner_stable_key' => 'unknown',
                'decision_fingerprint' => $fingerprint,
                'prompt_version' => self::PROMPT_VERSION,
                'status' => NextBestActionExplanation::STATUS_FAILED,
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
            Log::warning('greplio.next_best_action.explanation_failure_persist_failed', [
                'tenant_id' => $tenant->id,
                'failure_code' => $failureCode,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function failed(Tenant $tenant, string $failureCode): array
    {
        return [
            'status' => self::STATUS_FAILED,
            'failure_code' => $failureCode,
            'ai_calls' => 1,
            'new_analyses' => 0,
            'tenant_id' => (int) $tenant->id,
            'deterministic_nba_intact' => true,
        ];
    }
}
