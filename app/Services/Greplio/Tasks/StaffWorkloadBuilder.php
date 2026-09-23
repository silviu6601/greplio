<?php

namespace App\Services\Greplio\Tasks;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Support\Carbon;

/**
 * Step 37C — Staff Tasks is a workload view, not a row dump.
 *
 * Live assignments roll up per canonical manager + location + owner. Underlying
 * StaffTask records are never changed or deleted; the canonical managers keep
 * owning business truth.
 */
class StaffWorkloadBuilder
{
    public const WORK_REVIEW_REPLIES = 'review_replies';

    public const WORK_CUSTOMER_ISSUES = 'customer_issues';

    public const WORK_GOOGLE_PROFILE = 'google_profile';

    public const WORK_GOOGLE_POSTS = 'google_posts';

    public const WORK_REVIEW_CAMPAIGNS = 'review_campaigns';

    public const WORK_MANUAL = 'manual';

    /**
     * @var array<string, string>
     */
    private const WORK_LABELS = [
        self::WORK_REVIEW_REPLIES => 'Review replies',
        self::WORK_CUSTOMER_ISSUES => 'Customer issues',
        self::WORK_GOOGLE_PROFILE => 'Google Profile',
        self::WORK_GOOGLE_POSTS => 'Google Posts',
        self::WORK_REVIEW_CAMPAIGNS => 'Review campaigns',
        self::WORK_MANUAL => 'Manual task',
    ];

    /**
     * Manager per work type, used for the customer CTA.
     *
     * @var array<string, string>
     */
    private const WORK_MANAGER = [
        self::WORK_REVIEW_REPLIES => 'Reviews',
        self::WORK_CUSTOMER_ISSUES => 'Customer Issues',
        self::WORK_GOOGLE_PROFILE => 'Google Profile Health',
        self::WORK_GOOGLE_POSTS => 'Google Posts',
        self::WORK_REVIEW_CAMPAIGNS => 'Review Requests',
        self::WORK_MANUAL => 'Staff Tasks',
    ];

