<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Business Growth Intelligence, shared by the Growth Audit and, later, the paid
 * AI Manager.
 *
 * The model judges: what kind of business this is, how its customers likely
 * choose, which of the supplied findings matter first and why. Code owns every
 * fact, number, certainty, next action, capability and measurement, and rejects
 * model wording that claims more than the evidence.
 */
class GrowthIntelligence
{
    public const FEATURE = 'business_growth';

    public const PROMPT = 'business_growth_intelligence';

    public const RULES_VERSION = 1;

    private const OPERATION_CAP_USD = 0.02;

    private const MAX_OUTPUT_TOKENS = 5000;

    /** A wrong phone number or an unclaimed profile is never judged unimportant. */
    private const ALWAYS_KEPT = ['unclaimed', 'contact_conflict'];

    public function __construct(
        private readonly GrowthSignals $signals,
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $aiBudgets,
        private readonly PromptRegistryService $prompts,
        private readonly ProspectBudgetService $budgets,
        private readonly ProspectSettingsService $settings,
    ) {}

    /**
     * The judgement to store with the report. It never throws: without a usable
     * model answer the findings keep their default order and no reading of the
     * business is claimed.
     *
     * @return array<string, mixed>
     */
    public function analyze(ProspectReport $report, bool $internalValidation = false): array
    {
        $signals = $this->signals->collect($report);
        $fallback = ['mode' => 'deterministic', 'business' => null, 'journey' => [], 'order' => array_column($signals['findings'], 'id'), 'why' => [], 'not_now' => []];
        $feature = AiBrainFeature::query()->where('key', self::FEATURE)->first();
        $prompt = $feature ? $this->prompts->activeFor($feature, self::PROMPT) : null;

        if ($feature === null || $prompt === null || ! $this->settings->aiEnabled()) {
            return $fallback;
        }

        $parts = $this->prompts->composeParts($prompt, $this->promptInput($report, $signals, $feature));
        $task = app(AiTaskResolver::class)->resolveOrNull($prompt->key, $prompt);
        if ($task === null) {
            return $fallback;
        }
        $provider = $task->provider;
        $model = $task->model;
        $model = is_string($model) ? $model : null;
        $reference = 'report-growth-intelligence:'.$report->uuid;
        $reservation = null;

        try {
            $this->budgets->reserve(self::OPERATION_CAP_USD, $reference, 'ai', internalValidation: $internalValidation);
        } catch (Throwable) {
            return $fallback;
        }

        try {
            $reservation = $this->aiBudgets->reserveOperation($feature, 'business_growth_intelligence', $provider, $model, self::MAX_OUTPUT_TOKENS, projectedInputTokens: 6000, operationCap: self::OPERATION_CAP_USD);
            $result = $this->router->run(
                $provider,
                $model,
                ['instructions' => $parts['system'], 'prompt' => $parts['user']],
                ['schema' => self::schema(), 'schema_name' => 'business_growth_intelligence', 'max_output_tokens' => $task->tokens(self::MAX_OUTPUT_TOKENS), 'reasoning_effort' => $task->effort('low'), 'timeout' => 90],
            );
            $this->aiBudgets->settleSuccess($reservation, $result);
            $this->budgets->settle($reference, $result->estimatedCost);
            $rejected = [];
            $judgement = $this->validated((array) $result->structured, $signals, $rejected);
            $execution = AiExecution::query()->create([
                'ai_brain_feature_id' => $feature->getKey(),
                'ai_brain_prompt_id' => $prompt->getKey(),
                'ai_knowledge_version_id' => $feature->activeKnowledgeVersion()?->getKey(),
                'ai_cost_reservation_id' => $reservation->getKey(),
                'operation' => 'business_growth_intelligence',
                'provider' => $result->provider,
                'model' => $result->model,
                'status' => $judgement === null ? 'invalid' : 'success',
                'input_summary' => ['report_business' => (string) $report->business_name, 'composed_prompt' => $parts],
                'output_summary' => ['output' => (array) $result->structured, 'rejected_wording' => $rejected],
                'duration_ms' => $result->durationMs,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_cost' => $result->estimatedCost,
                'cost_basis' => $reservation->cost_basis,
                'retention_expires_at' => now()->addDay(),
            ]);

            return $judgement === null ? $fallback : [
                'mode' => 'ai',
                ...$judgement,
                'rejected_wording' => $rejected,
                'prompt_version' => $prompt->version,
                'knowledge_version' => $feature->activeKnowledgeVersion()?->version,
                'execution_id' => $execution->getKey(),
                'provider' => $result->provider,
                'model' => $result->model,
                'input_tokens' => $result->inputTokens,
                'output_tokens' => $result->outputTokens,
                'estimated_cost_usd' => $result->estimatedCost,
            ];
        } catch (Throwable $exception) {
            if ($reservation !== null && $reservation->fresh()?->status === 'reserved') {
                $this->aiBudgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            $this->budgets->settle($reference, null, $report);
            Log::warning('Business growth intelligence failed.', ['report_uuid' => $report->uuid, 'error' => mb_substr($exception->getMessage(), 0, 300)]);

            return $fallback;
        }
    }

    /**
     * What the judgement depends on. Unchanged input keeps the stored answer.
     *
     * @return array<int, mixed>
     */
    public function input(ProspectReport $report): array
    {
        return [$this->signals->collect($report), $report->business_name, $report->category, Arr::only((array) $report->business_snapshot, ['description', 'services'])];
    }

    /**
     * Public so that the composed prompt can be inspected and evaluated without
     * a report row.
     *
     * @param  array{findings: array<int, array<string, mixed>>, strengths: array<int, array<string, string>>, older_complaints: array<int, array<string, string>>}  $signals
     * @return array<string, mixed>
     */
    public function promptInput(ProspectReport $report, array $signals, AiBrainFeature $feature): array
    {
        $business = (array) $report->business_snapshot;

        return [
            'business' => array_filter([
                'name' => $report->business_name,
                'category' => $report->category,
                'address' => $report->address,
                'rating' => $business['rating'] ?? null,
                'review_count' => $business['review_count'] ?? null,
                'description' => mb_substr((string) ($business['description'] ?? ''), 0, 750),
                'services' => array_slice((array) ($business['services'] ?? []), 0, 12),
                'place_topics' => array_slice(array_keys((array) ($business['place_topics'] ?? [])), 0, 12),
                'website_headings' => collect((array) data_get($report->website_evidence, 'pages', []))
                    ->flatMap(fn (mixed $page): array => (array) data_get($page, 'headings', []))
                    ->filter(fn (mixed $heading): bool => is_string($heading))
                    ->unique()->take(20)->values()->all(),
                'searches_customers_use' => collect((array) data_get($report->search_demand, 'acquisition_keywords', []))->pluck('keyword')->filter()->take(8)->values()->all(),
            ], fn (mixed $value): bool => filled($value)),
            // What the earlier understanding stage already established is reused.
            'established_understanding' => collect((array) data_get($report->business_understanding, 'dimensions', []))
                ->only(['services_products', 'target_customers', 'business_model', 'differentiators'])
                ->filter(fn (mixed $dimension): bool => is_array($dimension) && filled($dimension['value'] ?? null))
                ->map(fn (array $dimension): array => ['value' => $dimension['value'], 'status' => $dimension['status'] ?? 'hypothesis'])
                ->all(),
            'what_reviews_say' => collect((array) data_get($business, 'reviews_activity.themes.themes', []))
                ->map(fn (array $theme): array => [
                    'theme' => $theme['theme'] ?? null, 'sentiment' => $theme['sentiment'] ?? null,
                    'quote' => $theme['excerpt_english'] ?? null, 'last_written' => $theme['latest_date'] ?? null,
                ])->take(8)->values()->all(),
            'findings' => array_map(fn (array $finding): array => [
                'id' => $finding['id'], 'title' => $finding['title'], 'fact' => $finding['fact'], 'certainty' => $finding['certainty'], 'affects' => $finding['value'],
            ], $signals['findings']),
            'strengths' => $signals['strengths'],
            'older_complaints' => $signals['older_complaints'],
            'approved_knowledge' => $feature->activeKnowledgeVersion()?->content['principles'] ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        $object = fn (array $properties): array => ['type' => 'object', 'required' => array_keys($properties), 'properties' => $properties, 'additionalProperties' => false];
        $string = ['type' => 'string'];
        $strings = ['type' => 'array', 'items' => $string];

        return $object([
            'business' => $object(['kind' => $string, 'how_customers_choose' => $string, 'unknown' => $strings]),
            'journey' => ['type' => 'array', 'maxItems' => 6, 'items' => $object(['question' => $string, 'relies_on' => $strings])],
            'priorities' => ['type' => 'array', 'items' => $object(['id' => $string, 'why' => $string])],
            'not_now' => ['type' => 'array', 'items' => $object(['id' => $string, 'reason' => $string])],
        ]);
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array{findings: array<int, array<string, mixed>>, strengths: array<int, array<string, string>>}  $signals
     * @param  array<int, string>  $rejected
     * @return array{business: array<string, mixed>|null, journey: array<int, array{question: string, relies_on: array<int, string>}>, order: array<int, string>, why: array<string, string>, not_now: array<string, string>}|null
     */
    public function validated(array $output, array $signals, array &$rejected = []): ?array
    {
        $findings = collect($signals['findings'])->keyBy('id');
        $known = $findings->keys()->merge(array_column($signals['strengths'], 'id'))->all();
        $order = [];
        $why = [];
        $notNow = [];

        foreach ((array) ($output['priorities'] ?? []) as $priority) {
            $id = (string) ($priority['id'] ?? '');

            if (! $findings->has($id) || in_array($id, $order, true)) {
                continue;
            }

            $order[] = $id;
            $text = $this->safe((string) ($priority['why'] ?? ''), 240, $findings[$id]['certainty'], $rejected);

            if ($text !== null) {
                $why[$id] = $text;
            }
        }

        foreach ((array) ($output['not_now'] ?? []) as $skipped) {
            $id = (string) ($skipped['id'] ?? '');

            if ($findings->has($id) && ! in_array($id, $order, true) && ! in_array($findings[$id]['topic'], self::ALWAYS_KEPT, true)) {
                $notNow[$id] = $this->safe((string) ($skipped['reason'] ?? ''), 200, $findings[$id]['certainty'], $rejected) ?? 'Lower priority for this business right now.';
            }
        }

        // An answer that ranks and dismisses nothing it was given is not a judgement.
        if ($findings->isNotEmpty() && $order === [] && $notNow === []) {
            return null;
        }

        // Nothing measured disappears without a reason: the model's omissions
        // follow its choices, except the two that must lead.
        foreach ($findings->keys() as $id) {
            if (! in_array($id, $order, true) && ! isset($notNow[$id])) {
                in_array($findings[$id]['topic'], self::ALWAYS_KEPT, true) ? array_unshift($order, $id) : $order[] = $id;
            }
        }

        $kind = $this->safe((string) data_get($output, 'business.kind'), 160, null, $rejected);
        $choice = $this->safe((string) data_get($output, 'business.how_customers_choose'), 320, null, $rejected);
        $journey = [];

        foreach (array_slice((array) ($output['journey'] ?? []), 0, 6) as $stage) {
            $question = $this->safe((string) ($stage['question'] ?? ''), 120, null, $rejected);

            if ($question !== null) {
                $journey[] = ['question' => $question, 'relies_on' => array_values(array_intersect((array) ($stage['relies_on'] ?? []), $known))];
            }
        }

        return [
            'business' => $kind === null && $choice === null ? null : [
                'kind' => $kind, 'how_customers_choose' => $choice,
                'unknown' => array_values(array_filter(array_map(fn (mixed $item): ?string => $this->safe((string) $item, 140, null, $rejected), array_slice((array) data_get($output, 'business.unknown', []), 0, 5)))),
            ],
            'journey' => $journey,
            'order' => $order,
            'why' => $why,
            'not_now' => $notNow,
        ];
    }

    /**
     * The contract both products read: what is working, what matters first and
     * why, who does the next step, and how progress is checked. Composed from
     * the stored judgement and the current prepared work, with no AI call.
     *
     * @param  array{states?: array<string, array{state: string, label: string}>, reply_drafts?: int, post_drafts?: int, ready?: array<int, array<string, mixed>>}  $work
     * @return array<string, mixed>
     */
    public function summary(ProspectReport $report, array $work): array
    {
        $signals = $this->signals->collect($report);
        $judgement = (array) data_get($report->business_understanding, 'growth', []);
        $findings = collect($signals['findings'])->keyBy('id');
        $notNow = array_intersect_key((array) ($judgement['not_now'] ?? []), $findings->all());
        $order = collect((array) ($judgement['order'] ?? []))
            ->filter(fn (string $id): bool => $findings->has($id))
            ->merge($findings->keys()->reject(fn (string $id): bool => isset($notNow[$id])))
            ->unique()->values();

        $items = $order->map(function (string $id) use ($findings, $judgement, $work): array {
            $finding = $findings[$id];

            return [
                'id' => $id,
                'topic' => $finding['topic'],
                'value' => $finding['value'],
                'title' => $finding['title'],
                'fact' => $finding['fact'],
                'why' => (string) data_get($judgement, 'why.'.$id, $finding['why']),
                'certainty' => $finding['certainty'],
                'evidence_keys' => $finding['evidence_keys'],
                ...$this->responsibility($finding['topic'], $work),
            ];
        });

        $priorities = $items->take(3)->values();
        $count = $priorities->count();
        $strengths = array_column($signals['strengths'], 'id');
        $topics = $findings->map(fn (array $finding): string => $finding['title']);

        return [
            'mode' => ($judgement['mode'] ?? 'deterministic') === 'ai' ? 'ai' : 'deterministic',
            'headline' => $count === 0
                ? 'I found no change worth making right now.'
                : ($count === 1 ? 'One thing is worth doing first.' : 'These '.$count.' things are worth doing first.'),
            'working' => array_slice(array_column($signals['strengths'], 'text'), 0, 3),
            'priorities' => $priorities->all(),
            'also' => $items->slice(3)->pluck('title')->values()->all(),
            'not_now' => collect($notNow)->map(fn (string $reason, string $id): array => ['title' => $topics[$id], 'reason' => $reason])->values()->all(),
            'business' => $judgement['business'] ?? null,
            'journey' => array_map(function (array $stage) use ($findings, $strengths): array {
                $relies = (array) ($stage['relies_on'] ?? []);
                // The status follows from the evidence, never from the model.
                $status = collect($relies)->contains(fn (string $id): bool => $findings->has($id))
                    ? 'Needs attention'
                    : (array_intersect($relies, $strengths) !== [] ? 'Working for you' : 'Not checked');

                return ['question' => $stage['question'], 'status' => $status];
            }, (array) ($judgement['journey'] ?? [])),
            'prepared' => collect((array) ($work['ready'] ?? []))->map(fn (array $row): string => $row['item'].': '.mb_strtolower((string) $row['state']))->values()->all(),
            'next' => $count === 0
                ? 'I would check again later rather than invent work. Ongoing monitoring is not running yet.'
                : 'Start with “'.$priorities[0]['title'].'”: '.lcfirst($priorities[0]['action']),
            'history' => array_map(fn (array $theme): string => 'Older reviews mention '.mb_strtolower($theme['theme']).' (last written '.$theme['last_written'].'). I do not treat this as a current problem.', array_slice($signals['older_complaints'], 0, 2)),
        ];
    }

    /**
     * Who does what next, what the customer must supply and how it is checked.
     * Written here, from what Greplio can do today, never by the model.
     *
     * @param  array<string, mixed>  $work
     * @return array{owner: string, action: string, needs: string|null, measure: string, later: string}
     */
    private function responsibility(string $topic, array $work): array
    {
        $state = fn (string $artifact): string => (string) data_get($work, 'states.'.$artifact.'.state', 'information_needed');
        $replies = (int) ($work['reply_drafts'] ?? 0);
        $row = fn (string $owner, string $action, ?string $needs, string $measure, string $later): array => compact('owner', 'action', 'needs', 'measure', 'later');
        $monitoring = 'Ongoing monitoring is not running yet; a connected profile lets me check it again when you ask.';

        return match ($topic) {
            'unclaimed' => $row('You', 'Claim the profile on Google. Google verifies you directly, so I cannot do this for you.', 'Your verification with Google.', 'Google shows the profile as claimed.', $monitoring),
            'contact_conflict' => $row('You confirm, Greplio prepares', 'Tell me which number customers should call; I set out the correction for you to approve.', 'The correct phone number.', 'Google and your website show a number you have confirmed.', $monitoring),
            'hours' => $row('You confirm, Greplio prepares', 'Connect your Google profile so I can check it first. If hours are missing there too, confirm them once and I set them out for you to publish.', 'Your real opening hours, only if the profile has none.', 'Opening hours show on your public listing.', 'Reminding you to set holiday hours is planned, not available yet.'),
            'contact' => $row('You confirm, Greplio prepares', 'Connect your Google profile so I can check it first. Confirm only what is missing there.', 'The number or website customers should use.', 'The contact details show on your public listing.', $monitoring),
            'unanswered_reviews' => $row(
                $replies > 0 ? 'Prepared by Greplio, you publish' : 'Greplio prepares, you publish',
                $replies > 0
                    ? 'I have drafted '.$replies.' '.($replies === 1 ? 'reply' : 'replies').'. Check them and publish them on Google; I cannot publish them for you yet.'
                    : 'I can draft replies for you to check and publish on Google yourself.',
                'A few minutes to check the wording.',
                'Reviews with an owner reply.',
                'Drafting replies to new reviews as they arrive is planned, not running yet.'),
            'recent_complaint' => $row('You', 'Check with your team whether this still happens. I do not treat one comment as proof.', 'What happens today.', 'Whether newer reviews still mention it.', 'Watching new reviews for it is planned, not running yet.'),
            'rating_gap', 'review_momentum' => $row(
                $state('review_invitation') === 'awaiting_review_link' ? 'Prepared by Greplio, you send' : 'Greplio prepares, you send',
                $state('review_invitation') === 'awaiting_review_link'
                    ? 'A neutral review invitation is ready. Add your Google review link and send it to every customer, whatever their visit was like.'
                    : 'I can prepare a neutral review invitation that you send to every customer, whatever their visit was like.',
                'Your Google review link.',
                'New reviews and your rating at the next check.',
                'Sending invitations for you is planned, not available yet.'),
            'visibility' => $row('Greplio measures', 'I measured this once. Complete, accurate details are what I can improve; no position is promised.', null, 'The same searches measured again from the same points.', 'Regular re-measurement is not running yet.'),
            'photos' => $row(
                $state('photo_shot_list') === 'ready_for_owner' ? 'Prepared by Greplio, you take them' : 'You',
                $state('photo_shot_list') === 'ready_for_owner'
                    ? 'A short shot list is ready. Take the photos that apply to you and add them to your profile.'
                    : 'Add a few real photos of your premises and what you offer.',
                'A few real photos.',
                'Public photos on your listing.',
                'Photo reminders are planned, not available yet.'),
            'description' => $state('description') === 'ready_for_approval'
                ? $row('Prepared by Greplio, you publish', 'A description draft is ready. Approve the wording and publish it on Google yourself.', 'Your approval.', 'The description shows on your listing.', 'Publishing from Greplio is not available yet.')
                : $row('You confirm, Greplio drafts', 'Tell me what you offer and I draft the description for your approval.', 'A few facts about what you offer.', 'The description shows on your listing.', 'Publishing from Greplio is not available yet.'),
            'services' => $row('You confirm, Greplio drafts', 'Confirm which services you actually offer and I write the list for your approval.', 'Your list of current services.', 'Services listed on your profile.', 'Publishing from Greplio is not available yet.'),
            default => $row('You confirm, Greplio prepares', 'Confirm the facts and I prepare the exact change for your approval.', 'A short confirmation.', 'The change shows on your profile.', 'Publishing from Greplio is not available yet.'),
        };
    }

    /**
     * Model wording is used only when it states no number and claims no
     * outcome, completed work or confirmed absence. Anything else falls back to
     * the wording written in code.
     *
     * @param  array<int, string>  $rejected
     */
    private function safe(string $text, int $max, ?string $certainty, array &$rejected): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return null;
        }

        $unsafe = mb_strlen($text) > $max
            || preg_match('/\d|%/u', $text) === 1
            || preg_match('/\b(guarantee\w*|lost|losing|boost\w*|automatically|direct competitors?|penali[sz]\w*)\b/iu', $text) === 1
            || preg_match('/\b(will|would)\b[^.]{0,30}\b(rank|increase|bring|attract|lose|drive|get more)\w*/iu', $text) === 1
            || preg_match('/\brank(s|ing|ed)?\b[^.]{0,20}\b(higher|better)\b|\b(higher|better)\s+rank/iu', $text) === 1
            || preg_match('/\b(i|we)(\s+have|[’\']ve)?\s+(already\s+)?(published|posted|updated|fixed|replied|added|claimed|monitor\w*)\b/iu', $text) === 1
            // Data that was not returned is never reported as missing on Google.
            || ($certainty === 'not_shown' && preg_match('/\b(has no|have no|does not have|doesn[’\']t have|is missing|are missing|missing from)\b/iu', $text) === 1)
            || ReviewPolicyGuard::anyViolation([$text]);

        if ($unsafe) {
            $rejected[] = $text;

            return null;
        }

        return $text;
    }
}
