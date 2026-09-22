<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;

/**
 * Step 34B — one canonical repetition history for a location.
 *
 * Topics Greplio already proposed, used, dismissed, retired, drafted, scheduled
 * or published are all history. The rule distinguishes a genuinely new angle on
 * the same subject (allowed when it brings a new kind of evidence) from the same
 * idea coming back under a cosmetically different title or key (suppressed).
 */
class ContentOpportunityHistory
{
    /** Above this normalized subject overlap the two topics are the same idea. */
    public const SAME_SUBJECT_THRESHOLD = 0.6;

    /** A shared source row lowers the subject bar: same evidence, same idea. */
    public const SAME_SOURCE_SUBJECT_THRESHOLD = 0.4;

    public function __construct(
        private readonly ContentIdeaRepetitionGuard $guard,
        private readonly ContentOpportunityPreparedStateResolver $prepared,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forLocation(Location $location, ?int $exceptIdeaId = null): array
    {
        return array_merge(
            $this->ideaEntries($location, $exceptIdeaId),
            $this->googlePostEntries($location),
        );
    }

    /**
     * Decide whether a candidate topic may not return.
     *
     * @param  array<int, string>  $candidateLabels
     * @param  array<int, array<string, mixed>>  $history
     * @return array{verdict: string, entry: array<string, mixed>|null, overlap: float, new_evidence: array<int, string>}
     */
    public function match(string $candidateTitle, array $candidateLabels, array $history, ?string $candidateIdeaKey = null, array $candidateEvidenceSignatures = []): array
    {
        $best = null;
        $bestOverlap = 0.0;

        foreach ($history as $entry) {
            if ($candidateIdeaKey !== null
                && ($entry['kind'] ?? '') === 'active_idea'
                && (string) ($entry['idea_key'] ?? '') === $candidateIdeaKey) {
                /* The same stored opportunity refreshed in place, not a repeat. */
                continue;
            }

            $overlap = $this->subjectOverlap($candidateTitle, (string) ($entry['title'] ?? ''));

            if ($overlap > $bestOverlap) {
                $bestOverlap = $overlap;
                $best = $entry;
            }
        }

        if ($best === null) {
            return ['verdict' => 'none', 'entry' => null, 'overlap' => round($bestOverlap, 3), 'new_evidence' => []];
        }

        /*
         * Step 34B — the same topic can be re-titled and re-keyed while citing
         * exactly the same source. When the evidence rows are identical and the
         * subjects clearly relate, it is the same idea, not a new angle.
         */
        $sharedEvidence = array_intersect(
            array_map('strval', $candidateEvidenceSignatures),
            array_map('strval', (array) ($best['evidence_signatures'] ?? [])),
        );
        $sameSource = $sharedEvidence !== [] && $bestOverlap >= self::SAME_SOURCE_SUBJECT_THRESHOLD;

        if ($bestOverlap < self::SAME_SUBJECT_THRESHOLD && ! $sameSource) {
            return ['verdict' => 'none', 'entry' => null, 'overlap' => round($bestOverlap, 3), 'new_evidence' => []];
        }

        $entryLabels = array_map('mb_strtolower', array_map('strval', (array) ($best['labels'] ?? [])));
        $normalisedCandidate = array_map('mb_strtolower', $candidateLabels);
        $newEvidence = array_values(array_diff($normalisedCandidate, $entryLabels));

        if ($newEvidence !== [] && $this->isMaterialEvidenceKind($newEvidence)) {
            return ['verdict' => 'new_angle', 'entry' => $best, 'overlap' => round($bestOverlap, 3), 'new_evidence' => $newEvidence];
        }

        /*
         * Step 34B — a usable Google Post draft for the same topic is not a
         * repeat to suppress: it is the prepared work the customer is sent to.
         */
        if (($best['kind'] ?? '') === 'google_post' && ($best['awaiting_human'] ?? false)) {
            return ['verdict' => 'already_prepared', 'entry' => $best, 'overlap' => round($bestOverlap, 3), 'new_evidence' => $newEvidence];
        }

        return ['verdict' => 'same_idea', 'entry' => $best, 'overlap' => round($bestOverlap, 3), 'new_evidence' => $newEvidence];
    }

    /**
     * A new *kind* of ground — not simply different rows of the same evidence —
     * can justify a genuinely new angle on an already-covered subject.
     *
     * @param  array<int, string>  $labels
     */
    private function isMaterialEvidenceKind(array $labels): bool
    {
        $material = [
            'approved content',
            'customer-approved',
            'own business',
            'local event',
            'verified service',
            'verified menu',
            'business description',
            'business profile',
            'customer issue',
            'local search language',
            'audience',
        ];

        foreach ($labels as $label) {
            foreach ($material as $needle) {
                if (str_contains($label, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function subjectOverlap(string $left, string $right): float
    {
        $leftTokens = $this->guard->tokens($left);
        $rightTokens = $this->guard->tokens($right);

        if ($leftTokens === [] || $rightTokens === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($leftTokens, $rightTokens));

        return max(
            $intersection / max(1, count($leftTokens)),
            $intersection / max(1, count($rightTokens)),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function ideaEntries(Location $location, ?int $exceptIdeaId): array
    {
        $entries = [];

        foreach (ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->when($exceptIdeaId !== null, fn ($query) => $query->whereKeyNot($exceptIdeaId))
            ->orderByDesc('updated_at')
            ->get() as $idea) {
            $entries[] = [
                'kind' => $idea->status === ContentIdea::STATUS_POST_NEXT || $idea->status === ContentIdea::STATUS_GOOD_IDEA
                    ? 'active_idea'
                    : $idea->status,
                'id' => (int) $idea->getKey(),
                'idea_key' => (string) $idea->idea_key,
                'title' => (string) $idea->title,
                'labels' => $this->labelsOf((array) ($idea->evidence_basis ?? [])),
                'evidence_signatures' => $this->evidenceSignatures((array) ($idea->evidence_basis ?? [])),
                'status' => (string) $idea->status,
            ];
        }

        return $entries;
    }

    /**
     * Real Google Posts work: anything with copy, or already past a draft.
     *
     * @return array<int, array<string, mixed>>
     */
    private function googlePostEntries(Location $location): array
    {
        $entries = [];

        foreach (LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('id')
            ->limit(200)
            ->get() as $post) {
            if (! $this->prepared->postIsReal($post) || ! $this->prepared->hasUsableCopy($post)) {
                continue;
            }

            $entries[] = [
                'kind' => 'google_post',
                'id' => (int) $post->getKey(),
                'idea_key' => null,
                'title' => (string) $post->title,
                'labels' => [],
                'evidence_signatures' => [],
                'status' => (string) ($post->publish_status ?? ''),
                'published' => (string) $post->publish_status === BundleGooglePostPublisher::STATUS_PUBLISHED,
                'awaiting_human' => in_array((string) $post->publish_status, [
                    BundleGooglePostPublisher::STATUS_DRAFT,
                    BundleGooglePostPublisher::STATUS_READY,
                    BundleGooglePostPublisher::STATUS_SCHEDULED,
                    BundleGooglePostPublisher::STATUS_SUBMITTED,
                    BundleGooglePostPublisher::STATUS_WAITING_FOR_GOOGLE,
                    BundleGooglePostPublisher::STATUS_NEEDS_ATTENTION,
                    BundleGooglePostPublisher::STATUS_FAILED_RETRYABLE,
                ], true),
            ];
        }

        return $entries;
    }

    /**
     * @param  array<int, mixed>  $evidence
     * @return array<int, string>
     */
    public function labelsOf(array $evidence): array
    {
        $labels = [];

        foreach ($evidence as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $label = trim((string) ($entry['label'] ?? ''));

            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * A stable signature per evidence row so re-titled duplicates that cite the
     * very same source can be recognised.
     *
     * @param  array<int, mixed>  $evidence
     * @return array<int, string>
     */
    public function evidenceSignatures(array $evidence): array
    {
        $signatures = [];

        foreach ($evidence as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $label = mb_strtolower(trim((string) ($entry['label'] ?? '')));
            $detail = mb_strtolower(trim((string) ($entry['detail'] ?? '')));
            $detail = (string) preg_replace('/\s+/u', ' ', $detail);

            if ($label === '' && $detail === '') {
                continue;
            }

            $signatures[] = $label.'|'.mb_substr($detail, 0, 120);
        }

        return array_values(array_unique($signatures));
    }
}
