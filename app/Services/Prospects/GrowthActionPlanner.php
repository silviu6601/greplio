<?php

namespace App\Services\Prospects;

use App\Models\AiBrainFeature;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\AiTaskResolver;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The 30-day plan of a public audit. Code decides which actions exist, who does
 * them and what they depend on; AI decides the business-specific order and
 * explains why; code validates that before anything is shown.
 */
class GrowthActionPlanner
{
    public const SOURCE = 'action_plan';

    public const PROMPT_VERSION = 3;

    /** The prepared artifact each action uses, so the plan and the inventory cannot drift apart. */
    public const ARTIFACTS = [
        'description' => 'description', 'replies' => 'review_reply_drafts', 'post' => 'google_post_drafts',
        'photos' => 'photo_shot_list', 'invitation' => 'review_invitation',
    ];

    private const PROMPT = <<<'TXT'
You are planning the next 30 days for one local business's Google Business Profile.
You receive facts and a closed list of eligible actions. Order them for THIS business.

- Use every action ref exactly once, spread over weeks 1-4, at most 3 per week and at least 1 per week when there are 4 or more actions.
- Never place an action in an earlier week than an action it depends on.
- Connecting the Google profile saves the owner work: place it in week 1, before asking for facts it may already hold.
- Follow the order connect, confirm remaining facts, prepare, approve, publish, check.
- Prioritise what helps a customer decide and contact this business: missing facts, reputation, unanswered reviews, verified offerings. Map monitoring is not automatically the most important.
- For each action write "why": one or two plain sentences in English explaining why it has this place for this business, using only the supplied facts.
- Do not invent actions, numbers, offerings or results. Do not say anything is done. Never promise rankings, reviews or revenue.
TXT;

    public function __construct(
        private readonly AiProviderRouter $router,
        private readonly BudgetGuard $aiBudgets,
    ) {}

    /**
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $preparedWork
     * @param  array<string, mixed>  $measurement  current measurement summary
     * @return array<int, array<string, mixed>>
     */
    public function plan(array $business, array $preparedWork, array $measurement): array
    {
        $actions = $this->inventory($business, $preparedWork, $measurement);
        $feature = AiBrainFeature::query()->where('key', 'prospect_intelligence')->first();

        if ($feature === null || ! config('services.ai_brain.enabled', true) || ! config('services.prospect_intelligence.ai_enabled', false)
            // Kept to development until the schedule has been accepted.
            || ! app(SimulatedExecutionGuard::class)->isDevelopmentDeployment()) {
            return $this->weeks($actions, $this->fallbackSchedule($actions), 'deterministic');
        }

        $registry = app(PromptRegistryService::class);
        $prompt = $registry->ensure($feature, 'audit_action_plan', [
            'title' => 'Audit action schedule', 'system_template' => self::PROMPT,
            'user_template' => '{{evidence}}', 'variables' => ['evidence'],
        ]);
        $task = app(AiTaskResolver::class)->resolve('audit_action_plan', $prompt);
        $provider = $task->provider;
        $model = $task->model;
        $reservation = null;

        try {
            $reservation = $this->aiBudgets->reserveOperation($feature, 'audit_action_plan', $provider, is_string($model) ? $model : null, 2500, projectedInputTokens: 2500, operationCap: 0.03);
            $result = $this->router->run(
                $provider,
                is_string($model) ? $model : null,
                [
                    'instructions' => ($parts = $registry->composeParts($prompt, ['evidence' => [
                        'business' => [
                            'name' => $business['business_name'] ?? null,
                            'category' => $business['category'] ?? null,
                            'rating' => $business['rating'] ?? null,
                            'review_count' => $business['review_count'] ?? null,
                        ],
                        'map_measurement' => $measurement['measured'] ?? [],
                        'eligible_actions' => array_values(array_map(fn (array $action): array => [
                            'ref' => $action['ref'], 'title' => $action['title'], 'detail' => $action['detail'], 'depends_on' => $action['depends_on'],
                        ], $actions)),
                    ]]))['system'],
                    'prompt' => $parts['user'],
                ],
                ['schema' => $this->schema(), 'schema_name' => 'audit_action_plan', 'max_output_tokens' => $task->tokens(2500), 'reasoning_effort' => $task->effort('low'), 'timeout' => 90],
            );
            $this->aiBudgets->settleSuccess($reservation, $result);
            $schedule = $this->validated((array) $result->structured, $actions, $this->facts($business, $measurement));

            return $schedule === null
                ? $this->weeks($actions, $this->fallbackSchedule($actions), 'deterministic')
                : $this->weeks($actions, $schedule, 'ai');
        } catch (Throwable $exception) {
            if ($reservation !== null) {
                $this->aiBudgets->settleFailure($reservation, $exception, recordResearch: false);
            }

            Log::info('Action plan AI unavailable; deterministic order used.', ['category' => $exception::class]);

            return $this->weeks($actions, $this->fallbackSchedule($actions), 'deterministic');
        }
    }

