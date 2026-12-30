<?php

namespace App\Services\ReviewManager;

use App\Models\BusinessPublicReview;
use App\Models\BusinessReview;
use App\Models\BusinessReviewImport;
use App\Models\BusinessTwinRun;
use App\Models\Location;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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
            ->whereIn('status', BusinessReviewImport::UNFINISHED)
            ->latest('id')
            ->first();

        if ($pending instanceof BusinessReviewImport) {
            return $pending;
        }

        try {
            $response = $this->client->startGoogleReviewsImport(
                (string) $location->bundle_team_id,
                max(1, min(250, $count)),
            );
        } catch (BundleSocialException $exception) {
            // One import per account: one is already running, so wait for that one.
            $response = $exception->status === 409 ? $this->runningImport($location) : null;

            if ($response === null) {
                throw $exception;
            }
        }
        $importId = (string) (data_get($response, 'importId') ?? data_get($response, 'id', ''));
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
        // Asked without an ID, the provider answers with the team's imports.
        if (is_array(data_get($response, 'imports'))) {
            $imports = collect($response['imports']);
            $response = $import->provider_import_id !== ''
                ? ($imports->firstWhere('id', $import->provider_import_id) ?? [])
                : ($imports->sortByDesc('createdAt')->first() ?? []);
        }

        $status = strtolower((string) data_get($response, 'status', $import->status));
        $reset = $status === 'rate_limited' ? $this->date(data_get($response, 'rateLimitResetAt')) : null;
        Cache::put('review-import-reset:'.$import->getKey(), $reset?->toIso8601String(), now()->addDays(2));
        // Read the list first: an import only counts as completed once its reviews are stored.
        if ($status === 'completed') {
            $this->refresh($location);
        }

        $import->forceFill([
            'status' => $status,
            'provider_import_id' => $import->provider_import_id ?: (string) data_get($response, 'id', ''),
            'imported_count' => (int) (data_get($response, 'reviewsImported') ?? data_get($response, 'importedCount', $import->imported_count)),
            'completed_at' => in_array($status, ['completed', 'failed'], true) ? now() : null,
            'failure_code' => $status === 'failed' ? (string) data_get($response, 'failureCode') : null,
            'failure_message' => $status === 'failed' ? (string) (data_get($response, 'error') ?? data_get($response, 'failureMessage')) : null,
            'last_polled_at' => now(),
        ])->save();

        return $import;
    }

    public function refresh(Location $location): int
    {
        $this->assertConnected($location);
        $saved = 0;

        // Bounded so a provider that keeps reporting more can never loop for ever.
        for ($offset = 0, $page = 0; $page < 20; $page++) {
            $response = $this->client->listGoogleReviews((string) $location->bundle_team_id, 250, $offset);
            $rows = (array) data_get($response, 'reviews', []);

            if (is_numeric(data_get($response, 'remainingCapacity'))) {
                Cache::put($this->capacityKey($location), (int) $response['remainingCapacity'], now()->addHours(26));
            }
            $saved += $this->applyRows($location, $rows);
            $offset += count($rows);

            if ($rows === [] || $offset >= (int) data_get($response, 'total', 0)) {
                break;
            }
        }

        return $saved;
    }

    /**
     * The provider lists only reviews it has imported from Google, and imports count against a monthly
     * allowance, so a new one is started at most once a day. Null means the allowance is used up.
     */
    public function synchronize(Location $location): ?BusinessReviewImport
    {
        $recent = $location->businessReviewImports()
            ->where('status', 'completed')
            ->where('completed_at', '>=', now()->subHours(20))
            ->latest('id')
            ->first();

        // Listing what is already imported is free and brings in edits, replies and the remaining
        // allowance. Before the first completed import there is nothing to list.
        if ($location->businessReviewImports()->where('status', 'completed')->exists()) {
            $this->refresh($location);
        }

        if ($recent instanceof BusinessReviewImport) {
            return $recent;
        }
        $count = $this->importCount($location);

        return $count === 0 ? null : $this->poll($this->startImport($location, $count));
    }

    /**
     * The provider counts new reviews against a monthly allowance and walks back into older ones to
     * fill the count, so the size follows how many new reviews are expected.
     */
    public function importCount(Location $location): int
    {
        $remaining = Cache::get($this->capacityKey($location));
        $largest = max(1, (int) config('services.review_manager.max_import_count', 50));
        $last = $location->businessReviewImports()->where('status', 'completed')->latest('id')->first();

        if ($last === null) {
            $count = $largest;
        } else {
            $since = $last->completed_at ?? $last->created_at;
            // What the public listing shows as published since the last import.
            $expected = BusinessPublicReview::query()->where('location_id', $location->getKey())->where('published_at', '>', $since)->count();
            $observed = BusinessTwinRun::query()->where('location_id', $location->getKey())->where('operation', 'public_reviews')
                ->whereIn('status', ['completed', 'partial'])->where('completed_at', '>', now()->subHours(48))->exists();
            // Every review of a full import was new: there are probably more waiting.
            $saturated = $last->imported_count >= $last->requested_count
                && $location->businessReviews()->where('review_created_at', '>', $since->copy()->subDays(2))->count() >= $last->requested_count;
            $count = match (true) {
                $saturated => $last->requested_count * 2,
                $expected > 0 => $expected + 2,
                // Nothing new is visible: take the smallest step rather than spend the allowance on history.
                $observed => 1,
                default => (int) config('services.review_manager.daily_import_count', 5),
            };
        }
        $count = max(1, min($largest, $count));

        return $remaining === null ? $count : max(0, min($count, (int) $remaining));
    }

    public function rateLimitReset(BusinessReviewImport $import): ?Carbon
    {
        return $this->date(Cache::get('review-import-reset:'.$import->getKey()));
    }

    private function capacityKey(Location $location): string
    {
        return 'review-import-capacity:'.$location->getKey();
    }

    /** @return ?array<string, mixed> */
    private function runningImport(Location $location): ?array
    {
        $response = $this->client->getGoogleReviewsImportStatus((string) $location->bundle_team_id);

        return collect((array) data_get($response, 'imports', []))
            ->first(fn (mixed $row): bool => in_array(strtolower((string) data_get($row, 'status')), BusinessReviewImport::UNFINISHED, true));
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
                'rating' => $this->rating(data_get($row, 'starRating')),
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
                    ...(array) BusinessReview::withTrashed()->where('location_id', $location->getKey())->where('external_review_id', $externalId)->first()?->evidence,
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

                $changed = $existing->text !== $attributes['text'] || $existing->rating !== $attributes['rating'];
                $existing->restore();
                $existing->forceFill($attributes)->save();
                $this->reconsiderDraft($existing, $changed);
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

    /** A draft written for an earlier wording must not be approved unseen; the owner's own words are kept. */
    private function reconsiderDraft(BusinessReview $review, bool $changed): void
    {
        if (filled($review->owner_reply)) {
            if (in_array($review->reply_status, ['unanswered', 'awaiting_approval', 'approved'], true)) {
                $review->forceFill(['reply_status' => 'answered'])->save();
            }

            return;
        }
        if (! $changed || ! in_array($review->reply_status, ['awaiting_approval', 'approved'], true)) {
            return;
        }
        $cleared = ['approved_reply' => null, 'approved_reply_hash' => null, 'approved_by' => null, 'approved_at' => null];
        $review->forceFill($cleared + (data_get($review->evidence, 'owner_edited')
            ? ['reply_status' => 'awaiting_approval', 'attention_required' => true]
            : ['reply_status' => 'unanswered', 'suggested_reply' => null, 'suggested_reply_hash' => null, 'suggested_reply_language' => null]))->save();
    }

    /** Google's ratings arrive as words (ONE to FIVE); older records used numbers. */
    private function rating(mixed $value): ?int
    {
        if (is_numeric($value)) {
            return (int) $value;
        }

        return ['ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5][strtoupper((string) $value)] ?? null;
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
