<?php

namespace App\Services\Greplio;

use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class ReputationTaskService
{
    public function __construct(
        private IndustryOnboardingPackService $industryOnboardingPackService,
        private LocationAccessService $locationAccessService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     */
    public function createForLocation(Tenant $tenant, Location $location, array $data, ?User $actor = null): ReputationTask
    {
        $this->ensureLocationBelongsToTenant($tenant, $location);
        $this->ensureActorCanManageLocation($tenant, $location, $actor);
        $this->ensureAssignedUserCanBeAssigned($tenant, $location, $data['assigned_to_user_id'] ?? null, $actor);

        return ReputationTask::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'task_type' => $data['task_type'],
            'status' => $data['status'] ?? ReputationTaskStatus::OPEN,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'due_at' => $data['due_at'] ?? null,
            'assigned_to_user_id' => $data['assigned_to_user_id'] ?? null,
            'proof_upload_path' => $data['proof_upload_path'] ?? null,
            'completion_note' => $data['completion_note'] ?? null,
            'reopen_note' => $data['reopen_note'] ?? null,
            'recurrence' => $data['recurrence'] ?? null,
            'source' => $data['source'] ?? 'manual',
            'source_key' => $data['source_key'] ?? null,
            'metadata' => $data['metadata'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     */
    public function updateTask(Tenant $tenant, ReputationTask $task, array $data, ?User $actor = null): ReputationTask
    {
        $this->ensureTaskBelongsToTenant($tenant, $task);
        $location = Location::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($data['location_id'] ?? $task->location_id);

        $this->ensureActorCanManageLocation($tenant, $location, $actor);
        $this->ensureAssignedUserCanBeAssigned($tenant, $location, $data['assigned_to_user_id'] ?? null, $actor);

        $task->update([
            'location_id' => $location->id,
            'task_type' => $data['task_type'] ?? $task->task_type,
            'status' => $data['status'] ?? $task->status,
            'title' => $data['title'] ?? $task->title,
            'description' => $data['description'] ?? $task->description,
            'due_at' => $data['due_at'] ?? $task->due_at,
            'completed_at' => $data['completed_at'] ?? $task->completed_at,
            'assigned_to_user_id' => $data['assigned_to_user_id'] ?? null,
            'proof_upload_path' => $data['proof_upload_path'] ?? $task->proof_upload_path,
            'completion_note' => $data['completion_note'] ?? $task->completion_note,
            'reopen_note' => $data['reopen_note'] ?? $task->reopen_note,
            'recurrence' => $data['recurrence'] ?? $task->recurrence,
            'source' => $data['source'] ?? $task->source,
            'source_key' => $data['source_key'] ?? $task->source_key,
            'metadata' => $data['metadata'] ?? $task->metadata,
        ]);

        return $task->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function markComplete(Tenant $tenant, ReputationTask $task, ?string $proofUploadPath = null, ?User $actor = null, ?string $completionNote = null): ReputationTask
    {
        $this->ensureTaskBelongsToTenant($tenant, $task);
        $this->ensureActorCanManageLocation($tenant, $task->location, $actor);

        $task->update([
            'status' => ReputationTaskStatus::COMPLETED,
            'completed_at' => now(),
            'completed_by_user_id' => $actor?->id,
            'proof_upload_path' => $proofUploadPath ?? $task->proof_upload_path,
            'completion_note' => $completionNote ?? $task->completion_note,
        ]);

        return $task->refresh();
    }

    /**
     * Step 37B — when the canonical manager item settles (a reply is published,
     * a customer issue is resolved), the assignment is done. The canonical
     * system owns the truth; the task only follows it.
     */
    public function closeTasksForSettledSource(Tenant $tenant, string $source, string $sourceKey, string $note, bool $matchKeyPrefix = false): int
    {
        $tasks = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('source', $source)
            ->when(
                $matchKeyPrefix,
                fn ($query) => $query->where('source_key', 'like', $sourceKey.'%'),
                fn ($query) => $query->where('source_key', $sourceKey),
            )
            ->whereNotIn('status', [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED])
            ->get();

        foreach ($tasks as $task) {
            $task->update([
                'status' => ReputationTaskStatus::COMPLETED,
                'completed_at' => now(),
                'completion_note' => $note,
                'completion_evidence_type' => 'canonical_source_settled',
            ]);
        }

        return $tasks->count();
    }

    /**
     * @throws AuthorizationException
     */
    public function reopen(Tenant $tenant, ReputationTask $task, ?User $actor = null, ?string $reopenNote = null): ReputationTask
    {
        $this->ensureTaskBelongsToTenant($tenant, $task);
        $this->ensureActorCanManageLocation($tenant, $task->location, $actor);

        $task->update([
            'status' => ReputationTaskStatus::OPEN,
            'completed_at' => null,
            'completed_by_user_id' => null,
            'reopened_at' => now(),
            'reopened_by_user_id' => $actor?->id,
            'reopen_note' => $reopenNote ?? $task->reopen_note,
        ]);

        return $task->refresh();
    }

    /**
     * @throws AuthorizationException
     */
    public function markSkipped(Tenant $tenant, ReputationTask $task): ReputationTask
    {
        $this->ensureTaskBelongsToTenant($tenant, $task);

        $task->update([
            'status' => ReputationTaskStatus::SKIPPED,
            'completed_at' => null,
        ]);

        return $task->refresh();
    }

    public function detectOverdueTasks(Tenant $tenant): int
    {
        return ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', [
                ReputationTaskStatus::OPEN,
                ReputationTaskStatus::IN_PROGRESS,
            ])
            ->whereNotNull('due_at')
            ->where('due_at', '<', now())
            ->update([
                'status' => ReputationTaskStatus::OVERDUE,
            ]);
    }

    /**
     * @return Collection<int, ReputationTask>
     *
     * @throws AuthorizationException
     */
    public function createRecommendedTasksForLocation(Tenant $tenant, Location $location): Collection
    {
        $this->ensureLocationBelongsToTenant($tenant, $location);

        return DB::transaction(function () use ($tenant, $location): Collection {
            $tasks = new Collection;

            if ($this->hasUnansweredReviews($tenant, $location)) {
                $tasks->push($this->firstOrCreateRecommendedTask($tenant, $location, [
                    'task_type' => ReputationTaskType::REPLY_TO_REVIEWS,
                    'title' => 'Reply to unanswered reviews',
                    'description' => 'Review and respond to recent unanswered customer reviews.',
                    'source' => 'review_sync',
                    'source_key' => 'recommended:reply_to_reviews',
                    'metadata' => [
                        'condition' => 'unanswered_reviews',
                    ],
                ]));
            }

            if ($this->hasOpenRiskAlerts($tenant, $location)) {
                $tasks->push($this->firstOrCreateRecommendedTask($tenant, $location, [
                    'task_type' => ReputationTaskType::REVIEW_RISK_ALERTS,
                    'title' => 'Review open risk alerts',
                    'description' => 'Review open reputation risk alerts and decide next steps.',
                    'source' => 'scorecard',
                    'source_key' => 'recommended:review_risk_alerts',
                    'metadata' => [
                        'condition' => 'open_risk_alerts',
                    ],
                ]));
            }

            foreach ($this->profileSnapshotTaskRecommendations($tenant, $location) as $taskData) {
                $tasks->push($this->firstOrCreateRecommendedTask($tenant, $location, $taskData));
            }

            return $tasks;
        });
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function defaultTaskTemplatesForTenant(Tenant $tenant): array
    {
        return $this->industryOnboardingPackService->defaultTaskTemplatesForTenant($tenant);
    }

    /**
     * @throws AuthorizationException
     */
    private function ensureLocationBelongsToTenant(Tenant $tenant, Location $location): void
    {
        if ($location->tenant_id !== $tenant->id) {
            throw new AuthorizationException('You are not authorized to manage reputation tasks for this location.');
        }
    }

    /**
     * @throws AuthorizationException
     */
    private function ensureTaskBelongsToTenant(Tenant $tenant, ReputationTask $task): void
    {
        $task->loadMissing('location');

        if ($task->tenant_id !== $tenant->id || $task->location->tenant_id !== $tenant->id) {
            throw new AuthorizationException('You are not authorized to manage this reputation task.');
        }
    }

    /**
     * @throws AuthorizationException
     */
    private function ensureActorCanManageLocation(Tenant $tenant, Location $location, ?User $actor): void
    {
        if ($actor === null) {
            return;
        }

        if (! $this->locationAccessService->canAccessLocation($actor, $tenant, $location)) {
            throw new AuthorizationException('You are not authorized to manage reputation tasks for this location.');
        }
    }

    /**
     * @throws AuthorizationException
     */
    private function ensureAssignedUserCanBeAssigned(Tenant $tenant, Location $location, mixed $assignedToUserId, ?User $actor): void
    {
        if ($assignedToUserId === null) {
            return;
        }

        $user = User::query()->find($assignedToUserId);

        if ($user === null || ! $user->canAccessTenant($tenant)) {
            throw new AuthorizationException('You are not authorized to assign this reputation task to that user.');
        }

        if ($actor !== null
            && ! $this->locationAccessService->canViewAllLocations($actor, $tenant)
            && ! $this->locationAccessService->canAccessLocation($user, $tenant, $location)) {
            throw new AuthorizationException('The assigned user cannot access this task location.');
        }
    }

    private function hasUnansweredReviews(Tenant $tenant, Location $location): bool
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('is_answered', false)
            ->exists();
    }

    private function hasOpenRiskAlerts(Tenant $tenant, Location $location): bool
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->exists();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function profileSnapshotTaskRecommendations(Tenant $tenant, Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $recommendations = [];

        if ($snapshot === null || blank($snapshot->website)) {
            $recommendations[] = [
                'task_type' => ReputationTaskType::UPDATE_GOOGLE_PROFILE,
                'title' => 'Add website to business profile',
                'description' => 'Add or verify the public website on the business profile.',
                'source' => 'business_profile_snapshot',
                'source_key' => 'recommended:business_profile:missing_website',
                'metadata' => [
                    'condition' => 'missing_website',
                ],
            ];
        }

        if ($snapshot === null || blank($snapshot->phone)) {
            $recommendations[] = [
                'task_type' => ReputationTaskType::UPDATE_GOOGLE_PROFILE,
                'title' => 'Add phone number to business profile',
                'description' => 'Add or verify the public phone number on the business profile.',
                'source' => 'business_profile_snapshot',
                'source_key' => 'recommended:business_profile:missing_phone',
                'metadata' => [
                    'condition' => 'missing_phone',
                ],
            ];
        }

        if ($snapshot === null || blank($snapshot->work_hours)) {
            $recommendations[] = [
                'task_type' => ReputationTaskType::CONFIRM_BUSINESS_HOURS,
                'title' => 'Confirm business profile hours',
                'description' => 'Add or verify public opening hours on the business profile.',
                'source' => 'business_profile_snapshot',
                'source_key' => 'recommended:business_profile:missing_hours',
                'metadata' => [
                    'condition' => 'missing_hours',
                ],
            ];
        }

        if ($snapshot === null || ($snapshot->total_photos ?? 0) < 5) {
            $recommendations[] = [
                'task_type' => ReputationTaskType::UPLOAD_GOOGLE_PHOTOS,
                'title' => 'Upload more business profile photos',
                'description' => 'Add fresh photos to improve profile completeness.',
                'source' => 'business_profile_snapshot',
                'source_key' => 'recommended:business_profile:low_photo_count',
                'metadata' => [
                    'condition' => 'low_photo_count',
                    'photo_count' => $snapshot?->total_photos,
                ],
            ];
        }

        if ($snapshot === null || $snapshot->synced_at === null || $snapshot->synced_at->lt(now()->subDays(14))) {
            $recommendations[] = [
                'task_type' => ReputationTaskType::UPDATE_GOOGLE_PROFILE,
                'title' => 'Refresh business profile snapshot',
                'description' => 'Run a fresh business profile sync and review public profile data.',
                'source' => 'business_profile_snapshot',
                'source_key' => 'recommended:business_profile:stale_snapshot',
                'metadata' => [
                    'condition' => 'stale_profile_snapshot',
                    'synced_at' => $snapshot?->synced_at?->toISOString(),
                ],
            ];
        }

        return $recommendations;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function firstOrCreateRecommendedTask(Tenant $tenant, Location $location, array $data): ReputationTask
    {
        return ReputationTask::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source_key' => $data['source_key'],
        ], [
            'task_type' => $data['task_type'],
            'status' => ReputationTaskStatus::OPEN,
            'title' => $data['title'],
            'description' => $data['description'],
            'source' => $data['source'],
            'metadata' => $data['metadata'],
        ]);
    }
}