    public function __construct(
        private readonly ReputationTaskCanonicalSource $canonicalSource,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rows(Tenant $tenant, ?User $user = null): array
    {
        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotIn('status', [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED])
            ->when($user !== null, function ($query) use ($user, $tenant): void {
                $ids = app(LocationAccessService::class)->accessibleLocationIds($user, $tenant);

                if ($ids->isNotEmpty()) {
                    $query->whereIn('location_id', $ids->all());
                }
            })
            ->with('location', 'assignedToUser')
            ->get();

        if ($tasks->isEmpty()) {
            return [];
        }

        $groups = [];
        $manual = [];

        foreach ($tasks as $task) {
            $work = $this->workType($task);

            /* Manual tasks stay individual: they have no canonical manager. */
            if ($work === self::WORK_MANUAL) {
                $manual[] = $this->manualRow($task);

                continue;
            }

            $source = $this->canonicalSource->resolve($task);

            /* Stale work and orphan references never reach the workload. */
            if ($source['state'] !== ReputationTaskCanonicalSource::STATE_OPEN || $source['url'] === null) {
                continue;
            }

            $key = implode('|', [
                $work,
                (string) $task->location_id,
                (string) ($task->assigned_to_user_id ?? 'unassigned'),
            ]);

            $groups[$key]['tasks'][] = $task;
            $groups[$key]['work'] = $work;
            $groups[$key]['location'] = $task->location;
            $groups[$key]['assignee'] = $task->assignedToUser;
            $groups[$key]['url'] = $source['url'];
            $groups[$key]['manager'] = $source['label'];
        }

        $rows = [];

        foreach ($groups as $key => $group) {
            $rows[] = $this->workloadRow($key, $group);
        }

        $rows = array_merge($rows, $manual);

        usort($rows, function (array $a, array $b): int {
            return [$a['priority_rank'], $a['due_sort'], -$a['item_count']]
                <=> [$b['priority_rank'], $b['due_sort'], -$b['item_count']];
        });

        return $rows;
    }

    /**
     * @param  array{tasks: array<int, ReputationTask>, work: string, location: Location|null, assignee: User|null, url: string, manager: string}  $group
     * @return array<string, mixed>
     */
    private function workloadRow(string $key, array $group): array
    {
        /** @var array<int, ReputationTask> $tasks */
        $tasks = $group['tasks'];
        /*
         * Item count uses the canonical identity of the underlying job, so the
         * historical duplicate rows for one Google profile condition never
         * inflate the customer's workload.
         */
        $identities = array_values(array_unique(array_map(
            fn (ReputationTask $task): string => $this->identity($task),
            $tasks,
        )));
        $dueDates = collect($tasks)
            ->map(fn (ReputationTask $task): ?Carbon => $task->due_at !== null ? Carbon::parse((string) $task->due_at) : null)
            ->filter()
            ->sort();
        $priorities = collect($tasks)->map(fn (ReputationTask $task): string => (string) ($task->metadata['priority'] ?? 'normal'));
        $priority = $this->highestPriority($priorities->all());
        $due = $dueDates->first();
        $overdue = $due !== null && $due instanceof Carbon && $due->isPast();

        return [
            'id' => $key,
            'work' => __(self::WORK_LABELS[$group['work']] ?? 'Manual task'),
            'work_key' => $group['work'],
            'location' => $group['location']?->name ?? '—',
            'item_count' => count($identities),
            'assigned_to' => $group['assignee']?->name ?? (string) __('Unassigned'),
            'assignee_id' => $group['assignee'] instanceof User ? $group['assignee']->getKey() : null,
            'due' => $due instanceof Carbon ? $due->format(config('app.datetime_format')) : (string) __('No due date'),
            'due_sort' => $due instanceof Carbon ? $due->timestamp : PHP_INT_MAX,
            'overdue' => $overdue,
            'priority' => __(ucfirst($priority)),
            'priority_rank' => $this->priorityRank($priority),
            'status' => $overdue ? __('Overdue') : __('Open'),
            'manager' => $group['manager'],
            'url' => $group['url'],
            'task_ids' => array_map(fn (ReputationTask $task): int => (int) $task->getKey(), $tasks),
            'identities' => $identities,
        ];
    }

    /**
     * The canonical job a task represents, used to collapse duplicates.
     */
    public function identity(ReputationTask $task): string
    {
        $sourceKey = (string) $task->source_key;
        $parts = explode(':', $sourceKey);

        return match (true) {
            $task->source === 'review_reply_draft' => 'review-reply-draft:'.($parts[1] ?? $task->getKey()),
            $task->source === 'review_risk_alert' => 'review-risk-alert:'.($parts[1] ?? $task->getKey()),
            $task->source === 'business_issue' => 'business-issue:'.($parts[1] ?? $task->getKey()),
            $task->source === 'review_reply_approval' => 'approval:'.str_replace('approval-', '', $sourceKey),
            $task->source === 'business_profile_snapshot' => 'profile:'.(string) ($task->metadata['condition'] ?? end($parts)),
            $task->source === 'scorecard' || $task->source === 'review_sync' => 'recommended:'.$task->task_type,
            default => 'task:'.$task->getKey(),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function manualRow(ReputationTask $task): array
    {
        $priority = (string) ($task->metadata['priority'] ?? 'normal');
        $due = $task->due_at !== null ? Carbon::parse((string) $task->due_at) : null;
        $overdue = $due !== null && $due->isPast();

        return [
            'id' => 'manual|'.$task->getKey(),
            'work' => __(self::WORK_LABELS[self::WORK_MANUAL]),
            'work_key' => self::WORK_MANUAL,
            'location' => $task->location?->name ?? '—',
            'item_count' => 1,
            'assigned_to' => $task->assignedToUser?->getAttribute('name') ?? (string) __('Unassigned'),
            'assignee_id' => $task->assigned_to_user_id,
            'due' => $due !== null ? $due->format(config('app.datetime_format')) : (string) __('No due date'),
            'due_sort' => $due?->timestamp ?? PHP_INT_MAX,
            'overdue' => $overdue,
            'priority' => __(ucfirst($priority)),
            'priority_rank' => $this->priorityRank($priority),
            'status' => match ($task->status) {
                ReputationTaskStatus::OVERDUE => __('Overdue'),
                ReputationTaskStatus::IN_PROGRESS => __('In progress'),
                default => $overdue ? __('Overdue') : __('Open'),
            },
            'manager' => __('Staff Tasks'),
            'url' => null,
            'task_ids' => [(int) $task->getKey()],
            'identities' => ['task:'.$task->getKey()],
        ];
    }

    public function workType(ReputationTask $task): string
    {
        if ($task->source === 'manual' || $task->source === null || $task->source === '') {
            return self::WORK_MANUAL;
        }

        return match ($task->source) {
            'review_reply_draft', 'review_reply_approval', 'review_sync' => self::WORK_REVIEW_REPLIES,
            'review_risk_alert', 'business_issue', 'scorecard' => self::WORK_CUSTOMER_ISSUES,
            'business_profile_snapshot' => self::WORK_GOOGLE_PROFILE,
            default => match ($task->task_type) {
                ReputationTaskType::PUBLISH_GOOGLE_POST => self::WORK_GOOGLE_POSTS,
                ReputationTaskType::SEND_REVIEW_REQUESTS => self::WORK_REVIEW_CAMPAIGNS,
                ReputationTaskType::REPLY_TO_REVIEWS, ReputationTaskType::APPROVE_REPLY_DRAFTS => self::WORK_REVIEW_REPLIES,
                ReputationTaskType::REVIEW_RISK_ALERTS, ReputationTaskType::INVESTIGATE_RECURRING_ISSUE => self::WORK_CUSTOMER_ISSUES,
                ReputationTaskType::CONFIRM_BUSINESS_HOURS, ReputationTaskType::UPLOAD_GOOGLE_PHOTOS, ReputationTaskType::UPDATE_GOOGLE_PROFILE => self::WORK_GOOGLE_PROFILE,
                default => self::WORK_CUSTOMER_ISSUES,
            },
        };
    }

    public function managerLabel(string $work): string
    {
        return (string) __(self::WORK_MANAGER[$work] ?? 'Staff Tasks');
    }

    /**
     * @param  array<int, string>  $priorities
     */
    private function highestPriority(array $priorities): string
    {
        $best = 'normal';

        foreach ($priorities as $priority) {
            if ($this->priorityRank($priority) < $this->priorityRank($best)) {
                $best = $priority;
            }
        }

        return $best;
    }

    private function priorityRank(string $priority): int
    {
        return match ($priority) {
            'critical' => 0,
            'high' => 1,
            'normal' => 2,
            default => 3,
        };
    }
}