    /**
     * The same eligible actions in their default order, with no AI call.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $preparedWork
     * @param  array<string, mixed>  $measurement
     * @return array<int, array<string, mixed>>
     */
    public function deterministicPlan(array $business, array $preparedWork, array $measurement, ?Carbon $asOf = null, int $postDrafts = 0): array
    {
        $actions = $this->inventory($business, $preparedWork, $measurement, $asOf, $postDrafts);

        return $this->weeks($actions, $this->fallbackSchedule($actions), 'deterministic');
    }

    /**
     * A stored plan brought into line with what is prepared now. Its order and
     * reasons are kept; an eligible action it lacks is added to the first week
     * with room, and an action that is no longer eligible is dropped.
     *
     * @param  array<int, array<string, mixed>>  $stored
     * @param  array<string, array<string, mixed>>  $actions
     * @return array<int, array<string, mixed>>
     */
    public function reconcile(array $stored, array $actions): array
    {
        $kept = [];

        foreach ($stored as $week) {
            foreach ((array) ($week['action_refs'] ?? []) as $ref) {
                if (isset($actions[$ref])) {
                    $kept[$ref] = ['week' => (int) $week['week'], 'why' => (string) ($week['benefit'] ?? $actions[$ref]['benefit'])];
                }
            }
        }

        if ($kept === []) {
            return $this->weeks($actions, $this->fallbackSchedule($actions), 'deterministic');
        }

        return $this->weeks($actions, $this->schedule($actions, $kept), (string) ($stored[0]['ordering'] ?? 'deterministic'));
    }

    /**
     * The measured facts an explanation may quote.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $measurement
     */
    public function facts(array $business, array $measurement): string
    {
        return (string) json_encode([$business['rating'] ?? null, $business['review_count'] ?? null, $measurement['measured'] ?? []]);
    }

