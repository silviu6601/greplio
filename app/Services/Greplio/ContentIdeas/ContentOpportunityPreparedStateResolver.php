<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;

/**
 * Step 34B — one canonical resolver for "has Greplio already prepared this?".
 *
 * A stored `prepared_as_post_id` is only a hint. The link must resolve to a
 * real Google Post row for the same tenant and location that still holds
 * publishable copy and has not already been published or archived.
 */
class ContentOpportunityPreparedStateResolver
{
    /** Publish states that mean a human is still expected to act on the draft. */
    public const AWAITING_HUMAN_STATUSES = [
        null,
        BundleGooglePostPublisher::STATUS_DRAFT,
        BundleGooglePostPublisher::STATUS_READY,
        BundleGooglePostPublisher::STATUS_SCHEDULED,
        BundleGooglePostPublisher::STATUS_SUBMITTED,
        BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
        BundleGooglePostPublisher::STATUS_PUBLISHING,
        BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION,
        BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE,
    ];

    /** A draft needs at least this much real copy to count as usable. */
    public const MIN_USABLE_COPY_LENGTH = 20;

    /** Distinctive-topic containment needed to tie a Google Post to an opportunity. */
    public const TOPIC_MATCH_THRESHOLD = 0.6;

    /** At least this many distinctive words must be shared. */
    public const MIN_SHARED_TOPIC_TOKENS = 2;

    /**
     * Words that describe the venue or the trade rather than the opportunity,
     * so they cannot make two different topics look like the same one.
     */
    private const GENERIC_TOPIC_TOKENS = [
        'rooftop', 'bar', 'bars', 'restaurant', 'lounge', 'club', 'cafe', 'shop', 'store', 'hotel',
        'clinic', 'dental', 'dentist', 'food', 'drink', 'drinks', 'experience', 'place', 'spot',
        'visit', 'guests', 'guest', 'people', 'business', 'local', 'city', 'area', 'location',
        'service', 'services', 'quality', 'option', 'options', 'new', 'current', 'photo', 'publish',
    ];

    public function __construct(
        private readonly ContentIdeaRepetitionGuard $guard,
    ) {}

    public function resolve(ContentIdea $idea, string $ideaText = ''): ContentOpportunityPreparedState
    {
        $linked = $this->linkedPost($idea);

        if ($linked !== null) {
            $verdict = $this->evaluate($idea, $linked);

            if ($verdict !== null) {
                return $verdict;
            }
        }

        $matched = $this->topicMatchedPost($idea, $ideaText);

        if ($matched !== null) {
            return $this->evaluate($idea, $matched) ?? ContentOpportunityPreparedState::worthPreparing();
        }

        return ContentOpportunityPreparedState::worthPreparing(
            $linked === null ? null : (int) $linked->getKey(),
            $linked === null ? 'no_prepared_draft' : 'linked_draft_not_usable',
        );
    }

    /**
     * @param  array<string, mixed>  $candidate  a not-yet-persisted opportunity
     */
    public function resolveCandidate(int $tenantId, int $locationId, array $candidate, string $ideaText = ''): ContentOpportunityPreparedState
    {
        $text = trim($ideaText !== '' ? $ideaText : $this->candidateText($candidate));
        $location = Location::query()->find($locationId);

        $matched = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $locationId)
            ->orderByDesc('id')
            ->get()
            ->filter(fn (LocationSeoSuggestion $post): bool => $this->postIsReal($post))
            ->sortByDesc(fn (LocationSeoSuggestion $post): float => $this->topicContainment($post, $text, $location))
            ->first(fn (LocationSeoSuggestion $post): bool => $this->topicContainment($post, $text, $location) >= self::TOPIC_MATCH_THRESHOLD);

        if ($matched === null) {
            return ContentOpportunityPreparedState::worthPreparing();
        }

