<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\LocationDisplayTruthService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Step 26A — small, verified context packet.
 *
 * Only facts Greplio already holds are passed to the engine: the review, the
 * trusted business identity, existing replies, the persisted issue history and
 * the current recovery playbook. No raw research content, no provider
 * internals, no unbounded dumps.
 */
class CustomerIssueContextBuilder
{
    private const REVIEW_TEXT_LIMIT = 1500;

    private const REPLY_TEXT_LIMIT = 600;

    public function __construct(
        private readonly LocationDisplayTruthService $locationTruth,
        private readonly CustomerIssueRecurrenceService $recurrence,
        private readonly CustomerRecoveryPlaybookService $playbook,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Review $review): array
    {
        $review->loadMissing(['location']);
        $location = $review->location;
        $display = $this->locationTruth->display($location);
        $playbook = $this->playbook->current();

        return [
            'review' => [
                'rating' => $review->rating,
                'rating_max' => $review->rating_max ?: 5,
                'language' => $review->displayed_review_text_language
                    ?: $review->original_language
                    ?: $review->provider_review_language,
                'reviewer' => $this->reviewerFirstName($review->reviewer_name),
                'received_at' => $this->date($review->reviewed_at),
                'has_written_text' => filled($review->review_text),
                'text' => filled($review->review_text)
                    ? Str::limit((string) $review->review_text, self::REVIEW_TEXT_LIMIT)
                    : null,
                'is_rating_only' => blank($review->review_text),
            ],
            'business' => [
                'name' => $display['name'] ?? $this->locationName($location),
                'locality' => $display['locality'],
                'category' => $this->verifiedCategory($review),
                'verified_address' => $display['source'] === LocationDisplayTruthService::SOURCE_STORED
                    ? null
                    : $display['address'],
            ],
            'owner_reply' => $this->ownerReply($review),
            'greplio_suggested_reply' => $this->suggestedReply($review),
            'recent_issue_history' => $this->recurrence->contextForLocation($review),
            'playbook' => [
                'version' => $playbook['version'],
                'recovery_principles' => $playbook['guidance']['recovery_principles'] ?? [],
                'escalation_ladder' => $playbook['guidance']['escalation_ladder'] ?? [],
                'policy_thresholds' => $playbook['guidance']['policy_thresholds'] ?? [],
            ],
            'taxonomy' => CustomerIssueCode::all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ownerReply(Review $review): array
    {
        $text = $review->owner_reply_text ?: $review->owner_answer;

        return [
            'exists' => (bool) ($review->is_answered || $review->has_owner_answer || filled($text)),
            'text' => filled($text) ? Str::limit((string) $text, self::REPLY_TEXT_LIMIT) : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function suggestedReply(Review $review): ?array
    {
        $draft = ReviewReplyDraft::query()
            ->where('review_id', $review->id)
            ->whereNotNull('draft_text')
            ->latest('id')
            ->first();

        if ($draft === null) {
            return null;
        }

        return [
            'text' => Str::limit((string) $draft->draft_text, self::REPLY_TEXT_LIMIT),
            'tone' => $draft->tone,
            'strategy' => $draft->reply_strategy,
            'human_escalation_expected' => (bool) $draft->requires_human_escalation,
        ];
    }

    private function verifiedCategory(Review $review): ?string
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('location_id', $review->location_id)
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->first();

        $category = trim((string) ($snapshot?->primary_category ?? ''));

        return $category === '' ? null : $category;
    }

    private function reviewerFirstName(?string $name): ?string
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        return Str::before($name, ' ');
    }

    private function locationName(?Location $location): ?string
    {
        $name = trim((string) ($location?->getAttribute('name') ?? ''));

        return $name === '' ? null : $name;
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return rescue(fn (): string => Carbon::parse($value)->toDateString(), null, false);
    }
}
