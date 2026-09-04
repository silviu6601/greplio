<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use Illuminate\Support\Carbon;

/**
 * Step 20D — post semantic kernel extraction.
 *
 * Deterministic, provider-free: the kernel comes from the post's topic,
 * benefit and category, never from business names, addresses, venues, staff
 * or offerings. English and Romanian copy is understood through bounded
 * keyword banks; the kernel itself is stored in neutral prompt-language
 * phrasing so later stages never need to guess language semantics.
 */
final class GreplioVisualSemanticKernelService
{
    public const DIRECTION_CELEBRATION_PLANNING = 'celebration_planning';

    public const DIRECTION_HOSPITALITY_SOCIAL = 'hospitality_social';

    public const DIRECTION_WELCOME_INTRO = 'welcome_intro';

    public const DIRECTION_ORAL_WELLNESS = 'oral_wellness';

    public const DIRECTION_DINING_SOCIAL = 'dining_social';

    public const DIRECTION_LOCAL_COMMUNITY = 'local_community';

    public const DIRECTION_GENERAL_PREMIUM = 'general_premium';

    /**
     * @var array<string, array{en: array<int, string>, ro: array<int, string>}>
     */
    private const BANKS = [
        'celebration' => [
            'en' => ['celebrat', 'party', 'parties', 'event', 'occasion', 'toast', 'gather', 'festive', 'birthday', 'anniversary'],
            'ro' => ['petrecer', 'sărbător', 'eveniment', 'festiv', 'aniversar', 'toast'],
        ],
        'planning' => [
            'en' => ['plan', 'plans', 'planning', 'prepare', 'preparing', 'organiz', 'arrange', 'book', 'reserve', 'schedule', 'host', 'check'],
            'ro' => ['plan', 'planific', 'organiz', 'rezerv', 'program', 'verific'],
        ],
        'hospitality' => [
            'en' => ['service', 'staff', 'atmosphere', 'guest', 'hospitality', 'welcome', 'welcoming', 'experience', 'timely', 'feedback', 'appreciat', 'thank', 'community'],
            'ro' => ['serviciu', 'personal', 'atmosfer', 'oaspeți', 'oaspeti', 'ospitalitate', 'bine ați venit', 'bine ati venit', 'experiență', 'experienta', 'feedback', 'recenzii', 'apreci', 'mulțumim', 'multumim', 'comunitate'],
        ],
        'dining' => [
            'en' => ['food', 'meal', 'menu', 'drink', 'drinks', 'cocktail', 'fare', 'dining', 'taste', 'cuisine', 'mâncare'],
            'ro' => ['mâncare', 'mancare', 'meniu', 'băutur', 'bautur', 'cocktail', 'masă', 'masa', 'gust', 'bucătărie', 'bucatarie'],
        ],
        'destination' => [
            'en' => ['skyline', 'rooftop', 'view of the city', 'city', 'fare', 'cocktail', 'elevated', 'destination', 'evening lights'],
            'ro' => ['terasă', 'terasa', 'acoperiș', 'acoperis', 'etaj', 'panoramă', 'panorama'],
        ],
        'oral_wellness' => [
            'en' => ['dental', 'dentist', 'oral', 'smile', 'teeth', 'tooth', 'hygiene', 'routine', 'care'],
            'ro' => ['dentar', 'dentară', 'dentara', 'stomatolog', 'oral', 'zâmbet', 'zambet', 'dinți', 'dinti', 'îngrijire', 'igienă', 'igiena', 'rutină', 'rutina', 'întrebări', 'intrebari'],
        ],
        'welcome_intro' => [
            'en' => ['welcome', 'introduc', 'introduction', 'presentation', 'active on google', 'share this introduction', 'hear your impressions'],
            'ro' => ['bine ați venit', 'bine ati venit', 'prezentare', 'introduc', 'activ pe google', 'bucuroși', 'bucurosi', 'impresiile voastre'],
        ],
        'local_update' => [
            'en' => ['local', 'community', 'neighborhood', 'update'],
            'ro' => ['locală', 'locala', 'local', 'actualizare', 'început de', 'inceput de', 'septembrie', 'comunitate'],
        ],
    ];

