<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueStatus;
use App\Models\CustomerIssue;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Step 38A — the customer-facing business-problem board.
 *
 * Read-only grouping layer over the canonical Customer Issues rows: the primary
 * unit becomes LOCATION + canonical problem identity, while every underlying
 * issue/review row stays intact. No new model, classifier, prompt or recurrence
 * engine — the existing per-review intelligence and workflow state are reused.
 */
class CustomerIssueProblemBoard
{
    public const WINDOW_DAYS = 30;

    public const PATTERN_NEW = 'new';

    public const PATTERN_RECURRING = 'recurring';

    public const PATTERN_INCREASING = 'increasing';

    public const PATTERN_IMPROVING = 'improving';

    public const PATTERN_STILL_HAPPENING = 'still_happening';

    public const PATTERN_NO_RECENT = 'no_recent_recurrence';

    public const PATTERN_WATCHING = 'watching';

    /**
     * Function words ignored when comparing stored recommendations.
     *
     * @var array<int, string>
     */
    private const STOP_WORDS = [
        'about', 'also', 'been', 'both', 'could', 'does', 'doing', 'from', 'have',
        'into', 'make', 'made', 'more', 'most', 'only', 'other', 'over', 'same',
        'should', 'some', 'such', 'than', 'that', 'their', 'them', 'then', 'there',
        'these', 'they', 'this', 'those', 'upon', 'were', 'what', 'when', 'where',
        'which', 'while', 'will', 'with', 'within', 'would', 'your',
    ];

