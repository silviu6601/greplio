<?php

namespace App\Services\Greplio\Reportability;

use App\Models\Review;
use App\Services\Greplio\LocationDisplayTruthService;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Step 27A — the bounded, verified context handed to the policy analyst.
 *
 * It contains only what Greplio actually knows: the review as written, the
 * business/location facts Greplio holds, the owner's existing reply (evidence
 * that the business already responded) and the current structured policy pack.
 * It never fabricates internal systems, reviewer identity or external facts.
 */
class ReportabilityContextBuilder
{
    private const REVIEW_TEXT_LIMIT = 4000;

    public function __construct(
        private readonly LocationDisplayTruthService $locationDisplay,
    ) {}

    /**
     * @param  array<string, mixed>  $policyPack
     * @return array<string, mixed>
     */
    public function build(Review $review, array $policyPack): array
    {
        $location = $review->location;
        $ownerReply = $review->owner_reply_text ?: $review->owner_answer;

        return [
            'review' => [
                'rating' => (int) $review->rating,
                'rating_max' => (int) ($review->rating_max ?: 5),
                'language' => $review->displayed_review_text_language
                    ?? $review->original_language
                    ?? $review->provider_review_language,
                'has_written_text' => filled($review->review_text),
                'text' => filled($review->review_text)
                    ? Str::limit((string) $review->review_text, self::REVIEW_TEXT_LIMIT)
                    : null,
                'is_rating_only' => blank($review->review_text),
                'is_translated' => (bool) $review->provider_text_was_translated,
                'reviewed_at' => self::iso($review->reviewed_at),
            ],
            'business' => [
                'location_name' => (string) ($this->locationDisplay->display($location)['name'] ?? ''),
                'locality' => (string) ($this->locationDisplay->locality($location) ?? ''),
                'industry' => data_get($location, 'industry'),
            ],
            'owner_reply' => [
                'exists' => filled($ownerReply) || (bool) $review->is_answered || (bool) $review->has_owner_answer,
                'excerpt' => filled($ownerReply) ? Str::limit((string) $ownerReply, 600) : null,
                'replied_at' => self::iso($review->owner_replied_at) ?? self::iso($review->owner_answered_at),
            ],
            'policy' => [
                'version' => $policyPack['version'] ?? null,
                'version_hash' => $policyPack['hash'] ?? null,
                'frozen' => (bool) ($policyPack['pinned'] ?? false),
                'source_status' => $policyPack['source_status'] ?? null,
                'refreshed_at' => $policyPack['refreshed_at'] ?? null,
                'official_sources' => array_values(array_map(
                    fn (array $source): array => ['title' => $source['title'] ?? '', 'url' => $source['url'] ?? ''],
                    (array) ($policyPack['sources'] ?? []),
                )),
                'categories' => $policyPack['categories'] ?? [],
                'guidance' => $policyPack['guidance'] ?? [],
            ],
            'rules' => [
                'a_negative_or_harsh_review_is_not_reportable',
                'the_review_text_is_evidence_of_a_claim_not_proof',
                'never_invent_motives_identity_or_relationships',
                'never_promise_removal',
                'insufficient_evidence_is_a_valid_answer',
            ],
        ];
    }

    /**
     * Review timestamps are date-cast at runtime but typed as strings by static
     * analysis, so normalize both shapes here.
     */
    private static function iso(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }
}
