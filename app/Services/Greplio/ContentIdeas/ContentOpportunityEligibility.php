<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\ContentIdea;
use App\Models\Location;
use Illuminate\Support\Str;

/**
 * Step 34B — one canonical eligibility contract.
 *
 * An opportunity may only be customer-visible and actionable when it is
 * grounded in a strong, business-specific signal chosen from the verified
 * context, has a defensible why-now, carries real evidence references, is not a
 * forbidden repeat, and reports a truthful prepared-work state.
 *
 * Absence of content is never a reason: "we have not posted recently" is not a
 * why-now. Weak evidence resolves to MONITORING.
 */
class ContentOpportunityEligibility
{
    public const SIGNAL_STRONG = 'strong';

    public const SIGNAL_WEAK = 'weak';

    public const SIGNAL_NONE = 'none';

    /** A review theme needs at least this many supporting reviews to be strong. */
    public const MIN_SUPPORTING_REVIEWS = 2;

    /** A recurring customer issue needs at least this many occurrences. */
    public const MIN_ISSUE_OCCURRENCES = 2;

    /**
     * Label fragments that name a real, business-specific ground. Matching is
     * intentionally tolerant: the model phrases a real source in its own words
     * ("Your customer-approved update", "Verified menu items"), and a brittle
     * exact list would throw away genuine evidence.
     */
    private const STRONG_LABEL_FRAGMENTS = [
        'review',
        'customer issue',
        'customer-approved',
        'approved content',
        'own business',
        'local event',
        'verified service',
        'verified menu',
        'menu item',
        'business description',
        'business profile',
        'profile',
        'website',
        'search language',
        'audience',
    ];

