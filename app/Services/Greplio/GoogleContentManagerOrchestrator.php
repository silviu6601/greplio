<?php

namespace App\Services\Greplio;

use App\Constants\GoogleContentManagerWorkItemStatus;
use App\Constants\LocationStatus;
use App\Models\GoogleContentManagerWorkItem;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Step 3D.1 — background Content Manager orchestrator.
 *
 * Composes the PROVEN services only (decision → copy → image), never
 * re-implements any of them. The orchestrator is deterministic and owns
 * cadence, eligibility, cooldown, budget, and outcome memory; AI providers
 * only execute bounded generation tasks. It never publishes, never uploads
 * media, and never schedules itself.
 */
class GoogleContentManagerOrchestrator
{
    public function __construct(
        private readonly GoogleContentManagerAutomationGate $gate,
        private readonly GoogleContentManagerDecisionService $decisionService,
        private readonly GoogleContentManagerPreparationService $preparationService,
        private readonly GoogleContentManagerImagePreparationService $imagePreparationService,
        private readonly GoogleContentManagerWorkItemService $workItemService,
    ) {}

    /**
     * One tenant run: evaluate every active location, prepare copy + image
     * only where the canonical decision permits, persist durable outcomes,
     * and stop. Never publishes.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function runForTenant(Tenant $tenant, array $options = []): array
    {
        $startedAt = microtime(true);
        $force = (bool) ($options['force'] ?? false);
        $automationEnabled = $this->gate->isEnabledForTenant($tenant);

        $counts = [
            'tenant_id' => (int) $tenant->id,
            'tenant_uuid' => (string) $tenant->uuid,
            'automation_enabled' => $automationEnabled,
            'status' => 'completed',
            'locations_checked' => 0,
            'content_needed' => 0,
            'eligible' => 0,
            'posts_prepared' => 0,
            'images_prepared' => 0,
            'partial_success' => 0,
            'blocked' => 0,
            'failed' => 0,
            'skipped' => 0,
            'text_ai_calls' => 0,
            'image_ai_calls' => 0,
            'work_items_created' => 0,
        ];

        if (! $automationEnabled && ! $force) {
            $counts['status'] = 'configuration_gate';
            $counts['duration_ms'] = $this->durationMs($startedAt);

            return $counts;
        }

        $limit = max(1, (int) ($options['limit'] ?? config('services.greplio.content_manager_max_new_posts_per_run', 5)));
        $workStarted = 0;
        $locationIds = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        $rows = $this->decisionService->decisionsForLocations($tenant, $locationIds);

        foreach ($rows as $row) {
            /** @var Location $location */
            $location = $row['location'];
            $decision = $row['decision'];
            $counts['locations_checked']++;

            if ($decision['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES) {
                $counts['content_needed']++;
            }

            // Manual work wins: opportunistically retire stale failures when
            // the gap is covered, the candidate is gone, or location inactive.
            $this->workItemService->resolveStaleForLocation($location, $decision);

            if ($decision['can_prepare_post'] === true) {
                $counts['eligible']++;

                $outcome = $this->prepareCopyAndImage($location, $decision, $limit, $workStarted, $counts);
                $workStarted += $outcome['work_started'];

                continue;
            }

            if ($decision['content_needed'] === GoogleContentManagerDecisionService::CONTENT_NEEDED_YES) {
                $this->recordBlockedOutcome($location, $decision, $counts);

                continue;
            }

            // Content covered: complete images on existing manager drafts
            // (copy-only survivors from a previous partial run).
            $counts['skipped']++;
            $imageOutcome = $this->completeMissingImages($location, $limit, $workStarted, $counts);
            $workStarted += $imageOutcome['work_started'];
        }

