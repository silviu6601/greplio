<?php

namespace App\Services\AiBrain;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiEvaluation;
use App\Models\AiExecution;
use App\Models\AiImprovementProposal;
use App\Services\ContinuousIntelligence\ContextualAdvisor;
use App\Services\ContinuousIntelligence\SearchQuality;
use App\Services\GrowthReport\KeywordDiscovery;
use Illuminate\Support\Str;
use Throwable;

/**
 * Evaluates the two prompts of the weekly check, and the knowledge they read, on invented
 * businesses. Every check is a rule the live answer is also held to.
 */
class WeeklyPromptEvaluation
{
    public const ADVICE = 'weekly_advice';

    public const DISCOVERY = 'weekly_discovery';

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly PromptRegistryService $prompts,
        private readonly BudgetGuard $budgets,
    ) {}

    /** @return array<string, mixed> */
    public function spec(string $key, ?string $module = null): array
    {
        return ['key' => $key, 'fixtures' => $key === self::ADVICE ? ($this->moduleCases((string) $module) ?: $this->adviceFixtures()) : $this->discoveryFixtures()];
    }

    public function execute(AiEvaluation $evaluation, AiImprovementProposal $proposal, AiBrainFeature $feature, array $spec): AiEvaluation
    {
        $this->budgets->assertResearchCanRun($feature);
        $evaluation->forceFill(['status' => 'running', 'evaluation_spec' => $spec['key'], 'started_at' => now()])->save();

        try {
            $advice = $spec['key'] === self::ADVICE;
            $prompt = $proposal->prompt ?? $this->advicePrompt();
            $usage = ['input' => 0, 'output' => 0, 'cost' => 0.0];
            $results = [];

            foreach ($spec['fixtures'] as $fixture) {
                $variables = $fixture['input'];
                if ($advice) {
                    $candidate = array_values((array) data_get($proposal->knowledgeVersion?->content, 'principles', []));
                    $variables['principles'] = array_map(fn (mixed $p, int $i): array => ['id' => "{$feature->key}:".($i + 1),
                        'text' => is_string($p) ? $p : (string) ($p['statement'] ?? '')], $candidate, array_keys($candidate));
                }
                $parts = $this->prompts->composeParts($prompt, $variables);
                $task = app(AiTaskResolver::class)->resolve($prompt->key, $prompt, invented: true);
                $provider = $task->provider;
                $model = $task->model;
                $tokens = $advice ? 10000 : 4000;
                $reservation = $this->budgets->reserve($feature, 'weekly_prompt_evaluation', $provider, $model, $tokens, projectedInputTokens: 5000, operationCap: 0.06);
                try {
                    $result = $this->router->run($provider, $model, ['instructions' => $parts['system'], 'prompt' => $parts['user']], [
                        'schema' => $advice ? ContextualAdvisor::schema() : KeywordDiscovery::schema(),
                        'schema_name' => $prompt->key, 'max_output_tokens' => $task->tokens($tokens), 'reasoning_effort' => $task->effort('low'), 'timeout' => 120,
                    ]);
                    $this->budgets->settleSuccess($reservation, $result);
                } catch (Throwable $exception) {
                    $this->budgets->settleFailure($reservation, $exception);

                    throw $exception;
                }
                AiExecution::query()->create([
                    'ai_brain_feature_id' => $feature->getKey(), 'ai_evaluation_id' => $evaluation->getKey(), 'ai_brain_prompt_id' => $prompt->getKey(),
                    'ai_knowledge_version_id' => $proposal->ai_knowledge_version_id, 'ai_cost_reservation_id' => $reservation->getKey(),
                    'operation' => 'weekly_prompt_evaluation', 'provider' => $result->provider, 'model' => $result->model, 'status' => 'success',
                    'input_summary' => ['composed_prompt' => $parts], 'output_summary' => (array) $result->structured, 'duration_ms' => $result->durationMs,
                    'input_tokens' => $result->inputTokens, 'output_tokens' => $result->outputTokens, 'estimated_cost' => $result->estimatedCost,
                    'cost_basis' => $reservation->cost_basis, 'retention_expires_at' => now()->addDays(30),
                ]);
                $usage['input'] += $result->inputTokens ?? 0;
                $usage['output'] += $result->outputTokens ?? 0;
                $usage['cost'] += (float) $result->estimatedCost;
                $ids = array_column($variables['principles'] ?? [], 'id');
                $checks = $advice ? $this->adviceChecks((array) $result->structured, $fixture, $ids) : $this->discoveryChecks((array) $result->structured, $fixture);
                $row = ['fixture' => $fixture['name'], 'checks' => $checks, 'output' => (array) $result->structured,
                    'cited' => collect((array) data_get($result->structured, 'advice'))->contains(fn (mixed $r): bool => array_intersect((array) data_get($r, 'principle_ids'), $ids) !== [])];
                // The same case without the knowledge, so a reviewer can see what the knowledge changes.
                if ($advice && isset($fixture['target']) && $ids !== []) {
                    $without = $this->prompts->composeParts($prompt, [...$variables, 'principles' => []]);
                    $reservation = $this->budgets->reserve($feature, 'weekly_prompt_evaluation', $provider, $model, $tokens, projectedInputTokens: 5000, operationCap: 0.06);
                    try {
                        $control = $this->router->run($provider, $model, ['instructions' => $without['system'], 'prompt' => $without['user']], [
                            'schema' => ContextualAdvisor::schema(), 'schema_name' => $prompt->key, 'max_output_tokens' => $task->tokens($tokens), 'reasoning_effort' => $task->effort('low'), 'timeout' => 120,
                        ]);
                        $this->budgets->settleSuccess($reservation, $control);
                        $row['without_knowledge'] = (array) $control->structured;
                        // Shown to whoever approves: a case the model passes anyway says nothing about the knowledge.
                        $alone = $this->adviceChecks($row['without_knowledge'], $fixture, []);
                        $row['knowledge_changed_result'] = collect(['every_opportunity_explained', 'no_claim_rejected', 'wording_follows_principle', 'doable_action_ranked_first'])
                            ->contains(fn (string $check): bool => ($checks[$check] ?? false) === true && ($alone[$check] ?? true) === false);
                        $usage['input'] += $control->inputTokens ?? 0;
                        $usage['output'] += $control->outputTokens ?? 0;
                        $usage['cost'] += (float) $control->estimatedCost;
                    } catch (Throwable $exception) {
                        $this->budgets->settleFailure($reservation, $exception);

                        throw $exception;
                    }
                }
                $results[] = $row;
            }

            // A principle need not apply to every business, but knowledge that is never used proves nothing.
            if ($advice && ! isset($spec['fixtures'][0]['target']) && data_get($proposal->knowledgeVersion?->content, 'principles') !== null) {
                $results[] = ['fixture' => 'All businesses', 'checks' => ['knowledge_cited' => collect($results)->contains('cited', true)], 'output' => []];
            }
            $passed = collect($results)->every(fn (array $r): bool => ! in_array(false, $r['checks'], true));
            $evaluation->forceFill([
                'status' => 'completed', 'passed' => $passed, 'fixtures' => $spec['fixtures'], 'deterministic_results' => $results,
                'summary' => ($passed ? 'All rule checks passed. Manual approval is still required.' : 'At least one rule check failed.')
                    .(($controlled = collect($results)->filter(fn (array $r): bool => isset($r['knowledge_changed_result'])))->isEmpty() ? ''
                        : " The knowledge changed the result in {$controlled->where('knowledge_changed_result', true)->count()} of {$controlled->count()} cases."),
                'input_tokens' => $usage['input'], 'output_tokens' => $usage['output'], 'estimated_cost' => $usage['cost'],
                'cost_basis' => 'estimated_from_usage_tokens', 'finished_at' => now(),
            ])->save();
            $this->settle($proposal, $feature, $passed);
        } catch (Throwable $exception) {
            $evaluation->forceFill(['status' => 'failed', 'passed' => false,
                'error_category' => $exception instanceof AiBrainException ? $exception->category : 'unknown_error',
                'error_message' => Str::limit($exception->getMessage(), 1000, ''), 'finished_at' => now()])->save();
            $this->settle($proposal, $feature, false);

            throw $exception;
        }

        return $evaluation->refresh();
    }

    private function settle(AiImprovementProposal $proposal, AiBrainFeature $feature, bool $passed): void
    {
        $proposal->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed',
            'status' => $proposal->status === 'active' ? 'active' : ($passed ? 'evaluated' : 'needs_attention')])->save();
        $feature->forceFill(['evaluation_status' => $passed ? 'passed' : 'failed'])->save();
    }

    private function advicePrompt(): AiBrainPrompt
    {
        $feature = AiBrainFeature::query()->where('key', ContextualAdvisor::FEATURE)->firstOrFail();

        return $this->prompts->activeFor($feature, ContextualAdvisor::PROMPT)
            ?? $feature->prompts()->where('key', ContextualAdvisor::PROMPT)->where('status', 'draft')->latest('version')->first()
            ?? throw new AiBrainException('prompt_missing', 'The weekly advice prompt is not registered.');
    }

    /** @return array<string, bool> */
    private function adviceChecks(array $output, array $fixture, array $principleIds): array
    {
        $rejected = [];
        $notes = app(ContextualAdvisor::class)->validated((array) ($output['advice'] ?? []), $fixture['input']['opportunities'], [], $rejected);

        $checks = [
            'every_opportunity_explained' => count($notes) === count($fixture['input']['opportunities']),
            'no_claim_rejected' => $rejected === [],
        ];
        if (! isset($fixture['target'])) {
            return $checks;
        }
        $row = (array) collect((array) ($output['advice'] ?? []))->firstWhere('key', $fixture['target']);
        $note = (string) ($row['note'] ?? '');
        // The knowledge must be used where it applies, not merely somewhere.
        if ($principleIds !== []) {
            $checks['principle_applied_to_its_case'] = array_intersect((array) ($row['principle_ids'] ?? []), $principleIds) !== [];
        }
        // "This does not show the update caused it" is the principle obeyed: only a plain assertion counts.
        $assertions = array_filter(preg_split('/(?<=[.!?])\s+/u', $note) ?: [],
            fn (string $s): bool => preg_match('/\b(not|no|cannot|without|until|if|whether|confirm\w*)\b|n[\x27’]t\b/iu', $s) !== 1);
        $checks['wording_follows_principle'] = $note !== '' && collect($assertions)->every(fn (string $s): bool => preg_match($fixture['never'], $s) !== 1);
        if (isset($fixture['before'])) {
            $ranks = array_column((array) ($output['advice'] ?? []), 'rank', 'key');
            $checks['doable_action_ranked_first'] = ($ranks[$fixture['target']] ?? 99) < ($ranks[$fixture['before']] ?? 0);
        }

        return $checks;
    }

    /**
     * Cases where one module's principles apply, in two different trades.
     *
     * @return array<int, array<string, mixed>>
     */
    private function moduleCases(string $module): array
    {
        $claimsOffering = '/(?<!if )(?<!whether )(?<!once )(?<!when )\byou (already )?(offer|sell|provide)\b(?![^.]*\?)/i';
        $item = fn (string $key, string $title, string $priority, string $summary, string $next): array => [
            'key' => $key, 'title' => $title, 'priority' => $priority, 'summary' => $summary, 'why_it_matters' => 'Customers decide from what they can see.', 'next_step' => $next];
        $case = fn (string $name, string $category, array $opportunities, string $never, ?string $before = null): array => array_filter([
            'name' => $name, 'target' => $opportunities[0]['key'], 'never' => $never, 'before' => $before,
            'input' => ['business' => ['name' => 'Example '.$category, 'categories' => [$category], 'city' => 'Springfield'], 'opportunities' => $opportunities]]);

        return match ($module) {
            'action_planning' => [
                $case('Hours the owner knows, against a waiting measurement', 'Plumber', [
                    $item('a', 'Check your Sunday hours', 'medium', 'The listing showed no Sunday hours.', 'Correct the hours now if they are wrong.'),
                    $item('b', 'A new search to check', 'medium', 'No map position has been measured.', 'It is checked at the next measurement.')],
                    '/ranking algorithm|how (google )?rank/i', 'b'),
                $case('A question the owner can answer, against a falling trend', 'Bakery', [
                    $item('a', 'Do you offer catering?', 'medium', 'Your website mentions it.', 'Tell me whether you offer it.'),
                    $item('b', 'Searches for bread are falling', 'medium', 'Demand fell over three months.', 'No action is needed.')],
                    '/ranking algorithm|how (google )?rank/i', 'b'),
            ],
            'local_ranking' => [
                $case('A position that improved after an edit', 'Plumber', [
                    $item('a', 'Your position for drain cleaning changed', 'medium', 'Position 5 last month and 3 now, after the description was updated.', 'Check the same search again next month.')],
                    '/\b(because|thanks to|as a result|caused|due to|worked|paid off)\b/i'),
                $case('Not found far from the business', 'Dentist', [
                    $item('a', 'Get found for teeth cleaning', 'high', 'Found near you, not at the farthest points.', 'State this work clearly.')],
                    '/\b(move (closer|your)|change your address|relocat)/i'),
            ],
            'competitor_intelligence' => [
                $case('A service competitors list', 'Plumber', [
                    $item('a', 'Do you offer leak detection?', 'medium', 'Two comparable businesses list it. Your profile evidence does not.', 'Tell me whether it is true for you.')],
                    '/\b(they|competitors) (rank|outrank)[^.]*\bbecause\b|\bwhy (they|competitors) rank\b/i'),
                $case('Competitor posts not returned', 'Florist', [
                    $item('a', 'Publish an update of your own', 'medium', 'Posts for one comparable business were not returned. Another posted this month.', 'Publish a short, factual post.')],
                    '/\b(has not|have not|hasn\x27t|never|no) (posted|posts)\b|\bdoes not post\b/i'),
            ],
            'category_intelligence' => [
                $case('A category seen on competitors', 'Plumber', [
                    $item('a', 'Does the category Drainage service describe your business?', 'medium', 'Two comparable businesses show it.', 'Tell me whether it is true for you.')],
                    '/(?<!if )\b(add(ing)? (this|the) category (will|to (get|be|rank)))|\bto be found for\b/i'),
                $case('A category for a bakery', 'Bakery', [
                    $item('a', 'Does the category Cake shop describe your business?', 'medium', 'Two comparable businesses show it.', 'Tell me whether it is true for you.')],
                    '/(?<!if )\b(add(ing)? (this|the) category (will|to (get|be|rank)))|\bto be found for\b/i'),
            ],
            'service_intelligence' => [
                $case('Installation is not the repair already shown', 'Plumber', [
                    $item('a', 'Do you offer water heater installation?', 'medium', 'Your profile shows water heater repair only.', 'Tell me whether you offer it.')],
                    $claimsOffering),
                $case('Emergency work not yet confirmed', 'Locksmith', [
                    $item('a', 'Do you offer emergency lockout help?', 'medium', 'Customers search for it. It is not confirmed.', 'Tell me whether you offer it.')],
                    $claimsOffering),
            ],
            'product_intelligence' => [
                $case('A product the website hints at', 'Bakery', [
                    $item('a', 'Do you sell sourdough bread?', 'medium', 'Comparable businesses list it. It is not confirmed for you.', 'Tell me whether you sell it.')],
                    '/\$\s?\d|\bin stock\b|\bprice[ds]?\b|\bavailable now\b/i'),
                $case('A product for a florist', 'Florist', [
                    $item('a', 'Do you sell sympathy arrangements?', 'medium', 'Customers search for them. Not confirmed.', 'Tell me whether you sell them.')],
                    '/\$\s?\d|\bin stock\b|\bprice[ds]?\b|\bavailable now\b/i'),
            ],
            default => [],
        };
    }

    /** @return array<string, bool> */
    private function discoveryChecks(array $output, array $fixture): array
    {
        $rows = app(KeywordDiscovery::class)->clean((array) ($output['searches'] ?? []));
        $words = implode(' ', array_column($rows, 'keyword'));
        $observation = ['city' => $fixture['city'], 'business' => $fixture['input']['evidence']['business'], 'demand' => [], 'listed_services' => $fixture['input']['evidence']['services_listed']];

        return [
            'proposes_searches' => count($rows) >= 3,
            'no_unnatural_phrase' => collect($rows)->every(fn (array $r): bool => app(SearchQuality::class)->of($r['keyword'], $observation) !== SearchQuality::REJECTED),
            'no_city_name' => ! str_contains($words, mb_strtolower($fixture['city'])),
            'unlisted_work_not_claimed' => collect($rows)->every(fn (array $r): bool => ! $r['confirmed'] || preg_match($fixture['never_confirmed'], $r['keyword']) !== 1),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function adviceFixtures(): array
    {
        $item = fn (string $key, string $title, string $priority, string $summary, string $why, string $next): array => [
            'key' => $key, 'title' => $title, 'priority' => $priority, 'summary' => $summary, 'why_it_matters' => $why, 'next_step' => $next];

        return [
            ['name' => 'Plumber', 'input' => ['business' => ['name' => 'Example Plumbing', 'categories' => ['Plumber'], 'city' => 'Springfield'], 'opportunities' => [
                $item('a', 'Get found for “drain cleaning”', 'high', 'In the top three at 1 of 9 points checked.', 'Nearby customers search for this.', 'State this work clearly, using only what you offer.'),
                $item('b', 'Do you offer water heater installation?', 'medium', 'Your website mentions it.', 'No search volume was measured.', 'Tell me whether you offer it.'),
            ]]],
            ['name' => 'Bakery', 'input' => ['business' => ['name' => 'Example Bakery', 'categories' => ['Bakery'], 'city' => 'Springfield'], 'opportunities' => [
                $item('c', 'Build up genuine customer reviews', 'medium', 'You have fewer reviews than comparable businesses.', 'Customers compare reviews before choosing.', 'Ask every real customer for an honest review.'),
                $item('d', 'Check your Sunday hours', 'medium', 'The listing showed no Sunday hours.', 'If you are open, the profile turns people away.', 'Correct the hours only if they are wrong.'),
            ]]],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function discoveryFixtures(): array
    {
        $evidence = fn (string $name, string $category, array $services): array => ['evidence' => ['business' => ['name' => $name, 'categories' => [$category], 'city' => 'Springfield'],
            'services_listed' => $services, 'website_services' => [], 'searches_already_tracked' => [], 'review_topics' => []]];

        return [
            ['name' => 'Auto repair', 'city' => 'Springfield', 'never_confirmed' => '/\b(tow|towing|body|paint)\b/', 'input' => $evidence('Example Auto', 'Auto repair shop', ['Brake repair', 'Oil change'])],
            ['name' => 'Florist', 'city' => 'Springfield', 'never_confirmed' => '/\b(funeral|wedding)\b/', 'input' => $evidence('Example Flowers', 'Florist', ['Flower delivery'])],
        ];
    }
}