    /**
     * Eligible actions in default priority order.
     *
     * @param  array<string, mixed>  $business
     * @param  array<string, mixed>  $preparedWork
     * @param  array<string, mixed>  $measurement
     * @return array<string, array<string, mixed>>
     */
    public function inventory(array $business, array $preparedWork, array $measurement, ?Carbon $asOf = null, int $postDrafts = 0): array
    {
        $states = app(PreparedWorkReadiness::class)->artifactStates($preparedWork);
        $actions = [];
        $add = function (string $ref, string $title, string $detail, string $owner, string $requires, string $benefit, array $dependsOn = []) use (&$actions): void {
            $actions[$ref] = [
                'ref' => $ref, 'title' => $title, 'detail' => $detail, 'owner' => $owner, 'requires' => $requires, 'benefit' => $benefit,
                'depends_on' => array_values(array_filter($dependsOn, fn (string $dependency): bool => isset($actions[$dependency]))),
            ];
        };
        $missing = array_keys(array_filter([
            'opening hours' => blank($business['work_hours'] ?? null),
            'phone number' => blank($business['phone'] ?? null),
            'website' => blank($business['website'] ?? null),
        ]));

        // Connecting comes first: what Google already holds need not be typed.
        $add('connect', 'Connect your Google profile', 'Once connected, I can read what your profile already holds, where the connection supports it, so you have fewer questions to answer.', 'You', 'Your Google authorization.', 'Connecting early means less typing for you and advice based on your actual profile.');

        if ($missing !== []) {
            $add('contact_facts', 'Confirm your '.$this->joinNames($missing), 'This public audit did not find your '.$this->joinNames($missing).'. Confirm what connecting does not already answer; you then add the details to your Google profile.', 'You', 'Your answers.', 'Customers need these to visit or contact you.', ['connect']);
        }

        if (blank($business['services'] ?? null)) {
            $add('offerings', 'Confirm what you offer', 'Tell me what you actually serve or sell, so that nothing is described or listed from guesswork.', 'You', 'Your answers.', 'Accurate offerings help customers choose you.', ['connect']);
        }

        if ($states['description']['state'] === 'ready_for_approval') {
            $add('description', 'Approve your description', 'Review the description draft I prepared and publish the approved wording on Google yourself.', 'You approve and publish', 'Your approval of the wording.', 'A clear description explains why to visit.');
        } elseif (blank($business['description'] ?? null)) {
            $add('description', 'Approve a business description', 'Once you confirm the facts, I prepare a description draft for your approval; you publish it on Google.', 'Greplio prepares, you approve and publish', 'Your confirmed facts.', 'A clear description explains why to visit.', ['offerings']);
        }

        $drafts = count((array) data_get($business, 'reviews_activity.reply_drafts.items', []));
        $sample = collect((array) data_get($business, 'reviews_activity.sample', []));

        if ($sample->contains(fn (mixed $row): bool => filled(data_get($row, 'text')) && blank(data_get($row, 'owner_answer') ?? data_get($row, 'owner_reply')))) {
            $add('replies', 'Reply to reviews', $drafts > 0
                ? 'Edit and publish the '.$drafts.' reply drafts in this report, then answer newer reviews as they arrive.'
                : 'Answer written reviews that have no owner reply, newest first.', 'You', 'Your edits and publishing on Google.', 'Visitors read how a business responds.');
        }

        $asOf ??= Carbon::now();
        $complaints = collect(app(ReviewThemeService::class)->judge((array) data_get($business, 'reviews_activity.themes', []), $asOf)['themes'])
            ->filter(fn (array $theme): bool => ($theme['sentiment'] ?? '') === 'complaint' && ! $theme['safeguard'])
            ->sortByDesc('latest_date')
            ->take(2);

        if ($complaints->isNotEmpty()) {
            $add('complaints', 'Check past complaints', 'Check whether these still happen before changing anything: '.$complaints->map(fn (array $theme): string => mb_strtolower((string) $theme['theme']).' (last mentioned '.Carbon::parse($theme['latest_date'])->format('M Y').')')->implode('; ').'.', 'You', 'A look at current service.', 'You fix real problems and ignore outdated ones.');
        }

        if ($states['photo_shot_list']['state'] === 'ready_for_owner') {
            $add('photos', 'Add current photos', 'Take the photos on the prepared shot list that apply to you and add them to your Google profile yourself.', 'You', 'Your own authentic photos.', 'Recent photos show customers what to expect.');
        }

        if ($states['review_invitation']['state'] === 'awaiting_review_link') {
            $add('invitation', 'Invite honest reviews', 'Copy your review link from your Google profile (“Ask for reviews”), add it to the prepared invitation and send it to every eligible customer, whatever their visit was like.', 'You', 'Your review link.', 'Recent reviews reflect the business as it is now.');
        }

        if ($postDrafts > 0) {
            $add('post', 'Publish your first Google post', 'Check the post draft in this report, confirm that what it says is still true, add your own photo and publish it on Google yourself.', 'You', 'Your confirmation and a photo.', 'A current post shows customers the business is active.');
        }

        if (($measurement['measured'] ?? []) !== []) {
            $add('measure_again', 'Measure again after your changes', 'Once the changes above are published, repeat the same measurement (same search, area, Google language, device and depth) so the positions can be compared. Ranking monitoring is not running yet.', 'You, with Greplio', 'Published changes and a new audit.', 'You see what changed without assuming why.', array_keys($actions));
        }

        return $actions;
    }

    /**
     * @param  array<string, array<string, mixed>>  $actions
     * @return array<string, array{week: int, why: string}>
     */
    private function fallbackSchedule(array $actions): array
    {
        return $this->schedule($actions, []);
    }

