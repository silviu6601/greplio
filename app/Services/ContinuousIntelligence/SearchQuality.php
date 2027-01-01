<?php

namespace App\Services\ContinuousIntelligence;

/**
 * Deterministic reading of an unmeasured search idea. Measured demand is never judged here.
 * Rejected ideas are dropped; uncertain ones are kept apart and never become a recommendation.
 */
class SearchQuality
{
    public const CREDIBLE = 'credible';

    public const UNCERTAIN = 'uncertain';

    public const REJECTED = 'rejected';

    public function __construct(private readonly KeywordNormalizer $normalizer) {}

    /**
     * Why a phrase cannot safely be read as this business's customer, however much it is searched.
     *
     * @param  array<string, mixed>  $observation
     */
    public function ambiguity(string $keyword, array $observation): ?string
    {
        $keyword = mb_strtolower(trim($keyword));
        $trade = mb_strtolower(implode(' ', (array) data_get($observation, 'business.categories', [])).' '.data_get($observation, 'business.vertical', ''));
        $vehicleBusiness = preg_match('/\b(auto|automotive|car|truck|vehicle|motorcycle|transmission|tire|brake|muffler|rv)\b/u', $trade) === 1;
        $vehicleSearch = preg_match('/\b(auto|automotive|car|cars|truck|vehicle|motorcycle|rv|van|suv)\b/u', $keyword) === 1;
        $climate = preg_match('/\b(a ?c|air condition\w*|heating|heater|hvac|furnace)\b/u', $keyword) === 1;

        // A heater core is a part of the vehicle.
        if ($climate && $vehicleBusiness && ! $vehicleSearch && preg_match('/\bheater cores?\b/u', $keyword) !== 1) {
            return 'It usually means home heating and cooling, so its demand is not counted for vehicle work.';
        }
        if ($climate && ! $vehicleBusiness && $vehicleSearch) {
            return 'This reads as vehicle work.';
        }
        // Parts such as a catalytic converter, and anything repaired or fitted, are not online tools.
        if (! $vehicleBusiness && preg_match('/\b(tuner|metronome|calculator|converter)s?\b/u', $keyword) === 1
            && ! in_array($this->intent($keyword, $observation), ['repair', 'installation', 'replacement', 'emergency'], true)
            && preg_match('/\b(buy|shop|store|near me|for sale|price|pedal|clip)\b/u', $keyword) !== 1) {
            return 'People often mean a free online tool, not something to buy.';
        }

        return null;
    }

    /** @param  array<string, mixed>  $observation */
    public function intent(string $keyword, array $observation): string
    {
        $keyword = mb_strtolower($keyword);
        foreach ([
            'information' => '/\b(how (to|do|long|much)|what is|what are|why|meaning|definition|tutorial|diy|chords?|tabs|cum (se|sa)|ce este|ce inseamna|cat dureaza|vindecare|simptome|cauze|recenzii|pareri|opinii|turism(ul)?|tourism)\b/u',
            'emergency' => '/\b(emergency|urgent|24 ?(hour|hr|7)|urgente?|non stop|de urgenta)\b/u',
            'repair' => '/\b(repair\w*|fix\w*|reparatii?|repara\w*)\b/u',
            'installation' => '/\binstall\w*|montaj|instalare\w*\b/u',
            'replacement' => '/\breplac\w*|inlocuir\w*\b/u',
            'product' => '/\b(buy|for sale|order|delivery|used|price|pret|preturi|cumpar\w*|vanzare)\b/u',
        ] as $intent => $pattern) {
            if (preg_match($pattern, $keyword) === 1) {
                return $intent;
            }
        }

        return in_array(data_get($observation, 'business.vertical'), ['retail', 'restaurant'], true)
            && preg_match('/\b(shop|store|service|lesson|rental|event|catering|restaurant|bakery|cafe|florist)s?\b/u', $keyword) !== 1 ? 'product' : 'service';
    }

    /** @param  array<string, mixed>  $observation */
    public function of(string $keyword, array $observation): string
    {
        $keyword = mb_strtolower(trim($keyword));
        $words = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY);

        if ($this->intent($keyword, $observation) === 'information') {
            return self::REJECTED;
        }

        // How a business is contacted, information requests and "online near me" are not searches for a business.
        if (count($words) > 8
            || preg_match('/\b(by|over the) (phone|email|text|mail)\b|\b(how (to|do)|what is|questions?|phone number)\b|\b(warranty|allergen|contact) information\b/u', $keyword) === 1
            || preg_match('/\b(cancel(lation)?|reschedul\w*) (policy|my|an? appointment|booking)\b|\b(refund|return|privacy|shipping|warranty) policy( near me)?$|^(cancel|reschedule)\b/u', $keyword) === 1
            || preg_match('/\bonline\b.*\bnear me\b/u', $keyword) === 1
            // Institutions, districts and street addresses are navigation, not offerings.
            || preg_match('/\b(sector\s*\d+|umf\b|universit\w*|spital\w*|hospital\w*|strada|str\.|st\.|bulevard\w*|soseaua|calea|facultat\w*)\b/iu', $keyword) === 1) {
            return self::REJECTED;
        }
        // A feature on its own or a channel: someone may search it, unproven.
        if ($this->ambiguity($keyword, $observation) !== null || count(array_diff($words, ['near', 'me'])) > 6
            || preg_match('/\b(accessible|accessibility|parking|wifi|online (ordering|booking))\b/u', $keyword) === 1) {
            return self::UNCERTAIN;
        }
        $city = mb_strtolower((string) ($observation['city'] ?? ''));
        $language = (string) ($observation['language'] ?? 'en');
        $known = $this->stems(implode(' ', [
            ...(array) data_get($observation, 'business.categories', []),
            ...array_column((array) ($observation['demand'] ?? []), 'keyword'),
            ...(array) ($observation['listed_services'] ?? []),
        ]), $city, $language);

        // Two offerings in one phrase are believed only when the business shows both ("heating and air conditioning").
        foreach (preg_split('/\s+and\s+|\s*&\s*/u', $keyword, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (array_intersect($this->stems($part, $city, $language), $known) === []) {
                return self::UNCERTAIN;
            }
        }

        return self::CREDIBLE;
    }

    /** @return array<int, string> */
    private function stems(string $text, string $city, string $language = 'en'): array
    {
        $city = $this->normalizer->fold($city);
        $stop = array_flip($this->normalizer->stopwords($language));
        $words = array_filter(
            preg_split('/\W+/u', $this->normalizer->fold($text), -1, PREG_SPLIT_NO_EMPTY),
            fn (string $w): bool => mb_strlen($w) > 2
                && ! isset($stop[$w])
                && ! ($city !== '' && str_contains($city, $w)),
        );

        return array_values(array_unique(array_map(fn (string $w): string => mb_substr($this->normalizer->stem($w, $language), 0, 5), $words)));
    }
}
