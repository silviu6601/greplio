<?php

namespace App\Services\Greplio;

use App\Models\LocationSeoEventOpportunity;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LocationSeoEventOpportunityQualityService
{
    public const KIND_SPECIFIC_EVENT = 'specific_event';

    public const KIND_EVENT_DIRECTORY = 'event_directory';

    public const KIND_SEASONAL_PROMPT = 'seasonal_prompt';

    public const KIND_ATTRACTION_OR_THINGS_TO_DO = 'attraction_or_things_to_do';

    public const KIND_EVENT_SOURCE_PAGE = 'event_source_page';

    public const KIND_TICKETING_SEARCH_PAGE = 'ticketing_search_page';

    public const KIND_SOCIAL_PAGE = 'social_page';

    public const KIND_UNKNOWN = 'unknown';

    public const ACTIONABILITY_READY = 'ready_to_generate';

    public const ACTIONABILITY_NEEDS_VERIFICATION = 'needs_verification';

    public const ACTIONABILITY_SOURCE_PAGE_ONLY = 'source_page_only';

    public const ACTIONABILITY_OUTDATED = 'outdated';

    public const ACTIONABILITY_WEAK = 'weak';

    /**
     * @return array{opportunity_kind: string, actionability: string, quality_flags: array<int, string>, quality_score: int, actionability_score: int, verification_required: bool}
     */
    public function classify(LocationSeoEventOpportunity $opportunity): array
    {
        $kind = $this->determineKind($opportunity);
        $flags = $this->determineQualityFlags($opportunity, $kind);
        $actionability = $this->determineActionability($opportunity, $kind, $flags);
        $qualityScore = $this->computeQualityScore($opportunity, $kind, $flags);
        $actionabilityScore = $this->computeActionabilityScore($opportunity, $kind, $flags, $actionability);
        $verificationRequired = $actionability !== self::ACTIONABILITY_READY;

        return [
            'opportunity_kind' => $kind,
            'actionability' => $actionability,
            'quality_flags' => array_values(array_unique($flags)),
            'quality_score' => $qualityScore,
            'actionability_score' => $actionabilityScore,
            'verification_required' => $verificationRequired,
        ];
    }

    public function classifyAndSave(LocationSeoEventOpportunity $opportunity): LocationSeoEventOpportunity
    {
        $result = $this->classify($opportunity);

        $opportunity->forceFill([
            'event_record_type' => $this->eventRecordType($result['opportunity_kind'], $opportunity),
            'opportunity_kind' => $result['opportunity_kind'],
            'actionability' => $result['actionability'],
            'quality_flags' => $result['quality_flags'],
            'quality_score' => $result['quality_score'],
            'actionability_score' => $result['actionability_score'],
            'verification_required' => $result['verification_required'],
        ])->save();

        return $opportunity->refresh();
    }

    public function generateActionAllowed(LocationSeoEventOpportunity $opportunity): bool
    {
        $classification = $this->classify($opportunity);

        return in_array($classification['actionability'], [self::ACTIONABILITY_READY, self::ACTIONABILITY_NEEDS_VERIFICATION], true);
    }

    public function generateActionBlockedReason(LocationSeoEventOpportunity $opportunity): ?string
    {
        $classification = $this->classify($opportunity);

        return match ($classification['actionability']) {
            self::ACTIONABILITY_SOURCE_PAGE_ONLY => 'This is a directory or source page, not a specific event. Verify the source first.',
            self::ACTIONABILITY_OUTDATED => 'This event appears to be outdated. Check for a current version before generating.',
            self::ACTIONABILITY_WEAK => 'This opportunity is too weak to generate a quality suggestion.',
            default => null,
        };
    }

    /**
     * @return array<string, bool|string|int>
     */
    public function weakEventOpportunity(LocationSeoEventOpportunity $opportunity): array
    {
        $classification = $this->classify($opportunity);
        $isWeak = in_array($classification['actionability'], [self::ACTIONABILITY_SOURCE_PAGE_ONLY, self::ACTIONABILITY_OUTDATED, self::ACTIONABILITY_WEAK], true);

        return [
            'is_weak' => $isWeak,
            'actionability' => $classification['actionability'],
            'opportunity_kind' => $classification['opportunity_kind'],
            'quality_flags' => $classification['quality_flags'],
            'quality_score' => $classification['quality_score'],
        ];
    }

    /**
     * @param  Collection<int, LocationSeoEventOpportunity>  $opportunities
     */
    public function classifyAll(Collection $opportunities): void
    {
        foreach ($opportunities as $opportunity) {
            $this->classifyAndSave($opportunity);
        }
    }

    private function determineKind(LocationSeoEventOpportunity $opportunity): string
    {
        if ($opportunity->source_type === 'seasonal_calendar') {
            return self::KIND_SEASONAL_PROMPT;
        }

        if ($opportunity->source_type !== 'local_event_search') {
            return self::KIND_UNKNOWN;
        }

        $title = Str::lower((string) $opportunity->title);
        $domain = Str::lower((string) $opportunity->source_domain);

        if (in_array($domain, ['facebook.com', 'instagram.com', 'twitter.com', 'tiktok.com'], true)) {
            return self::KIND_SOCIAL_PAGE;
        }

        $ticketingDomains = ['ticketmaster.com', 'stubhub.com', 'viagogo.com', 'seatgeek.com',
            'biletin.ro', 'bilete.ro', 'eventim.ro', 'entertix.ro', 'myticket.ro',
            'ticketweb.com', 'eventbrite.com', 'tickets.com', 'tix.com'];
        if (in_array($domain, $ticketingDomains, true)) {
            // Ticketing domains are source pages unless title is an indisputable specific event.
            if ($this->isTrulySpecificEventTitle($title) && ! $this->isTicketingBrowsePage($title)) {
                return self::KIND_SPECIFIC_EVENT;
            }

            return self::KIND_TICKETING_SEARCH_PAGE;
        }

        // All broad directories and source-like pages become event_source_page
        if ($this->isBroadDirectoryTitle($title)) {
            return self::KIND_EVENT_SOURCE_PAGE;
        }

        // Only classify as specific_event if it passes the strict specific-event test
        if ($this->isTrulySpecificEventTitle($title) && $opportunity->event_date !== null) {
            return self::KIND_SPECIFIC_EVENT;
        }

        // If it has a date but a weak/generic title, still source page
        if ($opportunity->event_date !== null) {
            if ($this->titleLooksSpecific($title)) {
                return self::KIND_SPECIFIC_EVENT;
            }

            return self::KIND_EVENT_SOURCE_PAGE;
        }

        // No date — still a source page if title vaguely mentions events
        if ($this->titleMentionsEvents($title)) {
            return self::KIND_EVENT_SOURCE_PAGE;
        }

        return self::KIND_UNKNOWN;
    }

    /**
     * @param  array<int, string>  $flags
     */
    private function determineActionability(LocationSeoEventOpportunity $opportunity, string $kind, array $flags): string
    {
        if (in_array('outdated_year', $flags, true)) {
            return self::ACTIONABILITY_OUTDATED;
        }

        if (in_array($kind, [self::KIND_EVENT_DIRECTORY, self::KIND_ATTRACTION_OR_THINGS_TO_DO, self::KIND_SOCIAL_PAGE, self::KIND_EVENT_SOURCE_PAGE], true)) {
            if ($opportunity->event_date !== null && $kind === self::KIND_EVENT_DIRECTORY && ! in_array('broad_directory_or_calendar_page', $flags, true)) {
                return self::ACTIONABILITY_NEEDS_VERIFICATION;
            }

            return self::ACTIONABILITY_SOURCE_PAGE_ONLY;
        }

        if ($kind === self::KIND_TICKETING_SEARCH_PAGE) {
            if ($opportunity->event_date !== null && $this->titleLooksSpecific(Str::lower((string) $opportunity->title))) {
                return self::ACTIONABILITY_READY;
            }

            return self::ACTIONABILITY_SOURCE_PAGE_ONLY;
        }

        if ($kind === self::KIND_SEASONAL_PROMPT) {
            if ($opportunity->event_date !== null && $opportunity->event_date->isPast()) {
                return self::ACTIONABILITY_OUTDATED;
            }

            return self::ACTIONABILITY_READY;
        }

        if ($opportunity->event_date === null && $opportunity->source_type === 'local_event_search') {
            return self::ACTIONABILITY_NEEDS_VERIFICATION;
        }

        if (in_array('low_confidence', $flags, true) || in_array('confidence_static_default', $flags, true)) {
            return self::ACTIONABILITY_NEEDS_VERIFICATION;
        }

        if ($opportunity->event_date !== null && $opportunity->event_date->addDays(7)->isPast()) {
            return self::ACTIONABILITY_OUTDATED;
        }

        return self::ACTIONABILITY_READY;
    }

    /**
     * @return array<int, string>
     */
    private function determineQualityFlags(LocationSeoEventOpportunity $opportunity, string $kind): array
    {
        $flags = [];

        if ($opportunity->event_date === null) {
            $flags[] = 'missing_event_date';
        }

        if ($this->isBroadDirectoryTitle(Str::lower((string) $opportunity->title))) {
            $flags[] = 'broad_directory_or_calendar_page';
        }

        if ($kind === self::KIND_EVENT_DIRECTORY || $kind === self::KIND_ATTRACTION_OR_THINGS_TO_DO) {
            $flags[] = 'likely_not_specific_event';
        }

        if ($this->isOutdatedYear($opportunity)) {
            $flags[] = 'outdated_year';
        }

        if (($opportunity->confidence_score ?? 0) < 50) {
            $flags[] = 'low_confidence';
        }

        if (($opportunity->confidence_score ?? 0) === 45) {
            $flags[] = 'confidence_static_default';
        }

        if ($this->isTitleTooGeneric(Str::lower((string) $opportunity->title))) {
            $flags[] = 'title_too_generic';
        }

        if ($opportunity->source_type === 'local_event_search' && blank($opportunity->source_url)) {
            $flags[] = 'source_url_missing';
        }

        if ($this->isWeakSourceDomain($opportunity->source_domain)) {
            $flags[] = 'weak_source_domain';
        }

        if ($kind === self::KIND_SOCIAL_PAGE) {
            $flags[] = 'social_media_source';
        }

        if ($opportunity->suggestions->isNotEmpty() && in_array($kind, [self::KIND_EVENT_DIRECTORY, self::KIND_ATTRACTION_OR_THINGS_TO_DO, self::KIND_SOCIAL_PAGE, self::KIND_UNKNOWN], true)) {
            $flags[] = 'generated_suggestion_from_weak_event';
        }

        if ($kind !== self::KIND_SPECIFIC_EVENT && $kind !== self::KIND_SEASONAL_PROMPT) {
            $flags[] = 'needs_human_verification';
        }

        if ($opportunity->event_date === null && $opportunity->source_type === 'local_event_search') {
            $flags[] = 'needs_human_verification';
        }

        return array_values(array_unique($flags));
    }

    /**
     * @param  array<int, string>  $flags
     */
    private function computeQualityScore(LocationSeoEventOpportunity $opportunity, string $kind, array $flags): int
    {
        $score = 50;

        $score += match ($kind) {
            self::KIND_SPECIFIC_EVENT => 30,
            self::KIND_SEASONAL_PROMPT => 25,
            self::KIND_TICKETING_SEARCH_PAGE => 10,
            self::KIND_EVENT_SOURCE_PAGE => -15,
            self::KIND_EVENT_DIRECTORY => -10,
            self::KIND_ATTRACTION_OR_THINGS_TO_DO => -15,
            self::KIND_SOCIAL_PAGE => -20,
            self::KIND_UNKNOWN => 0,
        };

        if ($opportunity->event_date !== null) {
            $score += 25;
        }

        if (($opportunity->confidence_score ?? 0) >= 75) {
            $score += 15;
        } elseif (($opportunity->confidence_score ?? 0) >= 60) {
            $score += 5;
        } elseif (($opportunity->confidence_score ?? 0) === 45) {
            $score -= 10;
        }

        if (($opportunity->relevance_score ?? 0) >= 80) {
            $score += 5;
        }

        $penaltyFlags = [
            'missing_event_date' => 10,
            'broad_directory_or_calendar_page' => 15,
            'likely_not_specific_event' => 15,
            'outdated_year' => 30,
            'low_confidence' => 10,
            'title_too_generic' => 10,
            'source_url_missing' => 15,
            'weak_source_domain' => 10,
            'social_media_source' => 10,
        ];

        foreach ($penaltyFlags as $flag => $penalty) {
            if (in_array($flag, $flags, true)) {
                $score -= $penalty;
            }
        }

        return max(0, min(100, $score));
    }

    /**
     * @param  array<int, string>  $flags
     */
    private function computeActionabilityScore(LocationSeoEventOpportunity $opportunity, string $kind, array $flags, string $actionability): int
    {
        $score = match ($actionability) {
            self::ACTIONABILITY_READY => 80,
            self::ACTIONABILITY_NEEDS_VERIFICATION => 45,
            self::ACTIONABILITY_SOURCE_PAGE_ONLY => 10,
            self::ACTIONABILITY_OUTDATED => 5,
            self::ACTIONABILITY_WEAK => 0,
        };

        if ($actionability === self::ACTIONABILITY_READY || $actionability === self::ACTIONABILITY_NEEDS_VERIFICATION) {
            if ($opportunity->event_date !== null) {
                $score += 15;
            }
            if (($opportunity->confidence_score ?? 0) >= 75) {
                $score += 5;
            }
        }

        return max(0, min(100, $score));
    }

    private function isBroadDirectoryTitle(string $title): bool
    {
        $broadPatterns = [
            'events calendar', 'things to do', 'upcoming events',
            'event calendar', 'city events', 'events in',
            'discover ', 'best things', 'top things',
            'calendar evenimente', 'evenimente ', 'spectacole',
            'local events', 'annual events', 'explore upcoming',
            'event listings', 'activities in', 'attractions in',
            "what's on", "what's happening", 'things happening',
            'events this', 'event guide', 'events &',
            'events and', 'city guide', 'weekend events',
            'happening in', 'places to', 'things going on',
            'events near', 'events at', 'concerte ', 'spectacole ',
            'teatru ', 'bilete la', 'tickets to', 'tickets for',
            'all events', 'concerts & events', 'shows, festivals', 'concerts and events', 'events |',
            'the 15 best', 'the best things',
            'the 10 best', 'top 10', 'top 15',
            'discover ', 'explore ',
        ];

        foreach ($broadPatterns as $pattern) {
            if (str_contains($title, $pattern)) {
                return true;
            }
        }

        if (preg_match('/^[\w\s\'-]+ (events|event|activities|attractions|things to do)$/i', $title)) {
            return true;
        }

        return false;
    }

    /**
     * Ticketing/search/browse pages that list events, not one specific event.
     */
    private function isTicketingBrowsePage(string $title): bool
    {
        $patterns = [
            'bilete la', 'tickets to', 'tickets for',
            'concerts & events', 'concerts and events',
            'events in', 'concerts in', 'shows in',
            'toate evenimentele', 'toate concertele',
            'all events', 'all concerts', 'all shows',
            'browse events', 'search events',
            'festivaluri, concerte', 'concerte, festivaluri',
            'i love ny',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($title, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function isAttractionThingsToDo(string $title): bool
    {
        $patterns = [
            'things to do', 'attractions', 'best things',
            'places to visit', 'sightseeing', 'top attractions',
            'tourist attractions', 'must see', 'points of interest',
            'what to do', 'de facut', 'de vizitat',
        ];

        foreach ($patterns as $pattern) {
            if (str_contains($title, $pattern)) {
                return true;
            }
        }

        return false;
    }

    private function titleLooksSpecific(string $title): bool
    {
        $eventKeywords = [
            'festival', 'concert', 'exhibition', 'workshop', 'market',
            'fair', 'show', 'tour', 'race', 'marathon', 'conference',
            'summit', 'gala', 'parade', 'ceremony', 'competition',
            'championship', 'tournament', 'seminar', 'webinar',
            'masterclass', 'meetup', 'launch', 'opening', 'expo',
            'tasting', 'party', 'celebration', 'performance',
            'spectacol', 'concert', 'expozitie', 'targ', 'atelier',
            'conferinta', 'lansare', 'degustare', 'petrecere',
        ];

        foreach ($eventKeywords as $keyword) {
            if (str_contains($title, $keyword)) {
                return true;
            }
        }

        if (preg_match('/\b(january|february|march|april|may|june|july|august|september|october|november|december)\s+\d{1,2}\b/i', $title)) {
            return true;
        }

        return false;
    }

    private function isOutdatedYear(LocationSeoEventOpportunity $opportunity): bool
    {
        if ($opportunity->event_date === null) {
            return false;
        }

        return (int) $opportunity->event_date->format('Y') < (int) now()->year;
    }

    private function isTitleTooGeneric(string $title): bool
    {
        $t = trim($title);

        $singleWordGeneric = ['events', 'calendar', 'activities', 'attractions', 'guide', 'evenimente'];
        if (in_array($t, $singleWordGeneric, true)) {
            return true;
        }

        return strlen($t) < 8;
    }

    private function isTrulySpecificEventTitle(string $title): bool
    {
        // Reject if title matches any broad directory pattern
        if ($this->isBroadDirectoryTitle($title)) {
            return false;
        }

        // Must have a clear event name entity — not just generic directory words
        $genericTitles = [
            'events', 'calendar', 'things to do', 'event guide', 'event listings',
            'bilete la', 'spectacole', 'concerte', 'evenimente', 'evenimente in',
            'city events', 'local events', 'upcoming events', 'annual events',
            'best things', 'discover things', 'top things', 'explore upcoming',
            'event calendar', 'events calendar', 'city guide',
            'festivaluri', 'bilete',
            'events |', 'all events', 'concerts & events', 'shows, festivals', 'i love ny', 'bilete la festivaluri', 'bilete la concerte',
        ];

        foreach ($genericTitles as $pattern) {
            if (str_contains($title, $pattern)) {
                return false;
            }
        }

        // Must have specific event keywords OR proper noun feel
        return $this->titleLooksSpecific($title) && strlen($title) > 15;
    }

    private function titleMentionsEvents(string $title): bool
    {
        return str_contains($title, 'event') || str_contains($title, 'eveniment')
            || str_contains($title, 'concert') || str_contains($title, 'spectacol')
            || str_contains($title, 'festival') || str_contains($title, 'bilete');
    }

    public function eventRecordType(string $opportunityKind, LocationSeoEventOpportunity $opportunity): string
    {
        if (in_array($opportunityKind, [self::KIND_EVENT_DIRECTORY, self::KIND_ATTRACTION_OR_THINGS_TO_DO, self::KIND_SOCIAL_PAGE, self::KIND_TICKETING_SEARCH_PAGE, self::KIND_EVENT_SOURCE_PAGE], true)) {
            return 'event_source_page';
        }

        if ($opportunityKind === self::KIND_SEASONAL_PROMPT) {
            return 'seasonal_prompt';
        }

        if ($opportunity->event_date === null) {
            return 'event_source_page';
        }

        return 'specific_event';
    }

    private function isWeakSourceDomain(?string $domain): bool
    {
        if ($domain === null) {
            return false;
        }

        $weak = ['facebook.com', 'instagram.com', 'pinterest.com', 'youtube.com',
            'twitter.com', 'tiktok.com', 'tripadvisor.com', 'yelp.com',
            'linkedin.com', 'reddit.com', 'quora.com'];

        return in_array(Str::lower($domain), $weak, true);
    }
}