        $counts['duration_ms'] = $this->durationMs($startedAt);
        $this->logRun($counts);

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $counts
     * @return array{work_started: int}
     */
    private function prepareCopyAndImage(
        Location $location,
        array $decision,
        int $limit,
        int &$workStarted,
        array &$counts,
    ): array {
        $this->workItemService->dismissRejectedManagerCandidates($location);
        $candidate = $this->candidateForDecision($location, $decision);
        $suppressedIds = $this->workItemService->suppressedCandidateIds($location);

        if ($candidate !== null && in_array((int) $candidate->id, $suppressedIds, true)) {
            $this->workItemService->suppressCandidate($location, (int) $candidate->id, 'rejected_by_customer');
            $counts['skipped']++;

            return ['work_started' => 0];
        }

        if ($this->workItemService->cooldownActive($location)) {
            $counts['skipped']++;

            return ['work_started' => 0];
        }

        if ($workStarted >= $limit) {
            $counts['skipped']++;

            return ['work_started' => 0];
        }

        $workStarted++;
        $item = $this->workItemService->start(
            $location,
            $candidate,
            GoogleContentManagerWorkItem::STAGE_COPY_PREPARATION,
            $decision,
        );
        $counts['work_items_created']++;

        $copyResult = $this->preparationService->prepareForLocation($location);
        $copyOutcome = $this->workItemService->outcomeForCopyResult($copyResult);

        if ($copyResult['status'] === 'prepared') {
            $counts['posts_prepared']++;
            $counts['text_ai_calls']++;
            $post = LocationSeoSuggestion::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('id', (int) $copyResult['post_id'])
                ->first();

            if ($post === null) {
                $this->workItemService->finish($item, GoogleContentManagerWorkItemStatus::STORAGE_FAILURE, [
                    'post_id' => (int) $copyResult['post_id'],
                    'candidate_id' => $copyResult['candidate_id'] ?? $candidate?->id,
                    'failure_code' => 'post_missing_after_prepare',
                    'failure_class' => 'storage',
                ]);
                $counts['failed']++;

                return ['work_started' => 1];
            }

            $imageResult = $this->prepareImageForPost($location, $post, $item, $counts);
            $this->workItemService->finish($item, $imageResult['outcome']['status'], [
                'stage' => GoogleContentManagerWorkItem::STAGE_IMAGE_PREPARATION,
                'post_id' => (int) $post->id,
                'candidate_id' => $copyResult['candidate_id'] ?? $candidate?->id,
                'candidate_type' => $copyResult['candidate_type'] ?? $candidate?->suggestion_type,
                'failure_code' => $imageResult['outcome']['failure_code'],
                'failure_class' => $imageResult['outcome']['failure_class'],
            ]);

            return ['work_started' => 1];
        }

        if ($copyResult['status'] === 'failed') {
            $counts['failed']++;
            $counts['text_ai_calls']++;
            $this->workItemService->finish($item, $copyOutcome['status'], [
                'candidate_id' => $copyResult['candidate_id'] ?? $candidate?->id,
                'candidate_type' => $copyResult['candidate_type'] ?? $candidate?->suggestion_type,
                'failure_code' => $copyOutcome['failure_code'],
                'failure_class' => $copyOutcome['failure_class'],
                'last_error_summary' => $copyResult['reason'] ?? null,
            ]);

            return ['work_started' => 1];
        }

        // blocked/skipped race: the decision changed while we prepared.
        $counts[in_array($copyOutcome['status'], [
            GoogleContentManagerWorkItemStatus::ALREADY_COVERED,
            GoogleContentManagerWorkItemStatus::POST_STATE_CHANGED,
        ], true) ? 'skipped' : 'blocked']++;
        $this->workItemService->finish($item, $copyOutcome['status'], [
            'candidate_id' => $copyResult['candidate_id'] ?? $candidate?->id,
            'failure_code' => $copyOutcome['failure_code'],
            'failure_class' => $copyOutcome['failure_class'],
        ]);

        return ['work_started' => 1];
    }

    /**
     * @param  array<string, mixed>  $counts
     * @return array{work_started: int, outcome: array<string, mixed>}
     */
    private function prepareImageForPost(Location $location, LocationSeoSuggestion $post, GoogleContentManagerWorkItem $item, array &$counts): array
    {
        $imageResult = $this->imagePreparationService->prepareImageForPost($post);
        $outcome = $this->workItemService->outcomeForImageResult($imageResult);

        if ($imageResult['status'] === 'prepared') {
            $counts['images_prepared']++;
            $counts['image_ai_calls']++;
        } elseif ($imageResult['status'] === 'failed') {
            $counts['partial_success']++;
            $counts['image_ai_calls']++;
            $outcome['status'] = GoogleContentManagerWorkItemStatus::PARTIAL_SUCCESS_COPY_ONLY;
        } else {
            if (in_array($outcome['status'], [
                GoogleContentManagerWorkItemStatus::ALREADY_COVERED,
                GoogleContentManagerWorkItemStatus::POST_STATE_CHANGED,
            ], true)) {
                $counts['skipped']++;
            } else {
                $counts['blocked']++;
            }
        }

        return ['work_started' => 1, 'outcome' => $outcome];
    }