    public function __construct(
        private readonly LocationAccessService $locationAccess,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function groups(Tenant $tenant, ?User $user = null, ?string $state = null): array
    {
        $issues = $this->issues($tenant, $user)->groupBy(fn (CustomerIssue $issue): string => $this->groupKey($issue));

        $groups = [];

        foreach ($issues as $key => $rows) {
            /*
             * Step 38A.1 — non-problems never reach the customer board: they
             * stay in the underlying review/analysis workflow only.
             */
            if (! $this->isCustomerProblem($rows)) {
                continue;
            }

            $group = $this->group((string) $key, $rows);

            if ($state !== null && $group['state'] !== $state) {
                continue;
            }

            $groups[] = $group;
        }

        usort($groups, fn (array $a, array $b): int => [
            $a['state_rank'], -$a['recent_count'], -$a['source_count'], $a['problem'], $a['location_name'],
        ] <=> [
            $b['state_rank'], -$b['recent_count'], -$b['source_count'], $b['problem'], $b['location_name'],
        ]);

        return $groups;
    }

    /**
     * @return array{needs_attention: int, watching: int, resolved: int, all: int}
     */
    public function counts(Tenant $tenant, ?User $user = null): array
    {
        $groups = $this->groups($tenant, $user);

        return [
            'needs_attention' => count(array_filter($groups, fn (array $g): bool => $g['state'] === CustomerIssueStatus::NEEDS_ATTENTION)),
            'watching' => count(array_filter($groups, fn (array $g): bool => $g['state'] === CustomerIssueStatus::WATCHING)),
            'resolved' => count(array_filter($groups, fn (array $g): bool => $g['state'] === CustomerIssueStatus::RESOLVED)),
            'all' => count($groups),
        ];
    }

    /**
     * @return Collection<int, CustomerIssue>
     */
    private function issues(Tenant $tenant, ?User $user): Collection
    {
        return CustomerIssue::query()
            ->where('tenant_id', $tenant->id)
            ->where('customer_issues.status', '!=', CustomerIssueStatus::DISMISSED)
            ->when($user !== null, function ($query) use ($user, $tenant): void {
                $ids = $this->locationAccess->accessibleLocationIds($user, $tenant);

                if ($ids->isNotEmpty()) {
                    $query->whereIn('location_id', $ids->all());
                }
            })
            ->with(['location', 'review', 'analysis'])
            ->get();
    }

    /**
     * Stable, tenant-safe identity: location + canonical problem code (falls back
     * to a normalised theme when a code is missing).
     */
    public function groupKey(CustomerIssue $issue): string
    {
        return $issue->location_id.'|'.$this->problemIdentity($issue);
    }

    public function problemIdentity(CustomerIssue $issue): string
    {
        $code = (string) ($issue->analysis?->primary_issue_code ?? '');

        if ($code !== '') {
            return $code;
        }

        return Str::slug((string) ($issue->analysis?->primary_issue ?? 'customer problem')) ?: 'customer-problem';
    }

    /**
     * @param  Collection<int, CustomerIssue>  $rows
     * @return array<string, mixed>
     */
    private function group(string $key, Collection $rows): array
    {
        /** @var CustomerIssue $first */
        $first = $rows->first();
        $since = now()->subDays(self::WINDOW_DAYS);
        $previousStart = now()->subDays(self::WINDOW_DAYS * 2);

        $occurred = $rows->map(fn (CustomerIssue $issue): ?Carbon => $this->occurredAt($issue))->filter();
        $recentCount = $occurred->filter(fn (Carbon $at): bool => $at->greaterThanOrEqualTo($since))->count();
        $previousCount = $occurred->filter(fn (Carbon $at): bool => $at->lessThan($since) && $at->greaterThanOrEqualTo($previousStart))->count();

        /*
         * Step 38A.1 — only rows a human has left in "needs attention" can lift
         * the group back to needing attention. A row a manager deliberately moved
         * to "watching" is never escalated just because it is recent.
         */
        $attentionOccurred = $rows
            ->filter(fn (CustomerIssue $issue): bool => $issue->status === CustomerIssueStatus::NEEDS_ATTENTION)
            ->map(fn (CustomerIssue $issue): ?Carbon => $this->occurredAt($issue))
            ->filter();
        $recentAttentionCount = $attentionOccurred->filter(fn (Carbon $at): bool => $at->greaterThanOrEqualTo($since))->count();
        $serious = $this->isSerious($rows);

        $state = $this->state($rows, $recentAttentionCount, $serious);
        $pattern = $this->pattern($state, $recentCount, $previousCount, $occurred->count());

        return [
            'group_key' => $key,
            'location_id' => (int) $first->location_id,
            'location_name' => (string) ($first->location?->name ?? '—'),
            'problem' => $this->problemLabel($first),
            'problem_identity' => $this->problemIdentity($first),
            'what_greplio_found' => $this->whatGreplioFound($first, $rows),
            'state' => $state,
            'state_label' => CustomerIssueStatus::label($state),
            'state_rank' => match ($state) {
                CustomerIssueStatus::NEEDS_ATTENTION => 0,
                CustomerIssueStatus::WATCHING => 1,
                default => 2,
            },
            'pattern' => $pattern['key'],
            'pattern_label' => $pattern['label'],
            'pattern_detail' => $pattern['detail'],
            'source_count' => $rows->count(),
            'recent_count' => $recentCount,
            'previous_count' => $previousCount,
            'recent_attention_count' => $recentAttentionCount,
            'serious_one_off' => $serious,
            'source_states' => $rows->groupBy(fn (CustomerIssue $issue): string => (string) $issue->status)
                ->map(fn (Collection $group): int => $group->count())
                ->all(),
            'recommendation' => $this->recommendation($rows),
            'review_ids' => $rows->pluck('review_id')->filter()->unique()->values()->all(),
            'issue_ids' => $rows->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            'evidence' => $this->evidence($rows),
            'last_observed_at' => $occurred->max()?->toIso8601String(),
        ];
    }

    /**
     * Customer-facing problem name: the canonical issue code label when the
     * intelligence provided one, otherwise the analysed theme text.
     */
    private function problemLabel(CustomerIssue $issue): string
    {
        $code = (string) ($issue->analysis?->primary_issue_code ?? '');

        if (CustomerIssueCode::isKnown($code)) {
            return CustomerIssueCode::labels()[$code] ?? __('Customer problem');
        }

        return (string) ($issue->analysis?->primary_issue ?? __('Customer problem'));
    }

    private function occurredAt(CustomerIssue $issue): ?Carbon
    {
        $value = $issue->analysis?->review_occurred_at
            ?? $issue->review?->created_at
            ?? $issue->updated_at;

        return $value !== null ? Carbon::parse((string) $value) : null;
    }

    /**
     * Step 38A.1 — the single deterministic group-state arbiter.
     *
     * It answers one question: does this business problem currently deserve
     * attention, merely monitoring, or nothing at all? Source rows are never
     * mutated — only the group presentation is derived.
     *
     * Rules, in order:
     *  1. no open source row → resolved. "Everyone stopped complaining" is not
     *     proof the business fixed anything, so a group only closes on real
     *     workflow truth (every source row resolved).
     *  2. a source row still in "needs attention" with evidence inside the recent
     *     window → needs attention: something is still happening now. Rows a
     *     manager moved to "watching" never escalate the group on their own.
     *  3. an open problem that is objectively serious → needs attention even as a
     *     single historical incident (see isSerious()).
     *  4. otherwise → watching. This is the stale ordinary one-off: historical
     *     evidence, nothing recent, nothing objectively serious.
     *
     * @param  Collection<int, CustomerIssue>  $rows
     */
    private function state(Collection $rows, int $recentAttentionCount, bool $serious): string
    {
        if (! $rows->contains(fn (CustomerIssue $issue): bool => in_array($issue->status, CustomerIssueStatus::open(), true))) {
            return CustomerIssueStatus::RESOLVED;
        }

        if ($recentAttentionCount > 0 || $serious) {
            return CustomerIssueStatus::NEEDS_ATTENTION;
        }

        return CustomerIssueStatus::WATCHING;
    }

    /**
     * Objective seriousness for the arbiter, reusing canonical intelligence
     * instead of inventing a score:
     *  - the canonical taxonomy marks a small set of categories serious
     *    (safety, discrimination, privacy, accessibility), or
     *  - a still-open source row was analysed as ACT_NOW.
     *
     * @param  Collection<int, CustomerIssue>  $rows
     */
    private function isSerious(Collection $rows): bool
    {
        if (CustomerIssueCode::isSerious($rows->first()?->analysis?->primary_issue_code)) {
            return true;
        }

        return $rows->contains(fn (CustomerIssue $issue): bool => in_array($issue->status, CustomerIssueStatus::open(), true)
            && CustomerIssuePriority::normalize($issue->analysis?->priority) === CustomerIssuePriority::ACT_NOW);
    }

    /**
     * Non-problems stay out of the customer board while remaining in the
     * underlying review/analysis workflow. Two cases are excluded:
     *  - a known classification the taxonomy marks as not a problem
     *    (NO_SPECIFIC_ISSUE), and
     *  - an empty/unknown classification with no usable theme, i.e. the generic
     *    fallback identity.
     *
     * An unrecognised code that still carries a meaningful theme keeps its theme
     * label: hiding a real, described problem would be less truthful than
     * showing it.
     *
     * @param  Collection<int, CustomerIssue>  $rows
     */
    private function isCustomerProblem(Collection $rows): bool
    {
        $first = $rows->first();

        if ($first === null) {
            return false;
        }

        $code = $first->analysis?->primary_issue_code;

        if (CustomerIssueCode::isKnown($code)) {
            return CustomerIssueCode::isCustomerVisibleProblem($code);
        }

        return trim((string) $first->analysis?->primary_issue) !== ''
            && $this->problemIdentity($first) !== 'customer-problem';
    }

    /**
     * @return array{key: string, label: string, detail: string}
     */
    private function pattern(string $state, int $recent, int $previous, int $total): array
    {
        $detail = trans_choice(
            ':count mention in the last :days days|:count mentions in the last :days days',
            $recent,
            ['count' => $recent, 'days' => self::WINDOW_DAYS],
        ).($previous > 0
            ? ' · '.trans_choice(':count in the previous period|:count in the previous period', $previous, ['count' => $previous])
            : '');

        if ($state === CustomerIssueStatus::RESOLVED) {
            return [
                'key' => self::PATTERN_NO_RECENT,
                'label' => __('No recent recurrence'),
                'detail' => $detail,
            ];
        }

        if ($state === CustomerIssueStatus::WATCHING && $recent === 0) {
            return ['key' => self::PATTERN_WATCHING, 'label' => __('Watching'), 'detail' => $detail];
        }

        if ($recent === 0) {
            return ['key' => self::PATTERN_NO_RECENT, 'label' => __('No recent recurrence'), 'detail' => $detail];
        }

        if ($previous === 0 && $total <= 1) {
            return ['key' => self::PATTERN_NEW, 'label' => __('New'), 'detail' => $detail];
        }

        if ($previous === 0) {
            return ['key' => self::PATTERN_RECURRING, 'label' => __('Recurring'), 'detail' => $detail];
        }

        if ($recent > $previous) {
            return ['key' => self::PATTERN_INCREASING, 'label' => __('Increasing'), 'detail' => $detail];
        }

        if ($recent < $previous) {
            return ['key' => self::PATTERN_IMPROVING, 'label' => __('Improving'), 'detail' => $detail];
        }

        return ['key' => self::PATTERN_STILL_HAPPENING, 'label' => __('Still happening'), 'detail' => $detail];
    }

    /**
     * @param  Collection<int, CustomerIssue>  $rows
     */
    private function whatGreplioFound(CustomerIssue $first, Collection $rows): string
    {
        $summary = trim((string) ($first->analysis?->what_happened ?? ''));

        if ($summary === '') {
            $summary = (string) ($first->analysis?->primary_issue ?? __('Repeated customer feedback on this topic.'));
        }

        return $summary;
    }

    /**
     * Step 38A.1 — one recommendation that represents the grouped business
     * problem, not one narrow incident.
     *
     * Every candidate comes from the group's own source rows, so no guidance can
     * be imported from another problem. For a multi-source problem the most
     * representative stored recommendation wins: the one sharing the most
     * vocabulary with its siblings. That stops arbitrary chronology from
     * surfacing a single-incident instruction (for example a dish-specific fix
     * inside the "Wait time" problem). Ties break on recency and then on a stable
     * string comparison, so the outcome is deterministic.
     *
     * A single supported incident keeps its own recommendation, and when no
     * candidate exists the existing safe fallback is used. No new AI is called
     * and no copy is merged or rewritten.
     *
     * @param  Collection<int, CustomerIssue>  $rows
     */
    private function recommendation(Collection $rows): string
    {
        /** @var Collection<int, array{text: string, at: int}> $candidates */
        $candidates = $rows
            ->map(fn (CustomerIssue $issue): array => [
                'text' => trim((string) ($issue->analysis?->recommended_next_step ?? '')),
                'at' => (int) ($this->occurredAt($issue)?->timestamp ?? 0),
            ])
            ->filter(fn (array $candidate): bool => $candidate['text'] !== '')
            ->sortByDesc(fn (array $candidate): int => $candidate['at'])
            ->values();

        if ($candidates->isEmpty()) {
            return (string) __('Review the supporting feedback for this problem.');
        }

        if ($candidates->count() === 1) {
            return $candidates->first()['text'];
        }

        $vocabulary = $candidates->map(fn (array $candidate): array => $this->significantWords($candidate['text']));

        $best = null;

        foreach ($candidates as $index => $candidate) {
            $score = 0;

            foreach ($vocabulary as $otherIndex => $otherWords) {
                if ($otherIndex === $index) {
                    continue;
                }

                $score += count(array_intersect($vocabulary[$index], $otherWords));
            }

            if ($best === null || $score > $best['score']) {
                $best = ['score' => $score, 'text' => $candidate['text']];
            }
        }

        return $best['text'];
    }

    /**
     * Content words used to compare stored recommendations with each other.
     *
     * @return array<int, string>
     */
    private function significantWords(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [];

        $words = array_filter(
            $words,
            fn (string $word): bool => strlen($word) >= 4 && ! in_array($word, self::STOP_WORDS, true),
        );

        return array_values(array_unique($words));
    }

    /**
     * @param  Collection<int, CustomerIssue>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function evidence(Collection $rows): array
    {
        return $rows
            ->sortByDesc(fn (CustomerIssue $issue): int => (int) ($this->occurredAt($issue)?->timestamp ?? 0))
            ->map(function (CustomerIssue $issue): array {
                $review = $issue->review;

                return [
                    'issue_id' => (int) $issue->id,
                    'review_id' => $review?->getKey(),
                    'date' => $this->occurredAt($issue)?->toDateString(),
                    'rating' => $review?->rating,
                    'excerpt' => Str::limit(trim((string) ($review?->text ?? $review?->review_text ?? '')), 180),
                    'reviewer' => $review?->author_name ?? $review?->reviewer_name ?? null,
                    'status' => $issue->status,
                ];
            })
            ->values()
            ->all();
    }
}
