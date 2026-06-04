<?php

namespace App\Services\Greplio;

use App\Constants\ReviewSyncStatus;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewProviders\Contracts\ProvidesReviewSyncMetadata;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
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
            [$newReviewsCount, $updatedReviewsCount] = $this->upsertReviews($location, $provider, $identity, $reviews, $options);
            $providerSyncRunData = $this->providerSyncRunData($provider);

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
            'task_id' => $syncRun->raw_task_id,
            'raw_task_id' => $syncRun->raw_task_id,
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
    private function upsertReviews(Location $location, ReviewProviderInterface $provider, ?ExternalLocationIdentity $identity, array $reviews, array $options): array
    {
        return DB::transaction(function () use ($location, $provider, $identity, $reviews, $options): array {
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
                        'reviewed_at',
                        'owner_reply_text',
                        'owner_replied_at',
                        'is_answered',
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

                $this->reviewRiskClassifier->classify(
                    $review,
                    $this->industryKeywords($location, $options),
                );

                $this->reviewReplyDraftService->createDraftForReview($review, array_merge($options, [
                    'tenant' => $location->tenant,
                ]));

                if (! $reviewAlreadyExists) {
                    $this->greplioAlertService->generateAlertsFromReview($review->refresh(), true);
                }
            }

            return [$newReviewsCount, $updatedReviewsCount];
        });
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
