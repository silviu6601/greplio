<?php

namespace App\Console\Commands;

use App\Models\ProviderRawPayload;
use App\Models\Review;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

#[Signature('greplio:anonymize-review-personal-data {--tenant-id=} {--review-id=} {--external-review-id=} {--dry-run}')]
#[Description('Redact reviewer personal fields from a review and matching provider raw payloads.')]
class GreplioAnonymizeReviewPersonalDataCommand extends Command
{
    public function handle(): int
    {
        if (blank($this->option('tenant-id'))) {
            $this->error('The --tenant-id option is required.');

            return self::FAILURE;
        }

        if (blank($this->option('review-id')) && blank($this->option('external-review-id'))) {
            $this->error('Provide --review-id or --external-review-id.');

            return self::FAILURE;
        }

        $tenantId = (int) $this->option('tenant-id');
        $review = Review::query()
            ->where('tenant_id', $tenantId)
            ->when(filled($this->option('review-id')), fn (Builder $query): Builder => $query->whereKey((int) $this->option('review-id')))
            ->when(filled($this->option('external-review-id')), fn (Builder $query): Builder => $query->where('external_review_id', (string) $this->option('external-review-id')))
            ->first();

        if ($review === null) {
            $this->error('No matching review was found for that tenant.');

            return self::FAILURE;
        }

        $matchingPayloads = ProviderRawPayload::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('payload_type', ['review_item', 'reviews_task_get_response'])
            ->where(function (Builder $query) use ($review): void {
                $query
                    ->where(function (Builder $query) use ($review): void {
                        $query
                            ->where('source_type', 'Review')
                            ->where('source_id', $review->id);
                    })
                    ->orWhere('external_object_id', $review->external_review_id)
                    ->orWhere(function (Builder $query) use ($review): void {
                        $query
                            ->where('payload_type', 'reviews_task_get_response')
                            ->where('location_id', $review->location_id);
                    });
            });

        $payloadCount = (clone $matchingPayloads)->count();

        if ($this->option('dry-run')) {
            $this->info("Review personal data would be redacted for 1 review and {$payloadCount} raw payload records.");

            return self::SUCCESS;
        }

        $review->forceFill([
            'reviewer_name' => '[redacted]',
            'reviewer_profile_url' => null,
            'reviewer_profile_image_url' => null,
        ])->save();

        $updatedPayloads = 0;

        $matchingPayloads->orderBy('id')->chunkById(100, function ($payloads) use ($review, &$updatedPayloads): void {
            foreach ($payloads as $payload) {
                $payloadJson = $payload->payload_json ?? [];

                if (! is_array($payloadJson)) {
                    continue;
                }

                [$redactedPayload, $changed] = $this->redactPayload($payloadJson, $review->external_review_id);

                if ($changed) {
                    $payload->forceFill([
                        'payload_json' => $redactedPayload,
                    ])->save();
                    $updatedPayloads++;
                }
            }
        });

        $this->info("Review personal data redacted for 1 review and {$updatedPayloads} raw payload records.");

        return self::SUCCESS;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array{0: array<mixed>, 1: bool}
     */
    private function redactPayload(array $payload, string $externalReviewId): array
    {
        $changed = false;

        if (($payload['review_id'] ?? null) === $externalReviewId || ($payload['external_review_id'] ?? null) === $externalReviewId) {
            foreach (['profile_name', 'profile_url', 'profile_image_url'] as $field) {
                if (array_key_exists($field, $payload)) {
                    $payload[$field] = '[redacted]';
                    $changed = true;
                }
            }
        }

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                [$payload[$key], $childChanged] = $this->redactPayload($value, $externalReviewId);
                $changed = $changed || $childChanged;
            }
        }

        return [$payload, $changed];
    }
}
