<?php

namespace App\Services\Greplio\Tasks;

use App\Constants\ReputationTaskType;
use App\Constants\ReviewReplyApprovalStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\ReputationTask;
use App\Models\ReviewReplyApproval;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;

/**
 * Step 37B — Staff Tasks is an accountability layer, never a second source of
 * business truth. This service resolves, deterministically and from stored
 * facts only, which canonical manager item a task points at and whether that
 * item is still open.
 */
class ReputationTaskCanonicalSource
{
    public const STATE_OPEN = 'open';

    public const STATE_CLOSED = 'closed';

    public const STATE_UNKNOWN = 'unknown';

    /**
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    public function resolve(ReputationTask $task): array
    {
        $tenant = $task->tenant;

        if ($tenant === null) {
            return $this->result(__('Source'), null, self::STATE_UNKNOWN, __('No workspace is attached to this task.'));
        }

        return match ($task->source) {
            'review_reply_draft' => $this->fromDraft($tenant, $task),
            'review_risk_alert' => $this->fromRiskAlert($tenant, $task),
            'business_issue' => $this->fromBusinessIssue($tenant, $task),
            'business_profile_snapshot' => $this->fromProfileCondition($tenant, $task),
            'review_sync', 'scorecard' => $this->fromRecommendedTask($tenant, $task),
            'review_reply_approval' => $this->fromApproval($tenant, $task),
            default => $this->result(__('Staff Tasks'), null, self::STATE_UNKNOWN, null),
        };
    }

    /**
     * The canonical manager a task belongs to, used for the customer action.
     */
    public function canonicalUrl(ReputationTask $task): ?string
    {
        return $this->resolve($task)['url'];
    }

    public function isActionable(ReputationTask $task): bool
    {
        return $this->resolve($task)['state'] === self::STATE_OPEN;
    }

    /**
     * @return array<int, int>
     */
    public function staleTaskIds(Tenant $tenant): array
    {
        $open = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotIn('status', ['completed', 'skipped'])
            ->get();

        if ($open->isEmpty()) {
            return [];
        }

        $draftIds = $this->sourceIdsFor($open, 'review_reply_draft');
        $alertIds = $this->sourceIdsFor($open, 'review_risk_alert');
        $issueIds = $this->sourceIdsFor($open, 'business_issue');

        /** @var array<int, string> $draftStates */
        $draftStates = $draftIds === []
            ? []
            : ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->whereIn('id', $draftIds)->pluck('status', 'id')->all();
        /** @var array<int, string> $alertStates */
        $alertStates = $alertIds === []
            ? []
            : ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->whereIn('id', $alertIds)->pluck('status', 'id')->all();
        /** @var array<int, string> $issueStates */
        $issueStates = $issueIds === []
            ? []
            : BusinessIssue::query()->where('tenant_id', $tenant->id)->whereIn('id', $issueIds)
                ->select(['id', 'status', 'resolved_at'])
                ->get()
                ->mapWithKeys(fn (BusinessIssue $issue): array => [
                    (int) $issue->getKey() => $issue->resolved_at === null ? (string) $issue->status : 'resolved',
                ])
                ->all();

        $profileStates = $this->profileConditionStates($tenant, $open->where('source', 'business_profile_snapshot'));

        $stale = [];

        foreach ($open as $task) {
            $key = (int) $task->getKey();
            $sourceId = $this->sourceId($task);
            $settled = false;

            switch ($task->source) {
                case 'review_reply_draft':
                    $status = $sourceId === null ? null : ($draftStates[$sourceId] ?? null);
                    $settled = $status === null || in_array($status, [
                        ReviewReplyDraftStatus::APPROVED,
                        ReviewReplyDraftStatus::REJECTED,
                        ReviewReplyDraftStatus::ARCHIVED,
                    ], true);
                    break;
                case 'review_risk_alert':
                    $status = $sourceId === null ? null : ($alertStates[$sourceId] ?? null);
                    $settled = $status === null || $status !== ReviewRiskAlertStatus::OPEN;
                    break;
                case 'business_issue':
                    $status = $sourceId === null ? null : ($issueStates[$sourceId] ?? null);
                    $settled = $status === null || in_array($status, ['resolved', 'closed', 'verified_fixed', 'dismissed'], true);
                    break;
                case 'business_profile_snapshot':
                    $condition = (string) ($task->metadata['condition'] ?? $this->conditionFromKey((string) $task->source_key));
                    $stillOpen = $profileStates[(int) $task->location_id][$condition] ?? null;
                    $settled = $stillOpen === false;
                    break;
                default:
                    $settled = false;
            }

            if ($settled) {
                $stale[] = $key;
            }
        }

        return $stale;
    }

