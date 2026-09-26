<?php

namespace App\Services\Greplio;

use App\Constants\ReviewSyncStatus;
use App\Jobs\Greplio\AnalyzeCustomerIssueJob;
use App\Jobs\Greplio\AnalyzeReviewReportabilityJob;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\Reportability\ReportableReviewCaseService;
use App\Services\Greplio\ReviewProviders\Contracts\ProvidesReviewRawPayloads;
use App\Services\Greplio\ReviewProviders\Contracts\ProvidesReviewSyncMetadata;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class ReviewSyncService
{
    public function __construct(
        private ReviewRiskClassifier $reviewRiskClassifier,
        private ReviewReplyDraftService $reviewReplyDraftService,
        private IndustryOnboardingPackService $industryOnboardingPackService,
        private GreplioAlertService $greplioAlertService,
        private DataForSeoDiagnosticsLogger $diagnosticsLogger,
        private ProviderRawPayloadService $providerRawPayloadService,
        private ReviewAnalysisSourceService $reviewAnalysisSourceService,
        private ReviewIntelligenceService $reviewIntelligenceService,
        private ReviewReportabilityService $reviewReportabilityService,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function sync(Location $location, ReviewProviderInterface $provider, ?ExternalLocationIdentity $identity = null, array $options = []): ReviewSyncRun
    {
        $this->ensureIdentityBelongsToLocation($location, $identity);

        $syncRun = $this->syncRun($location, $provider, $identity, $options);
        $options['review_sync_run_id'] ??= $syncRun->id;

        try {
            $reviews = $provider->fetchReviews($location, $identity, $options);
            $providerSyncRunData = $this->providerSyncRunData($provider);
            $externalTaskId = $providerSyncRunData['raw_task_id'] ?? $syncRun->raw_task_id;
            $this->storeReviewProviderPayloads($location, $provider, $syncRun, $externalTaskId);
            [$newReviewsCount, $updatedReviewsCount] = $this->upsertReviews($location, $provider, $identity, $reviews, $options, $externalTaskId);

            $syncRun->update([
                'status' => ReviewSyncStatus::COMPLETED,
                'finished_at' => now(),
                'reviews_found' => count($reviews),
                'new_reviews_count' => $newReviewsCount,
                'updated_reviews_count' => $updatedReviewsCount,
                'metadata' => array_merge($syncRun->metadata ?? [], $providerSyncRunData['metadata'] ?? []),
            ] + Arr::except($providerSyncRunData, ['metadata']));

            $this->logSyncRunPersistence($syncRun->refresh(), 'completed');

            return $syncRun->refresh();
        } catch (ReviewProviderNotReadyException $exception) {
            $providerSyncRunData = $this->providerSyncRunData($provider);

            $syncRun->update([
                'status' => ReviewSyncStatus::RUNNING,
                'raw_task_id' => $exception->taskId,
                'metadata' => array_merge($syncRun->metadata ?? [], $providerSyncRunData['metadata'] ?? [], [
                    'last_not_ready_at' => now()->toISOString(),
                ]),
            ] + Arr::except($providerSyncRunData, ['metadata']));

            $this->logSyncRunPersistence($syncRun->refresh(), 'not_ready');

            return $syncRun->refresh();
        } catch (Throwable $exception) {
            $providerSyncRunData = $this->providerSyncRunData($provider);

            $syncRun->update([
                'status' => ReviewSyncStatus::FAILED,
                'finished_at' => now(),
                'error_message' => $this->safeExceptionMessage($exception),
                'metadata' => array_merge($syncRun->metadata ?? [], $providerSyncRunData['metadata'] ?? []),
            ] + Arr::except($providerSyncRunData, ['metadata']));

            $this->logSyncRunPersistence($syncRun->refresh(), 'failed');

            throw $exception;
        }
    }

    private function syncRun(Location $location, ReviewProviderInterface $provider, ?ExternalLocationIdentity $identity, array $options): ReviewSyncRun
    {
        if (filled($options['review_sync_run_id'] ?? null)) {
            $syncRun = ReviewSyncRun::query()
                ->whereKey($options['review_sync_run_id'])
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->where('provider_slug', $provider->providerSlug())
                ->firstOrFail();

            if ($syncRun->external_location_identity_id !== $identity?->id) {
                throw new InvalidArgumentException('The review sync run does not belong to the selected external location identity.');
            }

            return $syncRun;
        }

        return ReviewSyncRun::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'external_location_identity_id' => $identity?->id,
            'provider_slug' => $provider->providerSlug(),
            'status' => ReviewSyncStatus::RUNNING,
            'started_at' => now(),
            'requested_depth' => (int) ($options['depth'] ?? 0),
            'metadata' => [
                'options' => Arr::except($options, [
                    'review_sync_run_id',
                    'task_id',
                ]),
            ],
        ]);
    }

    private function ensureIdentityBelongsToLocation(Location $location, ?ExternalLocationIdentity $identity): void
    {
        if ($identity === null) {
            return;
        }

        if ($identity->tenant_id !== $location->tenant_id || $identity->location_id !== $location->id) {
            throw new InvalidArgumentException('The external location identity does not belong to the selected location.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function providerSyncRunData(ReviewProviderInterface $provider): array
    {
        if (! $provider instanceof ProvidesReviewSyncMetadata) {
            return [];
        }

        return Arr::only($provider->syncMetadata(), [
            'raw_task_id',
            'cursor',
            'metadata',
        ]);
    }

    private function safeExceptionMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();

        foreach ($this->configuredSecretValues() as $secretValue) {
            $message = str_replace($secretValue, '[redacted]', $message);
        }

        return $message;
    }

    private function logSyncRunPersistence(ReviewSyncRun $syncRun, string $decision): void
    {
        $this->diagnosticsLogger->debug('dataforseo.reviews.sync_run.persisted', [
            'provider_slug' => $syncRun->provider_slug,
            'tenant_id' => $syncRun->tenant_id,
            'location_id' => $syncRun->location_id,
            'sync_run_id' => $syncRun->id,
            'has_task_id' => filled($syncRun->raw_task_id),
            'task_fingerprint' => filled($syncRun->raw_task_id) ? substr(hash('sha256', (string) $syncRun->raw_task_id), 0, 12) : null,
            'status' => $syncRun->status,
            'metadata_keys' => array_keys($syncRun->metadata ?? []),
            'decision' => $decision,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function configuredSecretValues(): array
    {
        return collect(Arr::dot(config('services')))
            ->filter(fn (mixed $value, string $key): bool => is_string($value)
                && filled($value)
                && strlen($value) >= 4
                && str($key)->contains(['key', 'secret', 'password', 'token', 'login']))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array{0: int, 1: int}
     */
    private function upsertReviews(Location $location, ReviewProviderInterface $provider, ?ExternalLocationIdentity $identity, array $reviews, array $options, ?string $externalTaskId): array
    {
        return DB::transaction(function () use ($location, $provider, $identity, $reviews, $options, $externalTaskId): array {
            $newReviewsCount = 0;
            $updatedReviewsCount = 0;

            foreach ($reviews as $reviewData) {
                $review = Review::query()->firstOrNew([
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'provider_slug' => $provider->providerSlug(),
                    'external_review_id' => $reviewData['external_review_id'],
                ]);

                $review->fill(array_merge(
                    Arr::only($reviewData, [
                        'review_url',
                        'reviewer_name',
                        'reviewer_profile_url',
                        'reviewer_profile_image_url',
                        'rating',
                        'rating_max',
                        'review_text',
                        'original_review_text',
                        'original_language',
                        'displayed_review_text_language',
                        'provider_review_language',
                        'provider_text_was_translated',
                        'reviewed_at',
                        'owner_reply_text',
                        'owner_answer',
                        'original_owner_answer',
                        'owner_replied_at',
                        'owner_answered_at',
                        'is_answered',
                        'has_owner_answer',
                        'local_guide',
                        'reviewer_reviews_count',
                        'reviewer_photos_count',
                        'images_count',
                        'source_synced_at',
                        'sentiment',
                        'is_risky',
                        'risk_score',
                        'synced_at',
                        'raw_payload',
                    ]),
                    [
                        'tenant_id' => $location->tenant_id,
                        'location_id' => $location->id,
                        'external_location_identity_id' => $identity?->id,
                        'provider_slug' => $provider->providerSlug(),
                        'external_review_id' => $reviewData['external_review_id'],
                    ],
                ));

                $reviewAlreadyExists = $review->exists;
                $reviewAlreadyExists ? $updatedReviewsCount++ : $newReviewsCount++;
                $review->save();

                $sourcePayloadHash = $this->storeReviewItemPayload($location, $provider, $review, $reviewData, $externalTaskId);

                if ($sourcePayloadHash !== null) {
                    $review->forceFill([
                        'source_payload_hash' => $sourcePayloadHash,
                        'source_synced_at' => $review->source_synced_at ?? now(),
                    ])->save();
                }

                /*
                 * Step 44C — enrichment is failure-isolated.
                 *
                 * Everything in this block is AI/provider dependent (risk
                 * classification, intelligence analysis, reportability,
                 * customer-issue analysis, reply-draft generation, alerts).
                 * It previously ran unguarded INSIDE the review upsert
                 * transaction, so a single AI failure or a worker kill rolled
                 * back every imported review of the page and left the sync run
                 * stuck in `running` (the Berăria Veche defect: reviews 485-490
                 * were generated and then discarded). Imported review truth must
                 * never depend on an AI call succeeding.
                 */
                /*
                 * Step 44C — enrichment runs AFTER the review upsert commits.
                 *
                 * The intelligence analysis alone can take tens of seconds per
                 * review. Running it inside the transaction meant a 10-review
                 * page exceeded the job timeout, the worker was killed and every
                 * imported review of the page was rolled back (Berăria Veche
                 * runs 550/553). Reviews are now durable the moment they are
                 * imported; enrichment can be retried independently.
                 */
                DB::afterCommit(function () use ($review, $location, $options, $provider, $reviewData, $reviewAlreadyExists): void {
                    try {
                        $this->reviewRiskClassifier->classify(
                            $review,
                            $this->industryKeywords($location, $options),
                        );

                        if ($provider->providerSlug() === 'dataforseo') {
                            $analysisSource = $this->reviewAnalysisSourceService->syncFromDataForSeoReview(
                                $review->refresh(),
                                $reviewData,
                                is_array($reviewData['source_result_summary'] ?? null) ? $reviewData['source_result_summary'] : null,
                            );

                            $this->reviewIntelligenceService->analyze($analysisSource, [
                                'industry_keywords' => $this->industryKeywords($location, $options),
                                'create_reply_draft' => false,
                            ]);
                        }

                        $this->autoAnalyzeReportabilityForSyncedReview($review->refresh());

                        $this->queueCustomerIssueAnalysis($review->refresh(), $reviewAlreadyExists);

                        if ($provider->providerSlug() === 'dataforseo') {
                            $draft = $this->reviewReplyDraftService->createDraftForImportedReview($review->refresh(), 'dataforseo', [
                                'tenant' => $location->tenant,
                            ]);
                            $this->logImportedReplyGeneration($review->refresh(), $draft);
                        } else {
                            $this->reviewReplyDraftService->createDraftForReview($review, array_merge($options, [
                                'tenant' => $location->tenant,
                            ]));
                        }

                        if (! $reviewAlreadyExists) {
                            $this->greplioAlertService->generateAlertsFromReview($review->refresh(), true);
                        }
                    } catch (Throwable $enrichmentException) {
                        $this->logEnrichmentFailure($location, $review, $enrichmentException);
                    }
                });
            }

            return [$newReviewsCount, $updatedReviewsCount];
        });
    }

    /**
     * Step 26B — Customer Issues analyzes new or materially changed reviews in
     * the queue, never on page render. Re-syncing identical reviews is free: the
     * job compares the stored context fingerprint and skips the provider call.
     */
    private function logEnrichmentFailure(Location $location, Review $review, Throwable $exception): void
    {
        $this->diagnosticsLogger->warning('dataforseo.reviews.enrichment.failed', [
            'tenant_id' => (int) $location->tenant_id,
            'location_id' => (int) $location->id,
            'review_id' => (int) $review->id,
            'exception' => $exception::class,
            'reason' => mb_substr($exception->getMessage(), 0, 160),
        ]);

        Log::warning('greplio.review_sync.enrichment_failed', [
            'tenant_id' => (int) $location->tenant_id,
            'location_id' => (int) $location->id,
            'review_id' => (int) $review->id,
            'exception' => $exception::class,
        ]);
    }

    private function queueCustomerIssueAnalysis(Review $review, bool $reviewAlreadyExists): void
    {
        if (! config('services.greplio.customer_issues.enabled', true)) {
            return;
        }

        $materiallyChanged = $review->wasChanged([
            'review_text',
            'rating',
            'owner_reply_text',
            'owner_answer',
            'is_answered',
            'has_owner_answer',
            'source_payload_hash',
        ]);

        if ($reviewAlreadyExists && ! $materiallyChanged) {
            return;
        }

        AnalyzeCustomerIssueJob::dispatch($review->id)->afterCommit();
    }

    private function logImportedReplyGeneration(Review $review, ?ReviewReplyDraft $draft): void
    {
        $generationSource = $draft?->resolvedGenerationSource();
        $context = [
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'import_source' => 'dataforseo',
            'generator' => 'central_ai_reply_service',
            'provider_attempted' => (bool) data_get($draft?->metadata, 'provider_attempted', false),
            'provider_succeeded' => (bool) data_get($draft?->metadata, 'provider_succeeded', false),
            'generation_source' => $draft === null ? null : $generationSource,
            'model' => data_get($draft?->metadata, 'model'),
            'fallback_reason' => data_get($draft?->metadata, 'fallback_reason'),
            'google_api_calls' => 0,
        ];

        $this->diagnosticsLogger->info('dataforseo.reviews.imported_reply_generation', $context);

        if ($draft !== null && filled($draft->draft_text) && ! in_array($generationSource, ['ai', 'fallback'], true)) {
            $this->diagnosticsLogger->warning('dataforseo.reviews.imported_reply_unknown_source', $context);
        }
    }

    private function autoAnalyzeReportabilityForSyncedReview(Review $review): void
    {
        /*
         * Step 27B — the canonical engine decides when it is enabled, and it
         * always runs in the queue: no provider call happens inside the sync
         * request or on page render. The legacy synchronous path stays only as
         * the rollback behaviour.
         */
        $cases = app(ReportableReviewCaseService::class);

        if ($cases->enabled()) {
            if (! $cases->autoAnalyzeEnabled()) {
                return;
            }

            AnalyzeReviewReportabilityJob::dispatch($review->id)->afterCommit();

            return;
        }

        if (! $this->reviewReportabilityService->shouldAutoAnalyzeSyncedReview($review)) {
            return;
        }

        try {
            $this->reviewReportabilityService->analyzeReview($review);
        } catch (Throwable $exception) {
            $this->diagnosticsLogger->warning('greplio.review_reportability.sync_auto_analysis_failed', [
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'exception_class' => $exception::class,
                'message' => str($this->safeExceptionMessage($exception))->limit(180, '')->toString(),
            ]);
        }
    }

    private function storeReviewProviderPayloads(Location $location, ReviewProviderInterface $provider, ReviewSyncRun $syncRun, mixed $externalTaskId): void
    {
        if (! $provider instanceof ProvidesReviewRawPayloads || $provider->providerSlug() !== 'dataforseo') {
            return;
        }

        $taskGetResponse = $provider->latestReviewTaskGetResponse();
        $taskId = filled($externalTaskId) ? (string) $externalTaskId : $syncRun->raw_task_id;

        if ($taskGetResponse !== null) {
            $this->providerRawPayloadService->store(
                $location->tenant,
                $location,
                $provider->providerSlug(),
                'reviews_task_get_response',
                $taskGetResponse,
                $syncRun,
                $taskId,
            );
        }

        foreach ($provider->latestReviewResultSummaries() as $resultSummary) {
            $this->providerRawPayloadService->store(
                $location->tenant,
                $location,
                $provider->providerSlug(),
                'reviews_result_summary',
                $resultSummary,
                $syncRun,
                $taskId,
                $this->externalResultObjectId($resultSummary),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $reviewData
     */
    private function storeReviewItemPayload(Location $location, ReviewProviderInterface $provider, Review $review, array $reviewData, ?string $externalTaskId): ?string
    {
        if ($provider->providerSlug() !== 'dataforseo' || ! is_array($reviewData['raw_payload'] ?? null)) {
            return null;
        }

        $payload = $reviewData['raw_payload'];
        $storedPayload = $this->providerRawPayloadService->store(
            $location->tenant,
            $location,
            $provider->providerSlug(),
            'review_item',
            $payload,
            $review,
            $externalTaskId,
            $review->external_review_id,
        );

        return $storedPayload?->payload_hash ?? $this->providerRawPayloadService->sanitizedHash($payload);
    }

    /**
     * @param  array<string, mixed>  $resultSummary
     */
    private function externalResultObjectId(array $resultSummary): ?string
    {
        $externalObjectId = data_get($resultSummary, 'place_id')
            ?? data_get($resultSummary, 'cid')
            ?? data_get($resultSummary, 'feature_id');

        return filled($externalObjectId) ? (string) $externalObjectId : null;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<int, string>
     */
    private function industryKeywords(Location $location, array $options): array
    {
        return array_values(array_filter(array_unique(array_merge(
            $this->industryOnboardingPackService->industryKeywordsForTenant($location->tenant),
            $options['industry_keywords'] ?? [],
        ))));
    }
}
