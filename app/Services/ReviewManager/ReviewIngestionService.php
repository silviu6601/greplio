<?php

namespace App\Services\ReviewManager;

use App\Models\BusinessReview;
use App\Models\BusinessReviewImport;
use App\Models\Location;
use App\Services\GoogleBusiness\BundleSocialClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class ReviewIngestionService
{
    public function __construct(
        private readonly BundleSocialClient $client,
        private readonly SensitiveReviewGuard $sensitivity,
    ) {}

    public function startImport(Location $location, int $count = 50): BusinessReviewImport
    {
        $this->assertConnected($location);

        $pending = $location->businessReviewImports()
            ->whereIn('status', ['pending', 'fetching_reviews'])
            ->latest('id')
            ->first();

        if ($pending instanceof BusinessReviewImport) {
            return $pending;
        }

        $response = $this->client->startGoogleReviewsImport(
            (string) $location->bundle_team_id,
            max(1, min(250, $count)),
        );
        $importId = (string) data_get($response, 'importId', '');
        $status = strtolower((string) data_get($response, 'status', 'pending'));

        return BusinessReviewImport::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider_import_id' => $importId,
            'status' => $status,
            'requested_count' => max(1, min(250, $count)),
            'started_at' => now(),
            'last_polled_at' => now(),
        ]);
    }

    public function poll(BusinessReviewImport $import): BusinessReviewImport
    {
        if ($import->isFinished()) {
            return $import;
        }

        $location = $import->location;
        $this->assertConnected($location);

        $response = $this->client->getGoogleReviewsImportStatus(
            (string) $location->bundle_team_id,
            $import->provider_import_id !== '' ? $import->provider_import_id : null,
        );
        $status = strtolower((string) data_get($response, 'status', $import->status));
        $import->forceFill([
            'status' => $status,
            'imported_count' => (int) data_get($response, 'importedCount', $import->imported_count),
            'completed_at' => in_array($status, ['completed', 'failed'], true) ? now() : null,
            'failure_code' => $status === 'failed' ? (string) data_get($response, 'failureCode') : null,
            'failure_message' => $status === 'failed' ? (string) data_get($response, 'failureMessage') : null,
            'last_polled_at' => now(),
        ])->save();

        if ($status === 'completed') {
            $this->refresh($location);
        }

        return $import;
    }

    public function refresh(Location $location): int
    {
        $this->assertConnected($location);
        $response = $this->client->listGoogleReviews((string) $location->bundle_team_id);
        $rows = (array) data_get($response, 'reviews', []);

        return $this->applyRows($location, $rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function applyRows(Location $location, array $rows): int
    {
        $saved = 0;

        foreach ($rows as $row) {
            $externalId = (string) data_get($row, 'externalReviewId', '');

            if ($externalId === '') {
                continue;
            }

            $deletedAt = data_get($row, 'deletedAt');
            $classification = $this->sensitivity->classify((string) data_get($row, 'comment'));
            $contentHash = hash('sha256', json_encode([
                'rating' => data_get($row, 'starRating'),
                'text' => data_get($row, 'comment'),
                'owner_reply' => data_get($row, 'reviewReplyComment'),
                'updated_at' => data_get($row, 'updateTime'),
            ], JSON_UNESCAPED_UNICODE));

            $attributes = [
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'provider' => 'bundle_social',
                'provider_review_id' => (string) data_get($row, 'id', ''),
                'external_review_id' => $externalId,
                'social_account_id' => (string) data_get($row, 'socialAccountId', ''),
                'rating' => data_get($row, 'starRating') !== null ? (int) data_get($row, 'starRating') : null,
                'text' => data_get($row, 'comment'),
                'language' => $this->sensitivity->language((string) data_get($row, 'comment')),
                'reviewer_display_name' => data_get($row, 'reviewerDisplayName'),
                'reviewer_profile_photo_url' => data_get($row, 'reviewerProfilePhotoUrl'),
                'review_created_at' => $this->date(data_get($row, 'createTime')),
                'review_updated_at' => $this->date(data_get($row, 'updateTime')),
                'owner_reply' => data_get($row, 'reviewReplyComment'),
                'owner_reply_updated_at' => $this->date(data_get($row, 'reviewReplyUpdatedAt')),
                'review_reply_state' => data_get($row, 'reviewReplyState'),
                'content_hash' => $contentHash,
                'attention_required' => $classification['attention_required'],
                'sensitivity' => $classification['level'],
                'evidence' => [
                    'provenance' => 'bundle_social_reviews_import',
                    'provider_review_id' => (string) data_get($row, 'id', ''),
                    'external_review_id' => $externalId,
                    'imported_at' => now()->toIso8601String(),
                ],
                'last_synced_at' => now(),
            ];

            $existing = BusinessReview::withTrashed()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->getKey())
                ->where('external_review_id', $externalId)
                ->first();

            if ($existing instanceof BusinessReview) {
                if ($deletedAt !== null) {
                    $existing->forceFill(['review_reply_state' => 'deleted', 'last_synced_at' => now()])->save();
                    $existing->delete();
                    $saved++;

                    continue;
                }

                if ($existing->owner_reply_updated_at !== null
                    && $this->date(data_get($row, 'reviewReplyUpdatedAt'))?->lt($existing->owner_reply_updated_at)) {
                    unset($attributes['owner_reply'], $attributes['owner_reply_updated_at'], $attributes['review_reply_state']);
                }

                $existing->restore();
                $existing->forceFill($attributes)->save();
                $saved++;

                continue;
            }

            if ($deletedAt !== null) {
                continue;
            }

            $review = BusinessReview::query()->create($attributes);

            if (filled($review->owner_reply)) {
                $review->forceFill(['reply_status' => 'answered'])->save();
            }

            $saved++;
        }

        return $saved;
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function assertConnected(Location $location): void
    {
        if (! $location->isGoogleConnected() || blank($location->bundle_team_id)) {
            throw new \LogicException('The Google business is not connected.');
        }
    }
}
