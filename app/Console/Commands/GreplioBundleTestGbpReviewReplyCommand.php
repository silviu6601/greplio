<?php

namespace App\Console\Commands;

use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\BundleSocial\BundleGoogleReviewClient;
use App\Services\Greplio\BundleSocial\BundleSocialClientException;
use App\Services\Greplio\BundleSocial\LocationSocialDestinationResolver;
use App\Services\Greplio\BundleSocial\ResolvedSocialDestination;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('greplio:bundle-test-gbp-review-reply
    {--dry-run : Inspect routing and safety config without making any Bundle HTTP call}
    {--import-reviews : Trigger a Bundle Google Business review import}
    {--list-reviews : List imported Bundle Google Business reviews}
    {--real-reply : Create or update an owner reply through Bundle}
    {--delete-reply : Delete an owner reply through Bundle}
    {--allow-overwrite : Allow a real reply to overwrite an existing owner reply}
    {--team-id= : Bundle teamId override}
    {--greplio-location-id= : Greplio location ID}
    {--bundle-review-id= : Bundle imported review id}
    {--reply-text= : Safe test reply text}')]
#[Description('Controlled DEV-only Bundle.social Google Business review reply capability test.')]
class GreplioBundleTestGbpReviewReplyCommand extends Command
{
    private const DEFAULT_REPLY = 'Thank you for sharing your feedback. We appreciate you taking the time to review our demo profile.';

    private const IMPORT_COUNT = 100;

    public function handle(
        BundleGoogleReviewClient $reviewClient,
        LocationSocialDestinationResolver $destinationResolver,
    ): int {
        $environment = app()->environment();

        if ($environment === 'production') {
            return $this->finish([
                'error' => 'This command refuses to run in production.',
            ], self::FAILURE);
        }

        $mode = $this->resolveMode();

        if ($mode === null) {
            return $this->finish([
                'error' => 'Choose exactly one mode: --dry-run, --import-reviews, --list-reviews, --real-reply, or --delete-reply.',
            ], self::FAILURE);
        }

        $realReplyAllowed = $this->realReplyAllowed();

        if (in_array($mode, ['real_reply', 'delete_reply'], true) && ! $realReplyAllowed) {
            return $this->finish([
                'error' => 'Real review reply and delete operations are blocked because GREPLIO_ALLOW_REAL_GBP_REVIEW_REPLY_TEST is not true.',
            ], self::FAILURE);
        }

        try {
            $target = $this->resolveTarget(
                $this->nullableOption('greplio-location-id'),
                $this->nullableOption('team-id'),
                $destinationResolver,
            );
        } catch (SocialRoutingException|RuntimeException $exception) {
            return $this->finish([
                'error' => $exception->getMessage(),
            ], self::FAILURE);
        }

        if ($mode === 'dry_run') {
            return $this->finish([
                'mode' => 'dry_run',
                'environment' => $environment,
                'real_reply_allowed' => $realReplyAllowed,
                'bundle' => $this->safeBundleConfig(),
                'target' => $this->safeTarget($target),
                'local_mapping_count' => $this->localMappingCount($target),
                'http_calls' => 0,
            ], self::SUCCESS);
        }

        if (! $this->bundleIsConfigured()) {
            return $this->finish([
                'error' => 'Bundle.social is not fully configured for external calls.',
            ], self::FAILURE);
        }

        $teamId = $target['team_id'];

        try {
            if ($mode === 'import_reviews') {
                return $this->finish([
                    'mode' => 'import_reviews',
                    'team_id' => $teamId,
                    'import' => $this->safeImport($reviewClient->startImport([
                        'teamId' => $teamId,
                        'count' => self::IMPORT_COUNT,
                    ])),
                ], self::SUCCESS);
            }

            if ($mode === 'list_reviews') {
                $page = $reviewClient->reviews([
                    'teamId' => $teamId,
                    'limit' => 100,
                    'offset' => 0,
                ]);

                return $this->finish([
                    'mode' => 'list_reviews',
                    'team_id' => $teamId,
                    'total' => $page['total'] ?? 0,
                    'limit' => $page['limit'] ?? null,
                    'remaining_capacity' => $page['remainingCapacity'] ?? null,
                    'reviews' => array_map(
                        fn (array $review): array => $this->safeReview($review),
                        array_values(array_filter(
                            (array) ($page['reviews'] ?? []),
                            fn (mixed $review): bool => is_array($review),
                        )),
                    ),
                ], self::SUCCESS);
            }

            if ($mode === 'real_reply' || $mode === 'delete_reply') {
                return $this->handleReviewWrite($mode, $target, $reviewClient, (bool) $this->option('allow-overwrite'));
            }
        } catch (BundleSocialClientException $exception) {
            return $this->finish([
                'mode' => $mode,
                'team_id' => $teamId,
                'error' => $exception->getMessage(),
            ], self::FAILURE);
        }

        return $this->finish([
            'error' => 'No recognized mode was selected.',
        ], self::FAILURE);
    }

    /**
     * @param  array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}  $target
     */
    private function handleReviewWrite(
        string $mode,
        array $target,
        BundleGoogleReviewClient $reviewClient,
        bool $allowOverwrite,
    ): int {
        if ($target['routing'] === null || $target['location'] === null) {
            return $this->finish([
                'mode' => $mode,
                'error' => 'Real review reply and delete operations require a verified --greplio-location-id destination.',
            ], self::FAILURE);
        }

        $bundleReviewId = $this->nullableOption('bundle-review-id');

        if (blank($bundleReviewId)) {
            return $this->finish([
                'mode' => $mode,
                'error' => 'A --bundle-review-id is required for real review reply and delete operations.',
            ], self::FAILURE);
        }

        try {
            $review = $reviewClient->review((string) $bundleReviewId, $target['team_id']);
        } catch (BundleSocialClientException $exception) {
            return $this->finish([
                'mode' => $mode,
                'bundle_review_id' => $bundleReviewId,
                'error' => $exception->getMessage(),
            ], self::FAILURE);
        }

        if ($mode === 'real_reply') {
            $guard = $this->guardRealReply($review, $target, $allowOverwrite);

            if ($guard['error'] !== null) {
                return $this->finish([
                    'mode' => $mode,
                    'bundle_review_id' => $bundleReviewId,
                    'guard' => $guard,
                    'error' => $guard['error'],
                ], self::FAILURE);
            }

            $replyText = $this->nullableOption('reply-text') ?? self::DEFAULT_REPLY;

            try {
                $result = $reviewClient->reply((string) $bundleReviewId, [
                    'teamId' => $target['team_id'],
                    'comment' => $replyText,
                ]);
                $verified = $reviewClient->review((string) $bundleReviewId, $target['team_id']);
            } catch (BundleSocialClientException $exception) {
                return $this->finish([
                    'mode' => $mode,
                    'bundle_review_id' => $bundleReviewId,
                    'error' => $exception->getMessage(),
                ], self::FAILURE);
            }

            return $this->finish([
                'mode' => $mode,
                'team_id' => $target['team_id'],
                'bundle_review_id' => $bundleReviewId,
                'external_review_id' => $result['externalReviewId'] ?? $review['externalReviewId'] ?? null,
                'reply_text' => $replyText,
                'reply_verified' => filled($verified['reviewReplyComment'] ?? null),
                'result_reply_comment' => $result['reviewReplyComment'] ?? null,
                'guard' => $guard,
            ], self::SUCCESS);
        }

        if (! filled($review['reviewReplyComment'] ?? null)) {
            return $this->finish([
                'mode' => 'delete_reply',
                'bundle_review_id' => $bundleReviewId,
                'deleted' => false,
                'reason' => 'The imported review does not currently have an owner reply.',
            ], self::SUCCESS);
        }

        try {
            $result = $reviewClient->deleteReply((string) $bundleReviewId, [
                'teamId' => $target['team_id'],
            ]);
            $verified = $reviewClient->review((string) $bundleReviewId, $target['team_id']);
        } catch (BundleSocialClientException $exception) {
            return $this->finish([
                'mode' => 'delete_reply',
                'bundle_review_id' => $bundleReviewId,
                'error' => $exception->getMessage(),
            ], self::FAILURE);
        }

        return $this->finish([
            'mode' => 'delete_reply',
            'bundle_review_id' => $bundleReviewId,
            'deleted' => blank($verified['reviewReplyComment'] ?? null),
            'result_reply_comment' => $result['reviewReplyComment'] ?? null,
        ], self::SUCCESS);
    }

    /**
     * @param  array<string, mixed>  $review
     * @param  array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}  $target
     * @return array<string, mixed>
     */
    private function guardRealReply(array $review, array $target, bool $allowOverwrite): array
    {
        $guard = [
            'bundle_review_id' => $review['id'] ?? null,
            'external_review_id' => $review['externalReviewId'] ?? null,
            'rating' => $this->ratingInt($review['starRating'] ?? null),
            'existing_owner_reply' => filled($review['reviewReplyComment'] ?? null),
            'rating_allowed' => $this->ratingInt($review['starRating'] ?? null) >= 4,
            'local_review_found' => false,
            'risk_alert_found' => false,
            'reportable_found' => false,
            'error' => null,
        ];

        if ($guard['existing_owner_reply'] && ! $allowOverwrite) {
            $guard['error'] = 'The imported review already has an owner reply. Pass --allow-overwrite explicitly to overwrite it.';

            return $guard;
        }

        if (! $guard['rating_allowed']) {
            $guard['error'] = 'This DEV test command only allows owner replies to 4-star or 5-star reviews.';

            return $guard;
        }

        $localReview = $this->localReviewForBundleReview($target, $review);

        if ($localReview !== null) {
            $guard['local_review_found'] = true;
            $guard['local_review_id'] = $localReview->id;
            $guard['local_has_owner_reply'] = $localReview->has_owner_answer
                || $localReview->is_answered
                || filled($localReview->owner_answer)
                || filled($localReview->owner_reply_text);

            if ($guard['local_has_owner_reply'] && ! $allowOverwrite) {
                $guard['error'] = 'The matching Greplio review already has an owner reply. Pass --allow-overwrite explicitly to overwrite it.';

                return $guard;
            }

            $guard['risk_alert_found'] = ReviewRiskAlert::query()
                ->where('review_id', $localReview->id)
                ->where('status', ReviewRiskAlertStatus::OPEN)
                ->exists();

            if ($guard['risk_alert_found']) {
                $guard['error'] = 'The matching Greplio review has an open risk alert and is blocked from this DEV auto-reply test.';

                return $guard;
            }

            $reportableStatus = ReviewReportabilityAnalysis::query()
                ->where('review_id', $localReview->id)
                ->latest('updated_at')
                ->value('status');

            $guard['reportable_status'] = $reportableStatus;
            $guard['reportable_found'] = in_array($reportableStatus, [
                ReviewReportabilityStatus::LIKELY_REPORTABLE,
                ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
                ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            ], true);

            if ($guard['reportable_found']) {
                $guard['error'] = 'The matching Greplio review has a reportability flag and is blocked from this DEV auto-reply test.';
            }
        }

        return $guard;
    }

    /**
     * @param  array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}  $target
     * @param  array<string, mixed>  $bundleReview
     */
    private function localReviewForBundleReview(array $target, array $bundleReview): ?Review
    {
        if ($target['location'] === null) {
            return null;
        }

        $externalReviewId = (string) ($bundleReview['externalReviewId'] ?? '');
        $bundleReviewId = (string) ($bundleReview['id'] ?? '');

        $mapping = ReviewProviderMapping::query()
            ->where('location_id', $target['location']->id)
            ->where('provider', 'bundlesocial')
            ->where(function ($query) use ($bundleReviewId, $externalReviewId): void {
                $query->where('provider_review_id', $bundleReviewId)
                    ->orWhere('external_review_id', $externalReviewId);
            })
            ->first();

        if ($mapping !== null && filled($mapping->greplio_review_id)) {
            return Review::query()->find($mapping->greplio_review_id);
        }

        if ($externalReviewId === '') {
            return null;
        }

        return Review::query()
            ->where('location_id', $target['location']->id)
            ->where('external_review_id', $externalReviewId)
            ->first();
    }

    private function resolveMode(): ?string
    {
        $modes = array_filter([
            'dry_run' => (bool) $this->option('dry-run'),
            'import_reviews' => (bool) $this->option('import-reviews'),
            'list_reviews' => (bool) $this->option('list-reviews'),
            'real_reply' => (bool) $this->option('real-reply'),
            'delete_reply' => (bool) $this->option('delete-reply'),
        ]);

        if (count($modes) > 1) {
            return null;
        }

        if ($modes === []) {
            return 'dry_run';
        }

        return (string) array_key_first($modes);
    }

    private function realReplyAllowed(): bool
    {
        return filter_var(env('GREPLIO_ALLOW_REAL_GBP_REVIEW_REPLY_TEST'), FILTER_VALIDATE_BOOL) === true;
    }

    /**
     * @return array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}
     */
    private function resolveTarget(
        ?string $locationId,
        ?string $teamId,
        LocationSocialDestinationResolver $destinationResolver,
    ): array {
        $location = null;
        $routing = null;

        if (filled($locationId)) {
            $location = Location::query()->find($locationId);

            if ($location === null) {
                throw new SocialRoutingException('No Greplio location was found for the supplied id.');
            }

            $routing = $destinationResolver->resolvePrimaryDestination($location, 'GOOGLE_BUSINESS');

            if (blank($routing->workspace->external_team_id)) {
                throw new SocialRoutingException('The resolved social workspace has no Bundle team id.');
            }

            if (filled($teamId) && $teamId !== $routing->workspace->external_team_id) {
                throw new SocialRoutingException('The supplied team id does not match the verified location destination.');
            }

            $teamId = $routing->workspace->external_team_id;
        }

        if (blank($teamId)) {
            throw new RuntimeException('A --team-id or a mapped --greplio-location-id is required.');
        }

        return [
            'team_id' => (string) $teamId,
            'location' => $location,
            'routing' => $routing,
        ];
    }

    private function bundleIsConfigured(): bool
    {
        return (bool) config('services.bundle_social.enabled')
            && filled(config('services.bundle_social.base_url'))
            && filled(config('services.bundle_social.api_key'));
    }

    /**
     * @return array<string, bool|string>
     */
    private function safeBundleConfig(): array
    {
        return [
            'enabled' => (bool) config('services.bundle_social.enabled'),
            'base_url_configured' => filled(config('services.bundle_social.base_url')),
            'api_key_present' => filled(config('services.bundle_social.api_key')),
        ];
    }

    /**
     * @param  array<string, mixed>  $import
     * @return array<string, mixed>
     */
    private function safeImport(array $import): array
    {
        return [
            'id' => $import['id'] ?? null,
            'team_id' => $import['teamId'] ?? null,
            'social_account_id' => $import['socialAccountId'] ?? null,
            'requested_count' => $import['requestedCount'] ?? null,
            'status' => $import['status'] ?? null,
            'reviews_imported' => $import['reviewsImported'] ?? 0,
            'error' => $import['error'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $review
     * @return array<string, mixed>
     */
    private function safeReview(array $review): array
    {
        return [
            'id' => $review['id'] ?? null,
            'external_review_id' => $review['externalReviewId'] ?? null,
            'social_account_id' => $review['socialAccountId'] ?? null,
            'team_id' => $review['teamId'] ?? null,
            'reviewer_display_name' => $review['reviewerDisplayName'] ?? null,
            'star_rating' => $review['starRating'] ?? null,
            'rating_int' => $this->ratingInt($review['starRating'] ?? null),
            'has_owner_reply' => filled($review['reviewReplyComment'] ?? null),
            'owner_reply_preview' => $this->preview($review['reviewReplyComment'] ?? null),
            'comment_preview' => $this->preview($review['comment'] ?? null),
        ];
    }

    /**
     * @param  array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}  $target
     * @return array<string, mixed>
     */
    private function safeTarget(array $target): array
    {
        $routing = $target['routing'];

        return array_filter([
            'team_id' => $target['team_id'],
            'team_name' => $routing?->workspace->name,
            'greplio_location_id' => $target['location']?->id,
            'greplio_location_name' => $target['location']?->name,
            'bundle_social_account_id' => $routing?->connection->external_social_account_id,
            'provider_channel_id' => $routing?->channelId(),
            'binding_status' => $routing?->binding->status,
            'connection_status' => $routing?->connection->status,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array{team_id: string, location: ?Location, routing: ?ResolvedSocialDestination}  $target
     */
    private function localMappingCount(array $target): int
    {
        if ($target['location'] === null) {
            return 0;
        }

        return ReviewProviderMapping::query()
            ->where('location_id', $target['location']->id)
            ->where('provider', 'bundlesocial')
            ->count();
    }

    private function ratingInt(?string $rating): int
    {
        return match ($rating) {
            'ONE' => 1,
            'TWO' => 2,
            'THREE' => 3,
            'FOUR' => 4,
            'FIVE' => 5,
            default => 0,
        };
    }

    private function preview(?string $text): ?string
    {
        if (! is_string($text) || trim($text) === '') {
            return null;
        }

        return mb_strimwidth(trim($text), 0, 140, '...');
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function finish(array $summary, int $exitCode): int
    {
        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $exitCode;
    }

    private function nullableOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
