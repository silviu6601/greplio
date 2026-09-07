<?php

namespace App\Services\Greplio;

use App\Constants\GreplioAiTask;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 3B.1 — controlled Google post copy preparation.
 *
 * The ONLY automatic-preparation eligibility authority is
 * GoogleContentManagerDecisionService: content_needed = YES AND
 * can_prepare_post = true AND a safe grounded candidate exists. Publication
 * readiness (can_publish_now) is intentionally NOT required — a missing
 * Google connection blocks publication, never local preparation.
 *
 * Copy generation goes through GreplioAiRouter with task google_post_copy
 * (DEV: DeepSeek Flash; production: OpenAI/configurable). This service never
 * touches a provider client, never generates images, never publishes, and
 * never schedules recurring work. It only persists a NORMAL existing Google
 * Post draft (LocationSeoSuggestion post-type row) that the existing Google
 * Posts workflow owns afterward.
 */
class GoogleContentManagerPreparationService
{
    public const PREPARED_BY = 'greplio_content_manager';

    public const MANAGER_STEP = 'content';

    public const PROMPT_VERSION = 'content-manager-v1';

    public const STATUS_PREPARED = 'prepared';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_FAILED = 'failed';

    public function __construct(
        private readonly GoogleContentManagerDecisionService $decisionService,
        private readonly GreplioAiRouter $router,
        private readonly GooglePostCopyContextBuilder $contextBuilder,
        private readonly GooglePostCopyValidator $validator,
    ) {}

    /**
     * Prepare one local Google post draft for a location, or explain why not.
     *
     * @return array<string, mixed>
     */
    public function prepareForLocation(Location $location): array
    {
        $decision = $this->decisionService->needsContent($location);

        $existingDraft = $this->existingManagerDraft($location);
        if ($existingDraft !== null) {
            return $this->skipped('already_prepared', $location, $decision, (int) $existingDraft->id);
        }

        if ($decision['content_needed'] !== GoogleContentManagerDecisionService::CONTENT_NEEDED_YES) {
            return $this->blocked('content_not_needed', $location, $decision);
        }

        if ($decision['can_prepare_post'] !== true) {
            return $this->blocked(
                (string) ($decision['preparation_blocker'] ?? 'cannot_prepare'),
                $location,
                $decision,
            );
        }

        $candidate = $this->loadCandidate($location, $decision);
        if ($candidate === null) {
            return $this->blocked('candidate_missing', $location, $decision);
        }

        $context = $this->compactContext($this->contextBuilder->build($candidate));
        $language = $this->languageFor($location, $candidate, $context);
        $capabilities = is_array($context['approved_capabilities'] ?? null) ? $context['approved_capabilities'] : [];

        if ($this->groundingIsTooThin($context, $candidate)) {
            return $this->blocked('insufficient_grounding', $location, $decision);
        }

        try {
            $result = $this->router->run(
                GreplioAiTask::GOOGLE_POST_COPY,
                [
                    'system' => $this->systemPrompt($language),
                    'messages' => [[
                        'role' => 'user',
                        'content' => json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]],
                ],
                [
                    'structured' => true,
                    'schema_name' => 'google_post_copy',
                    'schema' => $this->responseSchema(),
                    'max_output_tokens' => (int) config('services.greplio.ai_manager.tasks.google_post_copy.max_output_tokens', 2000),
                ],
            );
        } catch (GreplioAiException $exception) {
            $this->logFailure($location, $candidate, 'provider_'.$exception->errorCategory, $exception->getMessage());

            return $this->failed('provider_'.$exception->errorCategory, $location, $decision);
        } catch (Throwable $exception) {
            $this->logFailure($location, $candidate, 'unknown', $exception->getMessage());

            return $this->failed('unknown', $location, $decision);
        }

        $text = $this->extractText($result);
        $validation = $this->validator->sanitizeAndValidate($text, $language, $capabilities, $this->contextBuilder);

        if (! $validation['ok']) {
            $this->logFailure($location, $candidate, 'validation_'.implode(',', $validation['errors']), '');

            return $this->failed('validation_'.implode(',', $validation['errors']), $location, $decision);
        }

        // Race-safety recheck immediately before persistence.
        $freshDecision = $this->decisionService->needsContent($location);
        if (
            $freshDecision['content_needed'] !== GoogleContentManagerDecisionService::CONTENT_NEEDED_YES
            || $this->existingManagerDraft($location) !== null
        ) {
            return $this->skipped('already_covered', $location, $decision);
        }
        $canPublishNow = $freshDecision['can_publish_now'] === true;

        try {
            $post = $this->persistDraft($location, $candidate, $validation['text'], $language, $context, $result, $decision);
        } catch (Throwable $exception) {
            $this->logFailure($location, $candidate, 'persistence', $exception->getMessage());

            return $this->failed('persistence', $location, $decision);
        }

        Log::info('greplio.content_manager.prepared', [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'post_id' => (int) $post->id,
            'candidate_id' => (int) $candidate->id,
            'provider' => $result->provider,
            'model' => $result->model,
            'protocol' => $result->protocol,
            'task' => $result->task,
            'latency_ms' => (int) round($result->latencyMs ?? 0),
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
        ]);

        return [
            'status' => self::STATUS_PREPARED,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'post_id' => (int) $post->id,
            'candidate_id' => (int) $candidate->id,
            'candidate_type' => (string) $candidate->suggestion_type,
            'candidate_title' => (string) $candidate->title,
            'language' => $language,
            'text' => $validation['text'],
            'status_label' => 'prepared',
            'provider' => $result->provider,
            'model' => $result->model,
            'protocol' => $result->protocol,
            'latency_ms' => $result->latencyMs,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
            'can_publish_now' => $canPublishNow,
            'publish_blocker' => $canPublishNow
                ? null
                : GoogleContentManagerDecisionService::PUBLISH_BLOCKER_GOOGLE_CONNECTION_REQUIRED,
        ];
    }