    /**
     * @return array<string, array{idea: string, activity: string, benefit: string, tone: string, subjects: array<int, string>, objects: array<int, string>, setting: string, social: string, energy: string, anchors: array<int, string>, purpose: string}>
     */
    private const DIRECTIONS = [
        self::DIRECTION_CELEBRATION_PLANNING => [
            'purpose' => 'service/experience awareness for celebration planning',
            'idea' => 'planning a memorable celebration at a chosen venue',
            'activity' => 'fictional adults socializing, raising unbranded glasses and celebrating together in a warm event atmosphere',
            'benefit' => 'a memorable, well-organized celebration shared with friends or family',
            'tone' => 'upscale, social, warm and festive without being busy',
            'subjects' => ['fictional adults enjoying a private celebratory gathering', 'event-planning hands arranging a neutral, unbranded table'],
            'objects' => ['unbranded glassware with sparkling non-alcoholic drinks', 'simple florals and neutral event stationery', 'soft candles in an anonymous setting'],
            'setting' => 'elevated urban lifestyle mood with unidentifiable surroundings',
            'social' => 'private celebration with a small group of fictional adults',
            'energy' => 'HIGH',
            'anchors' => ['celebration', 'social gathering', 'event atmosphere', 'togetherness', 'planning'],
        ],
        self::DIRECTION_HOSPITALITY_SOCIAL => [
            'purpose' => 'service and atmosphere awareness',
            'idea' => 'welcoming hospitality where every guest feels cared for',
            'activity' => 'fictional guests sharing a warm, attentive social moment',
            'benefit' => 'a consistently warm and attentive guest experience',
            'tone' => 'warm, genuine, social and approachable',
            'subjects' => ['fictional adults enjoying natural social interaction'],
            'objects' => ['neutral table setting without any brand identity', 'soft ambient light with anonymous interior hints'],
            'setting' => 'generic contemporary hospitality mood with anonymous surroundings',
            'social' => 'everyday social dining or drinking context with fictional people',
            'energy' => 'MEDIUM',
            'anchors' => ['welcome', 'hospitality', 'social interaction', 'guest care', 'atmosphere'],
        ],
        self::DIRECTION_WELCOME_INTRO => [
            'purpose' => 'welcoming business profile introduction',
            'idea' => 'an open, friendly invitation to discover a welcoming place',
            'activity' => 'fictional guests arriving into an open, welcoming social moment',
            'benefit' => 'guests feel known and welcome from the first visit',
            'tone' => 'warm, inviting, approachable and genuine',
            'subjects' => ['fictional adults in a welcoming social moment'],
            'objects' => ['neutral open doorway light and simple unbranded hospitality details'],
            'setting' => 'generic warm lifestyle setting with no identifying venue',
            'social' => 'friendly welcome among fictional everyday people',
            'energy' => 'MEDIUM',
            'anchors' => ['welcome', 'invitation', 'warm hospitality', 'approachable service'],
        ],
        self::DIRECTION_ORAL_WELLNESS => [
            'purpose' => 'routine oral-wellness awareness',
            'idea' => 'everyday oral wellness and a confident, healthy natural smile',
            'activity' => 'a naturally smiling fictional adult in a fresh everyday self-care moment',
            'benefit' => 'lasting everyday confidence from simple, consistent oral-care routines',
            'tone' => 'clean, bright, calm and quietly confident',
            'subjects' => ['naturally smiling fictional adults in clean everyday lifestyle settings'],
            'objects' => ['plain everyday objects such as a simple glass of water or a folded neutral towel'],
            'setting' => 'clean high-end lifestyle mood with unidentifiable surroundings',
            'social' => 'everyday personal care and wellbeing, never a clinical scene',
            'energy' => 'LOW',
            'anchors' => ['oral wellness', 'natural smile', 'everyday care', 'confidence'],
        ],
        self::DIRECTION_DINING_SOCIAL => [
            'purpose' => 'dining experience awareness',
            'idea' => 'a shared, enjoyable meal in warm company',
            'activity' => 'fictional adults sharing an everyday meal in a social hospitality setting',
            'benefit' => 'a relaxed, memorable shared meal with attentive hospitality',
            'tone' => 'warm, social, appetizing without product focus',
            'subjects' => ['fictional adults sharing a meal in an unidentifiable social setting'],
            'objects' => ['simple neutral tableware with no brand identity', 'unbranded shared plates of everyday food, never an exact invented dish'],
            'setting' => 'generic warm hospitality mood with anonymous surroundings',
            'social' => 'shared table among fictional everyday people',
            'energy' => 'MEDIUM',
            'anchors' => ['shared meal', 'hospitality', 'social gathering', 'everyday food'],
        ],
        self::DIRECTION_LOCAL_COMMUNITY => [
            'purpose' => 'local presence and community update',
            'idea' => 'an approachable local presence rooted in the community',
            'activity' => 'everyday neighborhood life with fictional adults in an unidentifiable public mood',
            'benefit' => 'a friendly, reliable local option people can count on',
            'tone' => 'warm, local, down-to-earth',
            'subjects' => ['fictional everyday people in a neutral community-lifestyle mood'],
            'objects' => ['everyday neighborhood details without signs, streets or landmarks'],
            'setting' => 'generic seasonal community-lifestyle mood with no identifiable place',
            'social' => 'everyday neighborhood connection',
            'energy' => 'MEDIUM',
            'anchors' => ['local', 'community', 'friendly welcome', 'everyday life'],
        ],
        self::DIRECTION_GENERAL_PREMIUM => [
            'purpose' => 'general service awareness',
            'idea' => 'approachable premium everyday service',
            'activity' => 'fictional people enjoying a positive everyday service moment',
            'benefit' => 'an approachable, high-quality everyday experience',
            'tone' => 'warm, premium, approachable',
            'subjects' => ['fictional adults in a clean everyday lifestyle moment'],
            'objects' => ['neutral everyday objects with no brand identity'],
            'setting' => 'clean contemporary lifestyle mood with no identifying details',
            'social' => 'everyday social or personal moment',
            'energy' => 'MEDIUM',
            'anchors' => ['quality', 'everyday care', 'approachable service', 'warmth'],
        ],
    ];