    /**
     * Facts and connection first, then what depends on them, then what is
     * measured after changes are live. At most three actions a week.
     *
     * @param  array<string, array<string, mixed>>  $actions
     * @param  array<string, array{week: int, why: string}>  $fixed
     * @return array<string, array{week: int, why: string}>
     */
    private function schedule(array $actions, array $fixed): array
    {
        $preferred = ['connect' => 1, 'contact_facts' => 1, 'offerings' => 1, 'invitation' => 1, 'description' => 2, 'replies' => 2, 'complaints' => 2, 'post' => 2, 'photos' => 3, 'measure_again' => 4];
        $schedule = $fixed;

        foreach (array_keys($actions) as $ref) {
            if (isset($schedule[$ref])) {
                continue;
            }

            $earliest = 1;

            foreach ($actions[$ref]['depends_on'] as $dependency) {
                $earliest = max($earliest, $schedule[$dependency]['week'] ?? 1);
            }

            $counts = array_count_values(array_column($schedule, 'week'));
            $from = max($earliest, $preferred[$ref] ?? 3);
            // Later weeks first, then an earlier one that still respects dependencies.
            $options = array_filter([...range(min(4, $from), 4), ...range(min(4, $from), $earliest)], fn (int $week): bool => ($counts[$week] ?? 0) < 3);
            $schedule[$ref] = ['week' => (int) (reset($options) ?: 4), 'why' => $actions[$ref]['benefit']];
        }

        // Kept in the inventory's order within each week.
        $ordered = [];

        foreach (array_keys($actions) as $ref) {
            $ordered[$ref] = $schedule[$ref];
        }

        return $ordered;
    }

    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, array<string, mixed>>  $actions
     * @return array<string, array{week: int, why: string}>|null
     */
    public function validated(array $output, array $actions, string $facts = ''): ?array
    {
        $rows = (array) ($output['actions'] ?? []);
        $supplied = implode(' ', array_column($actions, 'detail')).' '.$facts;
        $schedule = [];

        foreach ($rows as $row) {
            $ref = (string) ($row['ref'] ?? '');
            $week = (int) ($row['week'] ?? 0);
            $why = trim((string) ($row['why'] ?? ''));
            preg_match_all('/\d+/', $this->digits($why), $numbers);

            if (! isset($actions[$ref]) || isset($schedule[$ref]) || $week < 1 || $week > 4
                || $why === '' || mb_strlen($why) > 320
                || array_filter($numbers[0], fn (string $number): bool => ! str_contains($supplied, $number)) !== []
                || preg_match('/guarantee|\brank(?:ing)?s? (?:higher|first|#)|will (?:increase|boost|double)|\b(?:i|we) (?:have )?(?:published|updated|fixed|replied)\b|has been (?:published|updated|fixed)/iu', $why) === 1
                || ReviewPolicyGuard::violates($why)) {
                return null;
            }

            $schedule[$ref] = ['week' => $week, 'why' => $why];
        }

        if (count($schedule) !== count($actions)) {
            return null;
        }

        foreach ($actions as $ref => $action) {
            foreach ($action['depends_on'] as $dependency) {
                if ($schedule[$dependency]['week'] > $schedule[$ref]['week']) {
                    return null;
                }
            }
        }

        foreach (array_count_values(array_column($schedule, 'week')) as $count) {
            if ($count > 3) {
                return null;
            }
        }

        return $schedule;
    }

    /**
     * Spelled-out counts are checked like digits, so a count cannot be invented
     * in words.
     */
    private function digits(string $text): string
    {
        return (string) preg_replace_callback(
            '/\b(two|three|four|five|six|seven|eight|nine|ten)\b/iu',
            fn (array $match): string => (string) (array_search(strtolower($match[1]), ['two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'], true) + 2),
            $text,
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $actions
     * @param  array<string, array{week: int, why: string}>  $schedule
     * @return array<int, array<string, mixed>>
     */
    private function weeks(array $actions, array $schedule, string $ordering): array
    {
        return collect($schedule)
            ->groupBy('week', preserveKeys: true)
            ->sortKeys()
            ->map(function ($rows, int $week) use ($actions, $ordering): array {
                $chosen = $rows->keys()->map(fn (string $ref): array => $actions[$ref]);

                return [
                    'week' => $week,
                    'title' => $chosen->pluck('title')->implode(' · '),
                    'detail' => $chosen->pluck('detail')->implode(' '),
                    'owner' => $chosen->pluck('owner')->unique()->implode('; '),
                    'benefit' => $rows->pluck('why')->unique()->implode(' '),
                    'requires' => $chosen->pluck('requires')->unique()->implode(' '),
                    'source' => self::SOURCE,
                    'ordering' => $ordering,
                    'action_refs' => $rows->keys()->all(),
                    'actions' => $chosen->map(fn (array $action): array => ['title' => $action['title'], 'detail' => $action['detail'], 'owner' => $action['owner'], 'requires' => $action['requires'], 'artifact' => self::ARTIFACTS[$action['ref']] ?? null])->values()->all(),
                    'prompt_version' => self::PROMPT_VERSION,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['actions'],
            'properties' => [
                'actions' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['ref', 'week', 'why'],
                    'properties' => ['ref' => ['type' => 'string'], 'week' => ['type' => 'integer'], 'why' => ['type' => 'string']],
                ]],
            ],
        ];
    }

    /**
     * @param  array<int, string>  $names
     */
    private function joinNames(array $names): string
    {
        return count($names) < 2 ? implode('', $names) : implode(', ', array_slice($names, 0, -1)).' and '.$names[count($names) - 1];
    }
}