        return $this->evaluateIds($tenantId, $locationId, $matched) ?? ContentOpportunityPreparedState::worthPreparing();
    }

    private function linkedPost(ContentIdea $idea): ?LocationSeoSuggestion
    {
        $id = (int) ($idea->prepared_as_post_id ?? 0);

        if ($id > 0) {
            $post = LocationSeoSuggestion::query()->find($id);

            if ($post !== null && $this->postBelongsToIdea($idea, $post)) {
                return $post;
            }
        }

        return LocationSeoSuggestion::query()
            ->where('tenant_id', $idea->tenant_id)
            ->where('location_id', $idea->location_id)
            ->where('post_source', 'content_idea')
            ->where('post_source_record_id', (int) $idea->getKey())
            ->orderByDesc('id')
            ->first();
    }

    /**
     * A stored link is only a link when it really is this opportunity's post:
     * either Greplio created it from this idea, or its distinctive topic words
     * match. An unrelated draft must never be offered as "already prepared".
     */
    public function postBelongsToIdea(ContentIdea $idea, LocationSeoSuggestion $post): bool
    {
        if ((string) $post->post_source === 'content_idea' && (int) $post->post_source_record_id === (int) $idea->getKey()) {
            return true;
        }

        return $this->topicContainment($post, $this->ideaText($idea), $idea->location) >= self::TOPIC_MATCH_THRESHOLD;
    }

    private function topicMatchedPost(ContentIdea $idea, string $ideaText): ?LocationSeoSuggestion
    {
        $text = trim($ideaText !== '' ? $ideaText : $this->ideaText($idea));

        return LocationSeoSuggestion::query()
            ->where('tenant_id', $idea->tenant_id)
            ->where('location_id', $idea->location_id)
            ->orderByDesc('id')
            ->get()
            ->filter(fn (LocationSeoSuggestion $post): bool => $this->postIsReal($post))
            ->sortByDesc(fn (LocationSeoSuggestion $post): float => $this->topicContainment($post, $text, $idea->location))
            ->first(fn (LocationSeoSuggestion $post): bool => $this->topicContainment($post, $text, $idea->location) >= self::TOPIC_MATCH_THRESHOLD);
    }

    private function evaluate(ContentIdea $idea, LocationSeoSuggestion $post): ?ContentOpportunityPreparedState
    {
        return $this->evaluateIds((int) $idea->tenant_id, (int) $idea->location_id, $post);
    }

    private function evaluateIds(int $tenantId, int $locationId, LocationSeoSuggestion $post): ?ContentOpportunityPreparedState
    {
        if ((int) $post->tenant_id !== $tenantId || (int) $post->location_id !== $locationId) {
            return null;
        }

        $status = $post->publish_status === null ? null : (string) $post->publish_status;

        if ($status === BundleGooglePostPublisher::STATUS_PUBLISHED || $status === BundleGooglePostPublisher::STATUS_ARCHIVED) {
            return ContentOpportunityPreparedState::handled($post);
        }

        if (! $this->hasUsableCopy($post)) {
            return ContentOpportunityPreparedState::worthPreparing((int) $post->getKey(), 'draft_has_no_usable_copy');
        }

        return ContentOpportunityPreparedState::ready($post);
    }

    public function hasUsableCopy(LocationSeoSuggestion $post): bool
    {
        $copy = trim((string) ($post->suggested_post_text ?? ''));

        return mb_strlen($copy) >= self::MIN_USABLE_COPY_LENGTH;
    }

    /**
     * A Google Post is "real work" once it holds copy or has moved past a plain
     * draft. Pure legacy cadence placeholders are ignored.
     */
    public function postIsReal(LocationSeoSuggestion $post): bool
    {
        if ($this->hasUsableCopy($post)) {
            return true;
        }

        return in_array((string) $post->publish_status, [
            BundleGooglePostPublisher::STATUS_READY,
            BundleGooglePostPublisher::STATUS_SCHEDULED,
            BundleGooglePostPublisher::STATUS_SUBMITTED,
            BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
            BundleGooglePostPublisher::STATUS_PUBLISHING,
            BundleGooglePostPublisher::STATUS_PUBLISHED,
        ], true);
    }

    public function topicContainment(LocationSeoSuggestion $post, string $ideaText, ?Location $location = null): float
    {
        $candidateTokens = $this->distinctiveTokens(trim((string) $post->title.' '.(string) $post->suggested_post_text), $location);
        $ideaTokens = $this->distinctiveTokens($ideaText, $location);

        if ($candidateTokens === [] || $ideaTokens === []) {
            return 0.0;
        }

        $shared = array_intersect($candidateTokens, $ideaTokens);

        if (count($shared) < self::MIN_SHARED_TOPIC_TOKENS) {
            return 0.0;
        }

        return count($shared) / max(1, count($candidateTokens));
    }

    /**
     * @return array<int, string>
     */
    private function distinctiveTokens(string $text, ?Location $location): array
    {
        $tokens = $this->guard->tokens($text);
        $excluded = self::GENERIC_TOPIC_TOKENS;

        if ($location !== null) {
            $excluded = array_merge($excluded, $this->guard->tokens(implode(' ', array_filter([
                (string) $location->name,
                (string) $location->city,
                (string) $location->state,
            ]))));
        }

        return array_values(array_diff($tokens, $excluded));
    }

    private function ideaText(ContentIdea $idea): string
    {
        $points = is_array($idea->key_points) ? implode(' ', array_map('strval', $idea->key_points)) : '';
        $evidence = implode(' ', array_map(
            fn (array $entry): string => (string) ($entry['label'] ?? '').' '.(string) ($entry['detail'] ?? ''),
            array_filter((array) ($idea->evidence_basis ?? []), 'is_array'),
        ));

        return trim(implode(' ', array_filter([
            (string) $idea->title,
            (string) $idea->why_now,
            (string) $idea->content_angle,
            $points,
            $evidence,
        ], fn (string $value): bool => $value !== '')));
    }

    /**
     * A not-yet-persisted opportunity: its own words plus the evidence it cites,
     * so an existing draft can only match on the same real topic.
     *
     * @param  array<string, mixed>  $candidate
     */
    private function candidateText(array $candidate): string
    {
        $points = implode(' ', array_map('strval', (array) ($candidate['key_points'] ?? [])));
        $evidence = implode(' ', array_map(
            fn (array $entry): string => (string) ($entry['label'] ?? '').' '.(string) ($entry['detail'] ?? ''),
            array_filter((array) ($candidate['evidence_basis'] ?? []), 'is_array'),
        ));

        return trim(implode(' ', array_filter([
            (string) ($candidate['title'] ?? ''),
            (string) ($candidate['why_now'] ?? ''),
            (string) ($candidate['content_angle'] ?? ''),
            $points,
            $evidence,
        ], fn (string $value): bool => $value !== '')));
    }
}