    /**
     * @var array<int, string>
     */
    private const RO_DIACRITICS = ['ă', 'â', 'î', 'ș', 'ş', 'ț', 'ţ', 'Ă', 'Â', 'Î', 'Ș', 'Ț'];

    public function kernelFor(
        LocationSeoSuggestion $post,
        string $categoryGroup = 'general',
        ?string $language = null,
        ?string $season = null,
    ): GreplioVisualSemanticKernel {
        $language ??= $this->languageFor($post);
        $text = $this->contentText($post);
        $season ??= $this->seasonFor($post);
        $scores = $this->bankScores($text, $language);
        $direction = $this->directionFor($scores, $categoryGroup);
        $spec = self::DIRECTIONS[$direction] ?? self::DIRECTIONS[self::DIRECTION_GENERAL_PREMIUM];

        return new GreplioVisualSemanticKernel(
            language: $language,
            direction: $direction,
            purpose: $spec['purpose'],
            primaryIdea: $spec['idea'],
            primaryActivity: $spec['activity'],
            benefit: $spec['benefit'],
            emotionalTone: $spec['tone'],
            safeSubjects: $spec['subjects'],
            safeObjects: $spec['objects'],
            season: $season,
            settingClass: $spec['setting'],
            socialContext: $spec['social'],
            visualEnergy: $spec['energy'],
            semanticAnchors: $spec['anchors'],
        );
    }

    public function languageFor(LocationSeoSuggestion $post): string
    {
        $configured = mb_strtolower(trim((string) $post->language_code));
        if (in_array($configured, ['en', 'ro'], true)) {
            return $configured;
        }

        $text = mb_strtolower($this->contentText($post));
        foreach (self::RO_DIACRITICS as $marker) {
            if (str_contains($text, $marker)) {
                return 'ro';
            }
        }

        foreach (self::BANKS['welcome_intro']['ro'] as $word) {
            if (str_contains($text, $word)) {
                return 'ro';
            }
        }

        return 'en';
    }