    public function __construct(
        private readonly ContentIdeaRepetitionGuard $guard,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $history
     * @return array<string, mixed>
     */
    public function evaluateCandidate(Location $location, array $context, array $candidate, array $history, bool $hasPreparedDraft = false): array
    {
        $title = trim((string) ($candidate['title'] ?? ''));
        $whyNow = trim((string) ($candidate['why_now'] ?? ''));
        $evidence = array_values(array_filter((array) ($candidate['evidence_basis'] ?? []), 'is_array'));
        $labels = $this->normaliseLabels($this->labelsOf($evidence));

        $signals = $this->detectSignals($location, $context, $title, $candidate, $labels);
        $strength = $this->strength($signals);
        $whyNowVerdict = $this->whyNowVerdict($whyNow);
        $evidenceVerdict = $this->evidenceVerdict($labels, $evidence);
        $repeat = app(ContentOpportunityHistory::class)->match(
            $title,
            $this->labelsOf($evidence),
            $history,
            (string) ($candidate['idea_key'] ?? ''),
            app(ContentOpportunityHistory::class)->evidenceSignatures($evidence),
        );

        $reasons = [];

        if ($title === '' || $whyNow === '') {
            $reasons[] = 'missing_title_or_why_now';
        }

        if ($whyNowVerdict !== 'ok') {
            $reasons[] = $whyNowVerdict;
        }

        if ($evidenceVerdict !== 'ok') {
            $reasons[] = $evidenceVerdict;
        }

        if ($strength !== self::SIGNAL_STRONG) {
            $reasons[] = $strength === self::SIGNAL_NONE ? 'no_supported_signal' : 'weak_signal_only';
        }

        if ($repeat['verdict'] === 'same_idea') {
            $reasons[] = 'repeat_of_existing_topic';
        }

        $eligible = $reasons === [];
        $state = $eligible
            ? ($hasPreparedDraft ? ContentOpportunityPreparedState::STATE_READY_FOR_YOU : ContentOpportunityPreparedState::STATE_WORTH_PREPARING)
            : ContentOpportunityPreparedState::STATE_MONITORING;

        return [
            'eligible' => $eligible,
            'state' => $state,
            'signal_strength' => $strength,
            'signals' => $signals,
            'why_now_verdict' => $whyNowVerdict,
            'evidence_verdict' => $evidenceVerdict,
            'repeat' => $repeat,
            'reasons' => $reasons,
            'labels' => $this->labelsOf($evidence),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<int, array<string, mixed>>
     */
    public function detectSignals(Location $location, array $context, string $title, array $candidate, array $labels): array
    {
        $facts = (array) ($context['facts'] ?? []);
        $ideaText = $this->ideaText($candidate, $title);
        $signals = [];

        $reviews = (array) ($facts['positive_review_themes'] ?? []);
        $supportingReviews = 0;

        foreach ($reviews as $review) {
            $text = trim((string) (is_array($review) ? ($review['what_customers_mention'] ?? '') : $review));

            if (mb_strlen($text) >= 20) {
                $supportingReviews++;
            }
        }

        if ($this->labelPresent($labels, 'review')) {
            $signals[] = [
                'code' => 'recurring_review_theme',
                'strength' => $supportingReviews >= self::MIN_SUPPORTING_REVIEWS ? self::SIGNAL_STRONG : self::SIGNAL_WEAK,
                'supporting' => $supportingReviews,
            ];
        }

        foreach ((array) ($facts['customer_issue_themes'] ?? []) as $issue) {
            $occurrences = (int) ($issue['occurrences'] ?? 0);

            if ($occurrences >= self::MIN_ISSUE_OCCURRENCES) {
                $signals[] = [
                    'code' => 'recurring_customer_issue',
                    'strength' => self::SIGNAL_STRONG,
                    'issue' => (string) ($issue['label'] ?? $issue['code'] ?? ''),
                    'occurrences' => $occurrences,
                ];
            }
        }

        foreach ((array) ($facts['approved_customer_sources'] ?? []) as $source) {
            $signals[] = [
                'code' => 'customer_approved_source',
                'strength' => self::SIGNAL_STRONG,
                'fact' => Str::limit((string) ($source['fact'] ?? ''), 120, ''),
            ];
        }

        foreach ((array) ($facts['local_events'] ?? []) as $event) {
            $signals[] = [
                'code' => 'dated_local_event',
                'strength' => self::SIGNAL_STRONG,
                'title' => (string) ($event['title'] ?? ''),
                'when' => (string) ($event['when'] ?? ''),
            ];
        }

        $business = (array) ($facts['business'] ?? []);
        $hasVerifiedBusinessGround = filled($business['verified_services'] ?? null)
            || filled($business['verified_attributes'] ?? null)
            || $this->isMeaningfulDescription((string) ($business['google_description'] ?? ''));

        $profileLabelled = $this->labelPresent($labels, 'profile')
            || $this->labelPresent($labels, 'services')
            || $this->labelPresent($labels, 'website')
            || $this->labelPresent($labels, 'description');

        if ($profileLabelled) {
            $signals[] = [
                'code' => 'verified_business_ground',
                'strength' => $hasVerifiedBusinessGround ? self::SIGNAL_STRONG : self::SIGNAL_WEAK,
            ];
        }

        if (filled($facts['local_search_language'] ?? null) && $this->labelPresent($labels, 'search language')) {
            $signals[] = [
                'code' => 'local_search_language',
                'strength' => self::SIGNAL_STRONG,
                'note' => 'audience/topic language only; never a ranking claim',
            ];
        }

        foreach ((array) ($facts['profile_content_gaps'] ?? []) as $gap) {
            $signals[] = [
                'code' => 'profile_content_gap',
                'strength' => self::SIGNAL_WEAK,
                'issue' => (string) ($gap['title'] ?? ''),
            ];
        }

        if (filled($facts['timing'] ?? null) && $this->labelPresent($labels, 'seasonal')) {
            $signals[] = [
                'code' => 'seasonal_context',
                'strength' => self::SIGNAL_WEAK,
            ];
        }

        if ($this->labelPresent($labels, 'education')) {
            $signals[] = [
                'code' => 'evergreen_education',
                'strength' => self::SIGNAL_NONE,
            ];
        }

        return $signals;
    }

    /**
     * @param  array<int, array<string, mixed>>  $signals
     */
    public function strength(array $signals): string
    {
        $levels = array_map(fn (array $signal): string => (string) ($signal['strength'] ?? self::SIGNAL_NONE), $signals);

        if (in_array(self::SIGNAL_STRONG, $levels, true)) {
            return self::SIGNAL_STRONG;
        }

        if ($levels !== [] && ! in_array(self::SIGNAL_NONE, array_values(array_unique($levels)), true)) {
            return self::SIGNAL_WEAK;
        }

        return self::SIGNAL_NONE;
    }

    /**
     * Absence of content is not a why-now.
     */
    public function whyNowVerdict(string $whyNow): string
    {
        $text = mb_strtolower($whyNow);

        if (trim($text) === '') {
            return 'missing_why_now';
        }

        $absencePatterns = [
            '/no (recent )?(posts?|content|updates?|activity)\b/',
            '/haven.?t posted/',
            '/have not posted/',
            '/not posted (yet|recently)/',
            '/nothing (has been )?published/',
            '/no published posts?/',
            '/no posts? (are )?(published|available)/',
            '/no recent posts? cover/',
            '/keep (the )?(profile|page) (active|fresh)/',
        ];

        foreach ($absencePatterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return 'why_now_is_absence_of_content';
            }
        }

        return 'ok';
    }

    /**
     * @param  array<int, string>  $labels
     * @param  array<int, array<string, mixed>>  $evidence
     */
    public function evidenceVerdict(array $labels, array $evidence): string
    {
        if ($evidence === []) {
            return 'no_evidence_references';
        }

        $hasDetail = false;
        $hasStrongLabel = false;

        foreach ($evidence as $entry) {
            if (trim((string) ($entry['detail'] ?? '')) !== '') {
                $hasDetail = true;
            }

            $label = mb_strtolower(trim((string) ($entry['label'] ?? '')));

            foreach (self::STRONG_LABEL_FRAGMENTS as $strong) {
                if ($label !== '' && str_contains($label, $strong)) {
                    $hasStrongLabel = true;
                }
            }
        }

        if (! $hasStrongLabel) {
            return 'no_business_specific_evidence';
        }

        if (! $hasDetail) {
            return 'evidence_has_no_reference_detail';
        }

        return 'ok';
    }

    /**
     * The same contract for a persisted idea, used by the audit and the page.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $history
     * @return array<string, mixed>
     */
    public function evaluateIdea(Location $location, array $context, ContentIdea $idea, array $history, ContentOpportunityPreparedState $prepared): array
    {
        $candidate = [
            'idea_key' => (string) $idea->idea_key,
            'title' => (string) $idea->title,
            'why_now' => (string) $idea->why_now,
            'content_angle' => (string) $idea->content_angle,
            'key_points' => (array) ($idea->key_points ?? []),
            'evidence_basis' => (array) ($idea->evidence_basis ?? []),
        ];

        $verdict = $this->evaluateCandidate($location, $context, $candidate, $history, $prepared->isReadyForYou());

        if ($prepared->isHandled()) {
            $verdict['eligible'] = false;
            $verdict['state'] = ContentOpportunityPreparedState::STATE_MONITORING;
            $verdict['reasons'][] = 'already_published_or_archived';
        }

        return $verdict;
    }

    /**
     * @param  array<int, array<string, mixed>>  $evidence
     * @return array<int, string>
     */
    public function labelsOf(array $evidence): array
    {
        $labels = [];

        foreach ($evidence as $entry) {
            $label = trim((string) ($entry['label'] ?? ''));

            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * @param  array<int, string>  $labels
     * @return array<int, string>
     */
    private function normaliseLabels(array $labels): array
    {
        return array_values(array_unique(array_map(
            fn (string $label): string => mb_strtolower(trim($label)),
            $labels,
        )));
    }

    /**
     * @param  array<int, string>  $labels
     */
    private function labelPresent(array $labels, string $needle): bool
    {
        foreach ($labels as $label) {
            if (str_contains($label, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function isMeaningfulDescription(string $description): bool
    {
        $text = trim($description);

        return mb_strlen($text) >= 60 && preg_match('/^[^a-z]*\d/i', $text) !== 1;
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function ideaText(array $candidate, string $title): string
    {
        $points = implode(' ', array_map('strval', (array) ($candidate['key_points'] ?? [])));
        $evidence = implode(' ', array_map(
            fn (array $entry): string => (string) ($entry['label'] ?? '').' '.(string) ($entry['detail'] ?? ''),
            array_filter((array) ($candidate['evidence_basis'] ?? []), 'is_array'),
        ));

        return trim(implode(' ', array_filter([
            $title,
            (string) ($candidate['why_now'] ?? ''),
            (string) ($candidate['content_angle'] ?? ''),
            $points,
            $evidence,
        ], fn (string $value): bool => $value !== '')));
    }
}
