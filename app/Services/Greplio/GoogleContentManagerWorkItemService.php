<?php

namespace App\Services\Greplio;

use App\Constants\GoogleContentManagerWorkItemStatus;
use App\Constants\LocationStatus;
use App\Models\GoogleContentManagerWorkItem;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use Illuminate\Support\Carbon;

/**
 * Step 3D.1 — durable Content Manager work memory.
 *
 * Owns the manager-work table: cooldown checks, attempt accounting, outcome
 * classification, rejection suppression, and opportunistic cleanup of stale
 * failures. No AI, no provider transport, no posts — orchestration only.
 */
class GoogleContentManagerWorkItemService
{
    /**
     * Whether a location is inside a failure cooldown window.
     */
    public function cooldownActive(Location $location): bool
    {
        $item = $this->latestOpenItem($location);

        return $item !== null
            && filled($item->next_attempt_at)
            && Carbon::parse($item->next_attempt_at)->isFuture();
    }

    /**
     * Latest open (unresolved failure / partial) work item for a location.
     */
    public function latestOpenItem(Location $location): ?GoogleContentManagerWorkItem
    {
        return GoogleContentManagerWorkItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('work_type', GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION)
            ->whereIn('status', GoogleContentManagerWorkItemStatus::openFailureStatuses())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Start (or reuse) an open work item and mark it running for a stage.
     *
     * @param  array<string, mixed>  $decision
     */
    public function start(
        Location $location,
        ?LocationSeoSuggestion $candidate,
        string $stage,
        array $decision = [],
        ?LocationSeoSuggestion $post = null,
    ): GoogleContentManagerWorkItem {
        $item = $this->latestOpenItem($location)
            ?? new GoogleContentManagerWorkItem([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'work_type' => GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION,
            ]);

        $metadata = is_array($item->metadata) ? $item->metadata : [];
        $metadata['last_decision'] = [
            'content_needed' => $decision['content_needed'] ?? null,
            'can_prepare_post' => $decision['can_prepare_post'] ?? null,
            'reason' => $decision['reason'] ?? null,
            'candidate_id' => $decision['best_candidate']['id'] ?? null,
        ];

        $item->forceFill([
            'stage' => $stage,
            'status' => GoogleContentManagerWorkItemStatus::RUNNING,
            'candidate_type' => $candidate?->suggestion_type
                ?? (is_string($decision['best_candidate']['suggestion_type'] ?? null) ? $decision['best_candidate']['suggestion_type'] : $item->candidate_type),
            'candidate_id' => $candidate?->id ?? (int) ($decision['best_candidate']['id'] ?? $item->candidate_id) ?: null,
            'post_id' => $post?->id ?? $item->post_id,
            'attempt_count' => (int) ($item->attempt_count ?? 0) + 1,
            'last_attempt_at' => now(),
            'next_attempt_at' => null,
            'failure_class' => null,
            'failure_code' => null,
            'last_error_summary' => null,
            'resolved_at' => null,
            'metadata' => $metadata,
        ])->save();

        return $item->refresh();
    }

    /**
     * Record a finished outcome with deterministic cooldown behavior.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function finish(GoogleContentManagerWorkItem $item, string $status, array $attributes = []): GoogleContentManagerWorkItem
    {
        $metadata = is_array($item->metadata) ? $item->metadata : [];
        if (filled($attributes['failure_code'] ?? null)) {
            $metadata['last_failure'] = [
                'status' => $status,
                'failure_code' => $attributes['failure_code'],
                'recorded_at' => now()->toDateTimeString(),
            ];
        }

        $item->forceFill(array_merge([
            'status' => $status,
            'stage' => $attributes['stage'] ?? $item->stage,
            'candidate_type' => $attributes['candidate_type'] ?? $item->candidate_type,
            'candidate_id' => $attributes['candidate_id'] ?? $item->candidate_id,
            'post_id' => $attributes['post_id'] ?? $item->post_id,
            'failure_class' => $attributes['failure_class'] ?? null,
            'failure_code' => $attributes['failure_code'] ?? null,
            'last_error_summary' => $attributes['last_error_summary'] ?? null,
            'metadata' => $metadata,
        ], $this->terminalTimestamps($status)));

        $item->save();

        return $item->refresh();
    }

    /**
     * Candidate ids the manager must not re-select because the customer
     * rejected/cancelled the prepared post or the manager suppressed them.
     *
     * @return array<int, int>
     */
    public function suppressedCandidateIds(Location $location): array
    {
        $fromPosts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('post_source_record_id')
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_REJECTED,
                BundleGooglePostPublisher::STATUS_ARCHIVED,
            ])
            ->whereNull('provider_confirmed_at')
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->pluck('post_source_record_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $fromPostIds = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_REJECTED,
                BundleGooglePostPublisher::STATUS_ARCHIVED,
            ])
            ->whereNull('provider_confirmed_at')
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $fromItems = GoogleContentManagerWorkItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('work_type', GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION)
            ->where('status', GoogleContentManagerWorkItemStatus::SUPPRESSED)
            ->whereNotNull('candidate_id')
            ->pluck('candidate_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($fromPosts, $fromPostIds, $fromItems)));
    }

    /**
     * Durable rejection memory: when the customer rejected/cancelled a
     * manager-prepared post, the post row must not resurface as a content
     * candidate and the original candidate must not be re-selected.
     *
     * Uses the existing suggestion lifecycle status (dismissed) so the
     * curated queue excludes it, and records durable suppression.
     */
    public function dismissRejectedManagerCandidates(Location $location): void
    {
        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_REJECTED,
                BundleGooglePostPublisher::STATUS_ARCHIVED,
            ])
            ->whereNull('provider_confirmed_at')
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->whereIn('status', ['suggested', 'planned', 'needs_verification'])
            ->get(['id', 'status', 'post_source_record_id']);

        foreach ($posts as $post) {
            $post->forceFill(['status' => 'dismissed'])->save();
            $this->suppressCandidate($location, (int) $post->id);

            if ((int) $post->post_source_record_id > 0) {
                $this->suppressCandidate($location, (int) $post->post_source_record_id);
            }
        }
    }

    /**
     * Record a durable rejection/suppression for one candidate.
     */
    public function suppressCandidate(Location $location, int $candidateId, string $reason = 'rejected_by_customer'): void
    {
        $existing = GoogleContentManagerWorkItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('work_type', GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION)
            ->where('status', GoogleContentManagerWorkItemStatus::SUPPRESSED)
            ->where('candidate_id', $candidateId)
            ->first();

        if ($existing !== null) {
            return;
        }

        GoogleContentManagerWorkItem::create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'work_type' => GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION,
            'stage' => GoogleContentManagerWorkItem::STAGE_CONTENT_DECISION,
            'status' => GoogleContentManagerWorkItemStatus::SUPPRESSED,
            'candidate_id' => $candidateId,
            'failure_code' => $reason,
            'last_error_summary' => 'Candidate suppressed after customer rejected/cancelled the prepared post.',
            'resolved_at' => now(),
            'metadata' => ['suppressed_at' => now()->toDateTimeString()],
        ]);
    }

    /**
     * Opportunistically resolve stale failures when the underlying work is
     * no longer relevant (manual post created, location current/disabled,
     * candidate dismissed/expired, or the item was already resolved).
     *
     * @param  array<string, mixed>|null  $decision
     */
    public function resolveStaleForLocation(Location $location, ?array $decision = null): void
    {
        $covered = $decision !== null
            && ($decision['content_needed'] ?? null) !== GoogleContentManagerDecisionService::CONTENT_NEEDED_YES;

        $candidateGone = $decision !== null
            && ($decision['content_needed'] ?? null) === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES
            && ($decision['safe_candidate_available'] ?? false) === false;

        if (! $covered && ! $candidateGone && $location->status === LocationStatus::ACTIVE) {
            return;
        }

        GoogleContentManagerWorkItem::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('work_type', GoogleContentManagerWorkItem::WORK_TYPE_CONTENT_PREPARATION)
            ->whereIn('status', GoogleContentManagerWorkItemStatus::openFailureStatuses())
            ->update([
                'status' => GoogleContentManagerWorkItemStatus::SUPERSEDED,
                'resolved_at' => now(),
                'next_attempt_at' => null,
            ]);
    }

    /**
     * Classify a copy preparation result reason into a durable outcome.
     *
     * @return array{status: string, failure_class: ?string, failure_code: string}
     */
    public function outcomeForCopyResult(array $result): array
    {
        $reason = (string) ($result['reason'] ?? '');

        if ($result['status'] === 'prepared') {
            return ['status' => GoogleContentManagerWorkItemStatus::SUCCESS, 'failure_class' => null, 'failure_code' => 'prepared'];
        }

        if ($result['status'] === 'skipped') {
            return $this->outcomeForSkipped($reason);
        }

        if ($result['status'] === 'blocked') {
            return match ($reason) {
                'content_not_needed', 'already_prepared' => $this->outcomeForSkipped('already_covered'),
                'no_safe_content_candidate', 'candidate_missing', 'no_cadence_data' => [
                    'status' => GoogleContentManagerWorkItemStatus::NO_SAFE_CONTENT,
                    'failure_class' => 'eligibility',
                    'failure_code' => $reason,
                ],
                'insufficient_grounding' => [
                    'status' => GoogleContentManagerWorkItemStatus::INSUFFICIENT_GROUNDING,
                    'failure_class' => 'grounding',
                    'failure_code' => $reason,
                ],
                'location_not_active' => $this->outcomeForSkipped('post_state_changed'),
                default => [
                    'status' => GoogleContentManagerWorkItemStatus::CONFIGURATION,
                    'failure_class' => 'eligibility',
                    'failure_code' => $reason ?: 'cannot_prepare',
                ],
            };
        }

        // failed/provider_* and failed/validation_* and failed/unknown
        return $this->outcomeForFailureReason($reason);
    }

    /**
     * Classify an image preparation result reason into a durable outcome.
     *
     * @return array{status: string, failure_class: ?string, failure_code: string}
     */
    public function outcomeForImageResult(array $result): array
    {
        $reason = (string) ($result['reason'] ?? '');

        if ($result['status'] === 'prepared') {
            return ['status' => GoogleContentManagerWorkItemStatus::SUCCESS, 'failure_class' => null, 'failure_code' => 'image_prepared'];
        }

        if ($result['status'] === 'failed') {
            return $this->outcomeForFailureReason($reason === 'persistence' ? 'persistence' : 'image_provider');
        }

        return match ($reason) {
            'image_already_exists' => $this->outcomeForSkipped('already_covered'),
            'not_manager_prepared', 'status_not_draft', 'no_post_text', 'location_not_active' => $this->outcomeForSkipped('post_state_changed'),
            'missing_provenance' => [
                'status' => GoogleContentManagerWorkItemStatus::INSUFFICIENT_GROUNDING,
                'failure_class' => 'grounding',
                'failure_code' => $reason,
            ],
            default => $this->outcomeForSkipped('already_covered'),
        };
    }

    /**
     * @return array{status: string, failure_class: ?string, failure_code: string}
     */
    private function outcomeForSkipped(string $reason): array
    {
        $status = match ($reason) {
            'post_state_changed' => GoogleContentManagerWorkItemStatus::POST_STATE_CHANGED,
            default => GoogleContentManagerWorkItemStatus::ALREADY_COVERED,
        };

        return ['status' => $status, 'failure_class' => null, 'failure_code' => $reason];
    }

    /**
     * @return array{status: string, failure_class: ?string, failure_code: string}
     */
    private function outcomeForFailureReason(string $reason): array
    {
        if (str_starts_with($reason, 'validation_')) {
            return [
                'status' => GoogleContentManagerWorkItemStatus::VALIDATION_FAILED,
                'failure_class' => 'validation',
                'failure_code' => $reason,
            ];
        }

        if ($reason === 'persistence') {
            return [
                'status' => GoogleContentManagerWorkItemStatus::STORAGE_FAILURE,
                'failure_class' => 'storage',
                'failure_code' => $reason,
            ];
        }

        $permanentProviderCodes = [
            'provider_not_configured',
            'provider_unsupported_task',
            'provider_auth_error',
            'provider_model_not_found',
            'provider_bad_request',
            'provider_invalid_payload',
        ];
        if (in_array($reason, $permanentProviderCodes, true)) {
            return [
                'status' => GoogleContentManagerWorkItemStatus::CONFIGURATION,
                'failure_class' => 'provider_configuration',
                'failure_code' => $reason,
            ];
        }

        return [
            'status' => GoogleContentManagerWorkItemStatus::TRANSIENT_PROVIDER,
            'failure_class' => 'provider_transient',
            'failure_code' => $reason,
        ];
    }

    /**
     * @return array<string, Carbon|Carbon|null>
     */
    private function terminalTimestamps(string $status): array
    {
        if (in_array($status, GoogleContentManagerWorkItemStatus::resolvedStatuses(), true)) {
            return ['resolved_at' => now(), 'next_attempt_at' => null];
        }

        $hours = match ($status) {
            GoogleContentManagerWorkItemStatus::TRANSIENT_PROVIDER,
            GoogleContentManagerWorkItemStatus::STORAGE_FAILURE => (int) config('services.greplio.content_manager_cooldowns.transient_provider_hours', 24),
            default => (int) config('services.greplio.content_manager_cooldowns.permanent_days', 7) * 24,
        };

        return ['resolved_at' => null, 'next_attempt_at' => now()->addHours(max(1, $hours))];
    }
}