    /**
     * Image-only completion for existing manager drafts missing an image
     * (partial success from an earlier run).
     *
     * @param  array<string, mixed>  $counts
     * @return array{work_started: int}
     */
    private function completeMissingImages(Location $location, int $limit, int &$workStarted, array &$counts): array
    {
        $drafts = $this->managerDraftsNeedingImage($location);
        if ($drafts->isEmpty()) {
            return ['work_started' => 0];
        }

        $started = 0;
        foreach ($drafts as $post) {
            if ($workStarted >= $limit) {
                $counts['skipped']++;

                continue;
            }

            if ($this->workItemService->cooldownActive($location)) {
                $counts['skipped']++;

                continue;
            }

            $workStarted++;
            $started++;
            $item = $this->workItemService->start(
                $location,
                null,
                GoogleContentManagerWorkItem::STAGE_IMAGE_PREPARATION,
                [],
                $post,
            );
            $counts['work_items_created']++;

            $imageResult = $this->prepareImageForPost($location, $post, $item, $counts);
            $this->workItemService->finish($item, $imageResult['outcome']['status'], [
                'stage' => GoogleContentManagerWorkItem::STAGE_IMAGE_PREPARATION,
                'post_id' => (int) $post->id,
                'candidate_id' => (int) $post->post_source_record_id,
                'candidate_type' => $post->suggestion_type,
                'failure_code' => $imageResult['outcome']['failure_code'],
                'failure_class' => $imageResult['outcome']['failure_class'],
            ]);
        }

        return ['work_started' => $started];
    }

    /**
     * @return Collection<int, LocationSeoSuggestion>
     */
    private function managerDraftsNeedingImage(Location $location): Collection
    {
        return LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_DRAFT)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->get()
            ->filter(fn (LocationSeoSuggestion $post): bool => ! $this->hasImage($post))
            ->values();
    }

    private function hasImage(LocationSeoSuggestion $post): bool
    {
        return $post->getMedia('post_image')->count() > 0
            || filled($post->generated_image_path)
            || filled($post->post_image_url)
            || filled($post->post_image_path);
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    private function candidateForDecision(Location $location, array $decision): ?LocationSeoSuggestion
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

    /**
     * Record a durable blocked outcome (no AI) with cooldown, only when no
     * open item already exists — keeps steady state cheap.
     *
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $counts
     */
    private function recordBlockedOutcome(Location $location, array $decision, array &$counts): void
    {
        $candidate = $this->candidateForDecision($location, $decision);
        $outcome = $this->workItemService->outcomeForCopyResult([
            'status' => 'blocked',
            'reason' => (string) ($decision['preparation_blocker'] ?? 'cannot_prepare'),
            'candidate_id' => $candidate?->id,
        ]);

        if (in_array($outcome['status'], [
            GoogleContentManagerWorkItemStatus::ALREADY_COVERED,
            GoogleContentManagerWorkItemStatus::POST_STATE_CHANGED,
        ], true)) {
            $counts['skipped']++;

            return;
        }

        $counts['blocked']++;
        if ($this->workItemService->latestOpenItem($location) !== null) {
            return;
        }

        $item = $this->workItemService->start(
            $location,
            $candidate,
            GoogleContentManagerWorkItem::STAGE_CONTENT_DECISION,
            $decision,
        );
        $this->workItemService->finish($item, $outcome['status'], [
            'failure_code' => $outcome['failure_code'],
            'failure_class' => $outcome['failure_class'],
        ]);
        $counts['work_items_created']++;
    }

    /**
     * @param  array<string, mixed>  $counts
     */
    private function logRun(array $counts): void
    {
        Log::info('greplio.content_manager.orchestration_run', [
            'tenant_id' => $counts['tenant_id'],
            'tenant_uuid' => $counts['tenant_uuid'],
            'automation_enabled' => $counts['automation_enabled'],
            'status' => $counts['status'],
            'locations_checked' => $counts['locations_checked'],
            'content_needed' => $counts['content_needed'],
            'eligible' => $counts['eligible'],
            'posts_prepared' => $counts['posts_prepared'],
            'images_prepared' => $counts['images_prepared'],
            'partial_success' => $counts['partial_success'],
            'blocked' => $counts['blocked'],
            'failed' => $counts['failed'],
            'skipped' => $counts['skipped'],
            'text_ai_calls' => $counts['text_ai_calls'],
            'image_ai_calls' => $counts['image_ai_calls'],
            'duration_ms' => $counts['duration_ms'],
        ]);
    }

    private function durationMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