    /**
     * @param  iterable<int, ReputationTask>  $tasks
     * @return array<int, int>
     */
    private function sourceIdsFor(iterable $tasks, string $source): array
    {
        $ids = [];

        foreach ($tasks as $task) {
            if ($task->source !== $source) {
                continue;
            }

            $id = $this->sourceId($task);

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * location id => condition => still true in the newest verified snapshot.
     *
     * @param  iterable<int, ReputationTask>  $tasks
     * @return array<int, array<string, bool>>
     */
    private function profileConditionStates(Tenant $tenant, iterable $tasks): array
    {
        $locationIds = [];

        foreach ($tasks as $task) {
            $locationIds[] = (int) $task->location_id;
        }

        if ($locationIds === []) {
            return [];
        }

        $states = [];

        foreach (array_unique($locationIds) as $locationId) {
            $snapshot = BusinessProfileSnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $locationId)
                ->latest('synced_at')
                ->first();

            if ($snapshot === null) {
                continue;
            }

            $states[$locationId] = [
                'missing_website' => blank($snapshot->website),
                'missing_phone' => blank($snapshot->phone),
                'missing_hours' => blank($snapshot->work_hours),
                'low_photo_count' => (int) ($snapshot->total_photos ?? 0) < 5,
                'stale_profile_snapshot' => $snapshot->synced_at !== null && $snapshot->synced_at->lt(now()->subDays(14)),
            ];
        }

        return $states;
    }

    /**
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    private function fromDraft(Tenant $tenant, ReputationTask $task): array
    {
        $draftId = $this->sourceId($task);
        $draft = $draftId === null
            ? null
            : ReviewReplyDraft::query()->where('tenant_id', $tenant->id)->find($draftId);

        if ($draft === null) {
            return $this->result(
                __('Reviews'),
                $this->url(ReviewResource::class, 'index', $tenant),
                self::STATE_CLOSED,
                __('The prepared reply no longer exists.'),
            );
        }

        $settled = in_array($draft->status, [
            ReviewReplyDraftStatus::APPROVED,
            ReviewReplyDraftStatus::REJECTED,
            ReviewReplyDraftStatus::ARCHIVED,
        ], true);

        return $this->result(
            __('Reviews'),
            $this->url(ReviewReplyDraftResource::class, 'view', $tenant, ['record' => $draft->getKey()]),
            $settled ? self::STATE_CLOSED : self::STATE_OPEN,
            $settled ? __('This reply has already been handled.') : null,
        );
    }

    /**
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    private function fromRiskAlert(Tenant $tenant, ReputationTask $task): array
    {
        $alertId = $this->sourceId($task);
        $alert = $alertId === null
            ? null
            : ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->find($alertId);

        if ($alert === null) {
            return $this->result(
                __('Customer Issues'),
                $this->url(CustomerIssueResource::class, 'index', $tenant),
                self::STATE_CLOSED,
                __('The customer issue behind this task is gone.'),
            );
        }

        $open = $alert->status === ReviewRiskAlertStatus::OPEN;

        return $this->result(
            __('Customer Issues'),
            $this->url(ReviewRiskAlertResource::class, 'view', $tenant, ['record' => $alert->getKey()]),
            $open ? self::STATE_OPEN : self::STATE_CLOSED,
            $open ? null : __('This customer issue is already resolved.'),
        );
    }

    /**
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    private function fromBusinessIssue(Tenant $tenant, ReputationTask $task): array
    {
        $issueId = $this->sourceId($task);
        $issue = $issueId === null
            ? null
            : BusinessIssue::query()->where('tenant_id', $tenant->id)->find($issueId);

        if ($issue === null) {
            return $this->result(
                __('Customer Issues'),
                $this->url(CustomerIssueResource::class, 'index', $tenant),
                self::STATE_CLOSED,
                __('The customer issue behind this task is gone.'),
            );
        }

        $open = $issue->resolved_at === null
            && ! in_array((string) $issue->status, ['resolved', 'closed', 'verified_fixed', 'dismissed'], true);

        return $this->result(
            __('Customer Issues'),
            $this->url(CustomerIssueResource::class, 'index', $tenant),
            $open ? self::STATE_OPEN : self::STATE_CLOSED,
            $open ? null : __('This customer issue is already resolved.'),
        );
    }

    /**
     * Google profile recommendations are only actionable while the profile
     * condition they describe is still true in the latest synced snapshot.
     *
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    private function fromProfileCondition(Tenant $tenant, ReputationTask $task): array
    {
        $condition = (string) ($task->metadata['condition'] ?? $this->conditionFromKey((string) $task->source_key));
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $task->location_id)
            ->latest('synced_at')
            ->first();

        $url = $this->url(GoogleProfileHealth::class, null, $tenant);
        $label = __('Google Profile');

        if ($snapshot === null) {
            return $this->result($label, $url, self::STATE_OPEN, null);
        }

        $stillOpen = match ($condition) {
            'missing_website' => blank($snapshot->website),
            'missing_phone' => blank($snapshot->phone),
            'missing_hours' => blank($snapshot->work_hours),
            'low_photo_count' => (int) ($snapshot->total_photos ?? 0) < 5,
            'stale_profile_snapshot' => $snapshot->synced_at === null || $snapshot->synced_at->lt(now()->subDays(14)),
            default => null,
        };

        if ($stillOpen === null) {
            return $this->result($label, $url, self::STATE_UNKNOWN, null);
        }

        return $this->result(
            $label,
            $url,
            $stillOpen ? self::STATE_OPEN : self::STATE_CLOSED,
            $stillOpen ? null : __('Your Google profile no longer shows this problem.'),
        );
    }

    /**
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    private function fromRecommendedTask(Tenant $tenant, ReputationTask $task): array
    {
        return match ($task->task_type) {
            ReputationTaskType::REPLY_TO_REVIEWS => $this->result(
                __('Reviews'),
                $this->url(ReviewResource::class, 'index', $tenant),
                self::STATE_OPEN,
                null,
            ),
            ReputationTaskType::REVIEW_RISK_ALERTS, ReputationTaskType::INVESTIGATE_RECURRING_ISSUE => $this->result(
                __('Customer Issues'),
                $this->url(CustomerIssueResource::class, 'index', $tenant),
                self::STATE_OPEN,
                null,
            ),
            default => $this->result(
                __('Google Profile'),
                $this->url(GoogleProfileHealth::class, null, $tenant),
                self::STATE_OPEN,
                null,
            ),
        };
    }

    private function conditionFromKey(string $sourceKey): string
    {
        $parts = explode(':', $sourceKey);

        return (string) end($parts);
    }

    /**
     * Approval tasks use the key shape "approval-<id>".
     *
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    private function fromApproval(Tenant $tenant, ReputationTask $task): array
    {
        $approvalId = (int) str_replace('approval-', '', (string) $task->source_key);
        $approval = $approvalId === 0
            ? null
            : ReviewReplyApproval::query()->where('tenant_id', $tenant->id)->find($approvalId);

        if ($approval === null) {
            return $this->result(
                __('Reviews'),
                $this->url(ReviewResource::class, 'index', $tenant),
                self::STATE_CLOSED,
                __('This approval request is gone.'),
            );
        }

        $pending = $approval->status === ReviewReplyApprovalStatus::PENDING;

        return $this->result(
            __('Reviews'),
            $this->url(ReviewResource::class, 'index', $tenant),
            $pending ? self::STATE_OPEN : self::STATE_CLOSED,
            $pending ? null : __('This reply was already approved or declined.'),
        );
    }

    private function sourceId(ReputationTask $task): ?int
    {
        if ($task->source_key === null || $task->source_key === '') {
            return null;
        }

        $parts = explode(':', $task->source_key);

        return is_numeric($parts[1] ?? null) ? (int) $parts[1] : null;
    }

    /**
     * @param  class-string  $resource
     * @param  array<string, mixed>  $parameters
     */
    private function url(string $resource, ?string $name, Tenant $tenant, array $parameters = []): ?string
    {
        try {
            return $name === null
                ? $resource::getUrl($parameters, true, 'dashboard', tenant: $tenant)
                : $resource::getUrl($name, $parameters, true, 'dashboard', tenant: $tenant);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{label: string, url: string|null, state: string, reason: string|null}
     */
    private function result(string $label, ?string $url, string $state, ?string $reason): array
    {
        return ['label' => $label, 'url' => $url, 'state' => $state, 'reason' => $reason];
    }
}