    /**
     * @return array<string, int>
     */
    private function bankScores(string $text, string $language): array
    {
        $haystack = mb_strtolower($text);
        $scores = [];

        foreach (self::BANKS as $bank => $words) {
            $scores[$bank] = 0;
            $bankWords = $language === 'ro' ? $words['ro'] : $words['en'];
            if ($language === 'ro') {
                // Romanian copy commonly borrows a small set of English terms;
                // 'care' is deliberately excluded (it means "which/that" in RO).
                $bankWords = array_merge($bankWords, $this->sharedLoanWordsFor($bank));
            }
            foreach ($bankWords as $word) {
                $word = mb_strtolower(trim($word));
                if ($word === '') {
                    continue;
                }

                $needle = str_contains($word, ' ')
                    ? '/'.preg_quote($word, '/').'/u'
                    : '/\b'.preg_quote($word, '/').'/u';
                $count = preg_match_all($needle, $haystack) ?: 0;
                $scores[$bank] += $count;
            }
        }

        // English-only words in a Romanian post should not dominate.
        if ($language === 'ro') {
            $scores['welcome_intro'] = min($scores['welcome_intro'], 3);
            $scores['celebration'] = min($scores['celebration'], 3);
        }

        return $scores;
    }

    /**
     * Shared loanwords used by Romanian business copy, per bank. Never
     * includes ambiguous English words that collide with Romanian words
     * (e.g. "care").
     *
     * @return array<int, string>
     */
    private function sharedLoanWordsFor(string $bank): array
    {
        return match ($bank) {
            'celebration' => ['party', 'parties', 'event', 'festive'],
            'planning' => ['plan', 'plans', 'booking', 'book', 'schedule'],
            'hospitality' => ['feedback', 'service', 'staff', 'welcome', 'experience', 'community'],
            'dining' => ['cocktail', 'menu', 'drink'],
            'destination' => ['rooftop', 'city', 'view'],
            default => [],
        };
    }

    /**
     * @param  array<string, int>  $scores
     */
    private function directionFor(array $scores, string $categoryGroup): string
    {
        $oral = strtolower($categoryGroup) === 'dental' || $scores['oral_wellness'] >= 3;
        $celebrationPlanning = $scores['celebration'] >= 1 && $scores['planning'] >= 1;
        $welcome = $scores['welcome_intro'] >= 2;
        $hospitality = $scores['hospitality'] >= 1 || in_array(strtolower($categoryGroup), ['restaurant', 'bar', 'hospitality'], true);
        $dining = $scores['dining'] >= 2;
        $destination = $scores['destination'] >= 1;
        $local = $scores['local_update'] >= 2;

        if ($oral && ! $celebrationPlanning) {
            return self::DIRECTION_ORAL_WELLNESS;
        }

        if ($celebrationPlanning) {
            return self::DIRECTION_CELEBRATION_PLANNING;
        }

        if ($welcome) {
            return self::DIRECTION_WELCOME_INTRO;
        }

        if ($dining && ($destination || $scores['dining'] >= $scores['hospitality']) && $hospitality) {
            return self::DIRECTION_DINING_SOCIAL;
        }

        if ($hospitality) {
            return self::DIRECTION_HOSPITALITY_SOCIAL;
        }

        if ($local) {
            return self::DIRECTION_LOCAL_COMMUNITY;
        }

        return self::DIRECTION_GENERAL_PREMIUM;
    }

    private function contentText(LocationSeoSuggestion $post): string
    {
        $parts = [
            (string) $post->title,
            (string) $post->summary,
            (string) $post->suggested_post_text,
        ];

        if (filled($post->post_source_record_id)) {
            $candidate = LocationSeoSuggestion::query()->find((int) $post->post_source_record_id);
            if ($candidate !== null) {
                $parts[] = (string) $candidate->title;
                $parts[] = (string) $candidate->summary;
                $parts[] = (string) $candidate->suggested_post_text;
            }
        }

        return implode(' ', array_filter($parts, fn (string $part): bool => trim($part) !== ''));
    }

    private function seasonFor(LocationSeoSuggestion $post): string
    {
        $now = Carbon::now();
        $month = (int) $now->format('n');
        /** @var Location|null $location */
        $location = $post->location;
        $country = mb_strtolower(trim((string) ($location?->country ?: '')));
        $southern = in_array($country, [
            'australia', 'au', 'new zealand', 'nz', 'brazil', 'br', 'argentina', 'ar',
            'south africa', 'za', 'chile', 'cl', 'uruguay', 'uy', 'paraguay', 'py', 'peru', 'pe',
        ], true);
        $effective = $southern ? (($month + 6) % 12) + 1 : $month;

        return match (true) {
            in_array($effective, [12, 1, 2], true) => 'winter',
            in_array($effective, [3, 4, 5], true) => 'spring',
            in_array($effective, [6, 7, 8], true) => 'summer',
            default => 'early autumn',
        };
    }
}
