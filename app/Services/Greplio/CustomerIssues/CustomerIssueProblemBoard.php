<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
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

        $state = $this->state($rows);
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
     * Deterministic precedence: a group is only "needs attention" when at least
     * one source row is; a group with any watching row is watching; otherwise the
     * group is resolved. Source rows are never re-evaluated by new intelligence.
     *
     * @param  Collection<int, CustomerIssue>  $rows
     */
    private function state(Collection $rows): string
    {
        if ($rows->contains(fn (CustomerIssue $issue): bool => $issue->status === CustomerIssueStatus::NEEDS_ATTENTION)) {
            return CustomerIssueStatus::NEEDS_ATTENTION;
        }

        if ($rows->contains(fn (CustomerIssue $issue): bool => $issue->status === CustomerIssueStatus::WATCHING)) {
            return CustomerIssueStatus::WATCHING;
        }

        return CustomerIssueStatus::RESOLVED;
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
     * One recommendation per problem: the most recent non-empty canonical
     * recommendation among the supporting rows (documented precedence).
     *
     * @param  Collection<int, CustomerIssue>  $rows
     */
    private function recommendation(Collection $rows): string
    {
        $ordered = $rows->sortByDesc(fn (CustomerIssue $issue): int => (int) ($this->occurredAt($issue)?->timestamp ?? 0));

        foreach ($ordered as $issue) {
            $recommendation = trim((string) ($issue->analysis?->recommended_next_step ?? ''));

            if ($recommendation !== '') {
                return $recommendation;
            }
        }

        return (string) __('Review the supporting feedback for this problem.');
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