    /**
     * Controlled batch preparation for explicit location ids.
     *
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function prepareForLocations(Tenant $tenant, array $locationIds, int $limit = 2, bool $dryRun = false): array
    {
        $rows = $this->decisionService->decisionsForLocations($tenant, $locationIds);
        $eligible = $rows
            ->filter(fn (array $row): bool => $row['decision']['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES
                && $row['decision']['can_prepare_post'] === true)
            ->take(max(1, $limit))
            ->values();

        $results = [];
        $counts = [
            self::STATUS_PREPARED => 0,
            self::STATUS_SKIPPED => 0,
            self::STATUS_BLOCKED => 0,
            self::STATUS_FAILED => 0,
        ];

        foreach ($eligible as $row) {
            /** @var Location $location */
            $location = $row['location'];
            $decision = $row['decision'];

            $preflight = $this->preflight($location, $decision);
            if ($dryRun) {
                $results[] = $preflight + ['status_label' => 'would_prepare'];
                $counts[self::STATUS_PREPARED]++;

                continue;
            }

            $result = $this->prepareForLocation($location);
            $counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
            $results[] = $result;
        }

        return [
            'eligible' => $eligible->count(),
            'counts' => $counts,
            'results' => $results,
            'dry_run' => $dryRun,
        ];
    }

    /**
     * Pre-flight eligibility print for one location (no AI call).
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function preflight(Location $location, array $decision): array
    {
        $candidate = $decision['best_candidate'] ?? null;
        $candidateRow = $candidate !== null ? $this->loadCandidate($location, $decision) : null;
        $context = $candidateRow !== null ? $this->contextBuilder->build($candidateRow) : [];
        $language = $candidateRow !== null ? $this->languageFor($location, $candidateRow, $context) : null;

        return [
            'status' => $decision['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES
                && $decision['can_prepare_post'] === true
                ? 'eligible'
                : 'not_eligible',
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'content_needed' => $decision['content_needed'],
            'can_prepare' => $decision['can_prepare_post'],
            'can_publish_now' => $decision['can_publish_now'],
            'candidate_id' => $candidate['id'] ?? null,
            'candidate_type' => $candidate['suggestion_type'] ?? null,
            'candidate_title' => $candidate['title'] ?? null,
            'language' => $language,
            'source_context_summary' => $this->sourceContextSummary($candidateRow, $context),
            'expected_ai_calls' => $decision['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES
                && $decision['can_prepare_post'] === true
                ? 1
                : 0,
        ];
    }

    private function loadCandidate(Location $location, array $decision): ?LocationSeoSuggestion
    {
        $candidateId = (int) ($decision['best_candidate']['id'] ?? 0);
        if ($candidateId <= 0) {
            return null;
        }

        $candidate = LocationSeoSuggestion::query()->find($candidateId);

        return $candidate !== null && (int) $candidate->location_id === (int) $location->id
            ? $candidate
            : null;
    }

    private function existingManagerDraft(Location $location): ?LocationSeoSuggestion
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
            ])
            ->where('metadata->manager->prepared_by', self::PREPARED_BY)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function languageFor(Location $location, LocationSeoSuggestion $candidate, array $context): string
    {
        if (filled($candidate->language_code)) {
            return (string) $candidate->language_code;
        }

        $contextLanguage = data_get($context, 'post.language');

        return is_string($contextLanguage) && filled($contextLanguage)
            ? $contextLanguage
            : $this->contextBuilder->languageFor($location);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function groundingIsTooThin(array $context, LocationSeoSuggestion $candidate): bool
    {
        $pieces = [
            $candidate->title,
            $candidate->summary,
            $candidate->suggested_post_text,
            $candidate->reason,
            is_array($candidate->evidence) ? json_encode($candidate->evidence) : null,
            data_get($context, 'location.name'),
            data_get($context, 'business_type'),
            data_get($context, 'business_profile.description'),
            data_get($context, 'approved_business_facts.notes'),
            data_get($context, 'customer_idea.content'),
            data_get($context, 'greplio_suggestion.recommendation'),
        ];

        $grounding = trim(implode(' ', array_values(array_filter(
            $pieces,
            fn (mixed $value): bool => is_string($value) && filled($value),
        ))));

        return mb_strlen($grounding) < 20;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function sourceContextSummary(?LocationSeoSuggestion $candidate, array $context): string
    {
        if ($candidate === null) {
            return 'none';
        }

        $pieces = [
            $candidate->title,
            $candidate->summary,
            $candidate->reason,
            data_get($context, 'customer_idea.content'),
        ];

        return Str::limit(trim(implode(' — ', array_values(array_filter(
            $pieces,
            fn (mixed $value): bool => is_string($value) && filled($value),
        )))), 220);
    }

    /**
     * Remove null/empty blocks and duplicated fields from the grounded
     * context before it is sent to the model, so the manager path does not
     * pay tokens for noise. All factual grounding is preserved.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function compactContext(array $context): array
    {
        foreach (['customer_idea', 'greplio_suggestion', 'review_evidence'] as $key) {
            if (blank($context[$key] ?? null)) {
                unset($context[$key]);
            }
        }

        if (
            is_array($context['verified_source'] ?? null)
            && collect($context['verified_source'])->every(fn (mixed $value): bool => blank($value))
        ) {
            unset($context['verified_source']);
        }

        if (blank($context['business_profile'] ?? null)) {
            unset($context['business_profile']);
        }

        if (is_array($context['location'] ?? null)) {
            $context['location'] = array_filter(
                $context['location'],
                fn (mixed $value): bool => filled($value),
            );
        }

        if (blank($context['brand_voice'] ?? null)) {
            unset($context['brand_voice']);
        }

        if (blank($context['business_type'] ?? null)) {
            unset($context['business_type']);
        }

        if (is_array($context['post'] ?? null) && blank($context['post']['existing_draft'] ?? null)) {
            unset($context['post']['existing_draft']);
        }

        if (is_array($context['approved_business_facts'] ?? null)) {
            $context['approved_business_facts'] = array_filter(
                $context['approved_business_facts'],
                fn (mixed $value): bool => filled($value),
            );
        }

        return $context;
    }

    private function systemPrompt(string $language): string
    {
        return <<<PROMPT
You write one short, specific Google Business Profile post for a local
business. Return ONLY a JSON object matching the schema (single field
"post_text").

Rules:
- Ground EVERY statement strictly in the supplied context: the selected
  content candidate, customer idea, approved business facts, review themes
  (aggregated only), official profile data, business type, and brand voice.
- Do NOT invent services, offers, prices, discounts, opening hours, events,
  staff, credentials, availability, guarantees, amenities, locations, or
  claims.
- Do NOT quote or paraphrase individual reviews as testimonials. Review
  evidence may only be used as general, anonymized context.
- If a fact is uncertain or absent, omit it.
- Do NOT use transactional action phrases ("Reserve your table", "Book now",
  "Order today", "Buy tickets", "Sign up", "Shop now") unless
  approved_capabilities explicitly lists that capability.
- Do NOT suggest a call to action or include any URL.
- Do NOT repeat exact current rating or review-count numbers in the post
  text (the Google profile already displays them). Prefer language such as
  "Thank you for the feedback you continue to share".
- Do NOT automatically repeat the full postal address unless it is genuinely
  useful to the message.
- Keep the post under 1500 characters, natural, specific, and customer-safe.
- Write in the language code "{$language}" (e.g. ro = Romanian, en = English)
  using the location's business language when supplied.
- Google posts are never auto-published; a human always reviews.
PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    private function responseSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['post_text'],
            'properties' => [
                'post_text' => ['type' => 'string'],
            ],
        ];
    }

    private function extractText(GreplioAiResult $result): string
    {
        $structured = $result->structured;
        if (is_array($structured) && isset($structured['post_text']) && is_string($structured['post_text'])) {
            return $structured['post_text'];
        }

        $content = $result->content;
        $decoded = json_decode($content, true);
        if (is_array($decoded) && isset($decoded['post_text']) && is_string($decoded['post_text'])) {
            return $decoded['post_text'];
        }

        $trimmed = trim($content);
        if (
            str_starts_with($trimmed, '{')
            || str_starts_with($trimmed, '[')
            || str_starts_with($trimmed, '"')
        ) {
            // JSON-looking output without a usable post_text is malformed.
            return '';
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $decision
     */
    private function persistDraft(
        Location $location,
        LocationSeoSuggestion $candidate,
        string $text,
        string $language,
        array $context,
        GreplioAiResult $result,
        array $decision,
    ): LocationSeoSuggestion {
        $inputHash = hash('sha256', json_encode($context));

        return LocationSeoSuggestion::create([
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'title' => (string) $candidate->title,
            'summary' => (string) ($candidate->summary ?: $candidate->title),
            'suggested_post_text' => $text,
            'post_source' => 'profile_opportunity',
            'post_source_record_id' => (int) $candidate->id,
            'post_type' => (string) ($candidate->post_type ?: 'update'),
            'language_code' => $language,
            'publish_status' => BundleGooglePostPublisher::STATUS_DRAFT,
            'generated_at' => now(),
            'ai_provider' => $result->provider,
            'ai_model' => $result->model,
            'prompt_version' => self::PROMPT_VERSION,
            'input_hash' => $inputHash,
            'metadata' => [
                'manager' => [
                    'prepared_by' => self::PREPARED_BY,
                    'manager_step' => self::MANAGER_STEP,
                    'prompt_version' => self::PROMPT_VERSION,
                    'decision_reason' => $decision['reason'],
                    'candidate_type' => $candidate->suggestion_type,
                    'candidate_id' => (int) $candidate->id,
                    'language' => $language,
                    'prepared_at' => now()->toDateTimeString(),
                    'protocol' => $result->protocol,
                    'task' => GreplioAiTask::GOOGLE_POST_COPY,
                    'input_tokens' => $result->inputTokens,
                    'output_tokens' => $result->outputTokens,
                    'reasoning_tokens' => $result->reasoningTokens,
                    'latency_ms' => (int) round($result->latencyMs ?? 0),
                    'request_id' => $result->requestId,
                ],
                'source_snapshot' => [
                    'candidate_title' => (string) $candidate->title,
                    'candidate_reason' => $candidate->reason,
                    'candidate_evidence' => $candidate->evidence,
                    'approved_business_facts' => data_get($context, 'approved_business_facts'),
                    'brand_voice' => data_get($context, 'brand_voice'),
                ],
            ],
        ]);
    }

    private function logFailure(Location $location, LocationSeoSuggestion $candidate, string $reason, string $detail): void
    {
        Log::warning('greplio.content_manager.preparation_failed', [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'candidate_id' => (int) $candidate->id,
            'reason' => $reason,
            'detail' => Str::limit($detail, 300),
        ]);
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function blocked(string $reason, Location $location, array $decision): array
    {
        return [
            'status' => self::STATUS_BLOCKED,
            'status_label' => 'blocked',
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'reason' => $reason,
            'content_needed' => $decision['content_needed'],
            'can_prepare' => $decision['can_prepare_post'],
            'can_publish_now' => $decision['can_publish_now'],
            'candidate_id' => $decision['best_candidate']['id'] ?? null,
            'candidate_title' => $decision['best_candidate']['title'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function skipped(string $reason, Location $location, array $decision, ?int $existingPostId = null): array
    {
        return [
            'status' => self::STATUS_SKIPPED,
            'status_label' => 'skipped',
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'reason' => $reason,
            'existing_post_id' => $existingPostId,
            'content_needed' => $decision['content_needed'],
            'can_prepare' => $decision['can_prepare_post'],
            'can_publish_now' => $decision['can_publish_now'],
        ];
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function failed(string $reason, Location $location, array $decision): array
    {
        return [
            'status' => self::STATUS_FAILED,
            'status_label' => 'failed',
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'reason' => $reason,
            'content_needed' => $decision['content_needed'],
            'can_prepare' => $decision['can_prepare_post'],
            'can_publish_now' => $decision['can_publish_now'],
            'candidate_id' => $decision['best_candidate']['id'] ?? null,
            'candidate_title' => $decision['best_candidate']['title'] ?? null,
        ];
    }
}
