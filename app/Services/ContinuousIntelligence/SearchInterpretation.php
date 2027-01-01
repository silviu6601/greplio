<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\Prospects\QueryTaxonomy;
use App\Services\Prospects\SearchIntelligenceService;

/**
 * One shared, industry-agnostic reading of a search phrase.
 *
 * It separates what a phrase names (the business category itself, or a distinct
 * service/product the owner may not offer) from how customers qualified it
 * (city, neighborhood, price, opening hours, urgency, insurance, booking).
 * The exact phrase is always preserved by the caller for demand and ranking.
 */
class SearchInterpretation
{
    public const BUSINESS_TYPE = 'business_type';

    public const SERVICE = 'service';

    public const OWN_BRAND = 'own_brand';

    public const COMPETITOR_BRAND = 'competitor_brand';

    public const UNKNOWN = 'unknown';

    public function __construct(
        private readonly KeywordNormalizer $normalizer,
        private readonly KeywordRelevanceService $relevance,
    ) {}

    /**
     * @param  array<string, mixed>  $observation
     * @return array{concept: string, service: ?string, modifiers: array<int, string>, confirmation: string}
     */
    public function interpret(string $keyword, array $observation): array
    {
        $language = mb_strtolower((string) ($observation['language'] ?? 'en'));
        $tokens = $this->tokens($keyword);
        if ($this->informational($keyword, $language)) {
            return [...$this->result(self::UNKNOWN, null, ['informational'], []), 'informational' => true];
        }
        $categories = $this->categoryPhrases($observation, $language);
        $phrases = $this->phraseTokens($categories);
        usort($phrases, fn (array $a, array $b): int => count($b) <=> count($a));

        foreach ($phrases as $phrase) {
            $position = $this->findPhrase($tokens, $phrase);
            if ($position === null) {
                continue;
            }

            // Words before the category phrase ("Italienisches Restaurant", "best …") qualify the
            // category or cuisine; only words after it can name a distinct offering.
            $suffix = array_slice($tokens, $position + count($phrase));
            $stripped = $this->stripModifiers($suffix, $observation, $language, true);
            if ($stripped['unknown'] === []) {
                return $this->result(self::BUSINESS_TYPE, null, $stripped['modifiers'], $stripped['operational']);
            }
            // A single trailing token that names no action is a neighborhood (Brooklyn, Queens,
            // Tătărași), not a service. An action word ("plumber repair") stays an offering.
            if (count($suffix) === 1 && $stripped['unknown'] === [$suffix[0]]
                && app(QueryTaxonomy::class)->action($suffix[0]) === null) {
                return $this->result(self::BUSINESS_TYPE, null, [...$stripped['modifiers'], 'geographic'], $stripped['operational']);
            }

            return $this->result(self::SERVICE, implode(' ', $stripped['unknown']), $stripped['modifiers'], $stripped['operational']);
        }

        // No category phrase. The words that survive modifier stripping are the offering.
        $stripped = $this->stripModifiers($tokens, $observation, $language, false);
        if ($brand = $this->brand($keyword, $observation, $language)) {
            return $this->result($brand['kind'], null, [...$stripped['modifiers'], 'brand'], $stripped['operational']);
        }
        $offering = implode(' ', $stripped['unknown']);
        if ($offering === '') {
            return $this->result(self::UNKNOWN, null, $stripped['modifiers'], $stripped['operational']);
        }
        if ($this->practitionerTitle($offering, $language)) {
            return $this->result(self::UNKNOWN, null, [...$stripped['modifiers'], 'practitioner_title'], $stripped['operational']);
        }
        if (in_array($this->normalizer->fold($offering), $categories, true)
            || $this->relevance->isBusinessTypeTerm($offering, $observation)) {
            return $this->result(self::BUSINESS_TYPE, null, $stripped['modifiers'], $stripped['operational']);
        }
        // A single word that is not already part of the business's own vocabulary is ambiguous
        // research material, never a service to ask the owner about. Two exceptions are safe to
        // ask about generically: an urgency or hours qualifier turns a bare trade word into a
        // distinct service mode ("emergency plumbing"), and a delivery/service noun names an
        // offering even in a compound such as "Lieferservice".
        if (count($stripped['unknown']) === 1) {
            // A booking search ("urgent dental appointment") is about getting an
            // appointment, not a distinct service, so appointment wording stays out.
            if ((in_array('urgency', $stripped['modifiers'], true) || in_array('hours', $stripped['modifiers'], true))
                && ! in_array('appointment', $stripped['modifiers'], true)) {
                return $this->result(self::SERVICE, $this->modifierOffering($keyword, $observation, $language), $stripped['modifiers'], $stripped['operational']);
            }
            if ($this->serviceNoun($stripped['unknown'][0])) {
                return $this->result(self::SERVICE, $stripped['unknown'][0], $stripped['modifiers'], $stripped['operational']);
            }

            return $this->result(self::UNKNOWN, null, $stripped['modifiers'], $stripped['operational']);
        }

        return $this->result(self::SERVICE, $offering, $stripped['modifiers'], $stripped['operational']);
    }

    /**
     * A delivery or service noun names an offering even when it is a single
     * compound word. Kept language-generic: it checks the service nouns common
     * to the supported markets and a small set of delivery words.
     */
    private function serviceNoun(string $word): bool
    {
        $word = $this->normalizer->fold($word);

        return preg_match('/(service|dienst|servicio|servizio|servico|serviciu|serwis|usluga|uslugi)/u', $word) === 1
            || in_array($word, [
                'delivery', 'deliveries', 'takeaway', 'takeout',
                'lieferung', 'lieferdienst', 'lieferservice',
                'livrare', 'livrari',
                'entrega', 'entregas', 'reparto',
                'livraison',
                'dostawa', 'dostawy',
            ], true);
    }

    /**
     * Rebuild an offering from the original wording while keeping only the
     * urgency/hours qualifiers and the unknown word(s). Other modifiers (price,
     * insurance, appointment, proximity, geographic and stop words) do not name
     * the offering and stay out of the result.
     */
    private function modifierOffering(string $keyword, array $observation, string $language): string
    {
        $stop = array_flip($this->normalizer->stopwords($language));
        $city = $this->normalizer->fold((string) ($observation['city'] ?? ''));
        $locality = $this->normalizer->fold((string) data_get($observation, 'market.locality', ''));
        $words = $this->modifierWords($language);
        $kept = [];

        foreach ($this->tokens($keyword) as $token) {
            if (isset($stop[$token]) || $this->isPlaceToken($token, $city, $locality)) {
                continue;
            }
            $type = null;
            foreach ($words as $kind => $list) {
                if (in_array($token, $list, true)) {
                    $type = $kind;

                    break;
                }
            }
            if ($type !== null && ! in_array($type, ['urgency', 'hours'], true)) {
                continue;
            }
            $kept[] = $token;
        }

        return implode(' ', $kept);
    }

    /**
     * A search naming a person's title or qualification is not a service the
     * owner can be asked to add. The category check has already run, so words
     * such as "dentist" that name the business type are not blocked here; only
     * the remaining offering is inspected.
     */
    private function practitionerTitle(string $offering, string $language): bool
    {
        $tokens = preg_split('/\s+/u', $this->normalizer->fold($offering), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($tokens === []) {
            return false;
        }

        $titles = [
            'en' => ['specialist', 'specialists', 'surgeon', 'doctor', 'physician', 'therapist', 'technician', 'trainer', 'coach', 'consultant'],
            'ro' => ['specialist', 'specialisti', 'specialistul', 'chirurg', 'doctor', 'medic', 'terapeut', 'tehnician', 'antrenor', 'consultant'],
            'de' => ['spezialist', 'facharzt', 'arzt', 'therapeut', 'techniker', 'berater'],
            'es' => ['especialista', 'cirujano', 'medico', 'terapeuta', 'tecnico', 'entrenador', 'consultor'],
            'fr' => ['specialiste', 'chirurgien', 'medecin', 'therapeute', 'technicien', 'entraineur', 'consultant'],
            'it' => ['specialista', 'chirurgo', 'medico', 'terapeuta', 'tecnico', 'allenatore', 'consulente'],
            'pt' => ['especialista', 'cirurgiao', 'medico', 'terapeuta', 'tecnico', 'treinador', 'consultor'],
        ];
        $titles = $titles[$language] ?? $titles['en'];

        foreach ($tokens as $token) {
            if (in_array($token, $titles, true)
                || preg_match('/(ologist|iatrist|iatrician|odontist|opath|osurgeon)$/u', $token) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Phrases that ask for information or navigation, never for a local service. */
    private function informational(string $keyword, string $language): bool
    {
        $folded = $this->normalizer->fold($keyword);

        return preg_match('/\b(how (to|do|long|much)|what is|what are|why|tutorial|definition|diy|chords?|tabs|meaning)\b/u', $folded) === 1
            || preg_match('/\b(cum (se|sa)|ce este|ce inseamna|cat dureaza|cat costa|vindecare|simptome|cauze|recenzii|pareri|opinii|review|reviews|turism(ul)?|tourism)\b/u', $folded) === 1
            || preg_match('/\b(acasa|de casa)\b/u', $folded) === 1
            || preg_match('/\bwww\b|\.ro\b|\.com\b/u', $folded) === 1;
    }

    /**
     * A leading word that is not part of the business vocabulary before a business-type word is
     * a brand, not an offering: "velvet stomatologie" and "zeeddent clinic" name another
     * business, while "white dental clinic preturi" names a competitor with commercial intent.
     *
     * @return ?array{kind: string, brand: string}
     */
    private function brand(string $keyword, array $observation, string $language): ?array
    {
        $tokens = $this->tokens($keyword);
        if ($tokens === []) {
            return null;
        }
        $business = $this->businessTypeTokens($observation, $language);
        $own = $this->ownBrandTokens($observation, $language);
        $known = $this->knownBrandTokens($observation, $language);
        $stop = array_flip($this->normalizer->stopwords($language));
        $words = $this->modifierWords($language);
        $skip = array_flip([...$stop, ...$words['price'], ...$words['hours'], ...$words['urgency'], ...$words['insurance'], ...$words['appointment'], ...$words['proximity']]);

        foreach ($tokens as $index => $token) {
            if (! isset($business[$token])) {
                continue;
            }
            $prefix = array_values(array_filter(
                array_slice($tokens, 0, $index),
                fn (string $word): bool => ! isset($skip[$word]) && ! $this->isPlaceToken($word, $this->normalizer->fold((string) ($observation['city'] ?? '')), $this->normalizer->fold((string) data_get($observation, 'market.locality', ''))),
            ));
            if ($prefix === []) {
                return null;
            }
            $brand = implode(' ', $prefix);
            if (in_array($brand, $own, true)) {
                return ['kind' => self::OWN_BRAND, 'brand' => $brand];
            }
            if (in_array($brand, $known, true)) {
                return ['kind' => self::COMPETITOR_BRAND, 'brand' => $brand];
            }

            return ['kind' => self::COMPETITOR_BRAND, 'brand' => $brand];
        }

        return null;
    }

    /**
     * @return array<string, true> significant business-type words from category labels and seeds
     */
    private function businessTypeTokens(array $observation, string $language): array
    {
        $tokens = [];
        foreach ($this->categoryPhrases($observation, $language) as $phrase) {
            foreach ($this->tokens($phrase) as $word) {
                $tokens[$word] = true;
            }
        }

        return $tokens;
    }

    /** @return array<int, string> own-brand significant word sequences */
    private function ownBrandTokens(array $observation, string $language): array
    {
        $names = array_values(array_filter([
            (string) data_get($observation, 'business.name', ''),
            ...(array) data_get($observation, 'business.own_names', []),
        ], fn (string $name): bool => trim($name) !== ''));
        $stop = array_flip($this->normalizer->stopwords($language));
        $out = [];
        foreach ($names as $name) {
            $words = array_values(array_filter(
                $this->tokens($name),
                fn (string $word): bool => mb_strlen($word) >= 3 && ! isset($stop[$word]),
            ));
            if ($words !== []) {
                $out[] = implode(' ', $words);
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<int, string> competitor brands held in the shared profiles */
    private function knownBrandTokens(array $observation, string $language): array
    {
        $stop = array_flip($this->normalizer->stopwords($language));
        $out = [];
        foreach ((array) ($observation['competitors'] ?? []) as $profile) {
            $words = array_values(array_filter(
                $this->tokens((string) ($profile['name'] ?? '')),
                fn (string $word): bool => mb_strlen($word) >= 3 && ! isset($stop[$word]),
            ));
            if ($words !== []) {
                $out[] = implode(' ', $words);
            }
            foreach (['website', 'domain'] as $field) {
                $host = parse_url((string) ($profile[$field] ?? ''), PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $out[] = $this->normalizer->fold(preg_replace('/^www\./', '', $host));
                }
            }
        }

        return array_values(array_unique(array_filter($out)));
    }

    /**
     * @param  array<int, string>  $categories  folded category seed phrases
     * @return array<int, array<int, string>>
     */
    private function phraseTokens(array $categories): array
    {
        return array_values(array_filter(array_map(fn (string $phrase): array => $this->tokens($phrase), $categories),
            fn (array $tokens): bool => $tokens !== []));
    }

    /**
     * @return array<int, string> folded category phrases: localized labels plus market seed wording
     */
    private function categoryPhrases(array $observation, string $language): array
    {
        $phrases = array_values(array_filter(array_map(fn (mixed $category): string => $this->normalizer->fold((string) $category),
            (array) data_get($observation, 'business.categories', []))));
        $canonical = (array) data_get($observation, 'business.canonical', []);
        $labels = $phrases;
        foreach ([...array_filter([$canonical['primary'] ?? null]), ...(array) ($canonical['additional'] ?? [])] as $identity) {
            foreach (['original_label', 'localized_label'] as $field) {
                $label = is_array($identity) ? ($identity[$field] ?? null) : null;
                if (is_string($label) && trim($label) !== '') {
                    $labels[] = $this->normalizer->fold(trim($label));
                }
            }
        }
        $labels = array_values(array_unique($labels));

        foreach ($labels as $label) {
            $business = ['category' => $label, 'canonical' => $canonical];
            foreach (app(SearchIntelligenceService::class)->seedTerms($business, $language) as $seed) {
                $folded = $this->normalizer->fold((string) $seed);
                if ($folded !== '') {
                    $phrases[] = $folded;
                }
            }
        }

        // The labels themselves are how customers name the business type ("dental clinic"), so
        // they are matched before any seed expansion.
        return array_values(array_unique([...$labels, ...$phrases]));
    }

    /**
     * Removes the words that qualify a search rather than name the offering.
     *
     * @param  array<int, string>  $tokens  folded tokens
     * @param  array<string, mixed>  $observation
     * @return array{unknown: array<int, string>, modifiers: array<int, string>, operational: array<int, string>}
     */
    private function stripModifiers(array $tokens, array $observation, string $language, bool $neighborhood): array
    {
        $stop = array_flip($this->normalizer->stopwords($language));
        $city = $this->normalizer->fold((string) ($observation['city'] ?? ''));
        $locality = $this->normalizer->fold((string) data_get($observation, 'market.locality', ''));
        $words = $this->modifierWords($language);
        $phrases = $this->modifierPhrases($language);
        $unknown = [];
        $modifiers = [];
        $operational = [];
        $sawCity = false;
        $index = 0;

        while ($index < count($tokens)) {
            $matchedPhrase = null;
            foreach ($phrases as $type => $list) {
                foreach ($list as $phrase) {
                    $part = $this->tokens($phrase);
                    if ($part === [] || count($part) > count($tokens) - $index) {
                        continue;
                    }
                    if ($this->matchesAt($tokens, $index, $part)) {
                        $matchedPhrase = [$type, count($part)];
                        break 2;
                    }
                }
            }
            if ($matchedPhrase !== null) {
                [$type, $length] = $matchedPhrase;
                $modifiers[] = $type;
                if (in_array($type, ['hours', 'insurance', 'urgency'], true)) {
                    $operational[] = $type;
                }
                $index += $length;

                continue;
            }

            $token = $tokens[$index];
            $type = null;
            if (isset($stop[$token])) {
                $type = 'stop';
            } elseif ($this->isPlaceToken($token, $city, $locality)) {
                $type = 'geographic';
                $sawCity = true;
            } elseif ($neighborhood && in_array($token, $this->attributeWords($language), true)) {
                $type = 'attribute';
            } else {
                foreach ($words as $kind => $list) {
                    if (in_array($token, $list, true)) {
                        $type = $kind;
                        break;
                    }
                }
            }

            if ($type === 'stop') {
                $index++;

                continue;
            }
            if ($type === null) {
                // In a category-led phrase an unrecognized trailing token after the city is a
                // neighborhood, not a service. Otherwise it is part of the offering.
                if ($neighborhood && $sawCity) {
                    $modifiers[] = 'geographic';
                } else {
                    $unknown[] = $token;
                }
            } elseif ($type !== 'geographic') {
                $modifiers[] = $type;
                if (in_array($type, ['hours', 'insurance', 'urgency'], true)) {
                    $operational[] = $type;
                }
            } else {
                $modifiers[] = 'geographic';
            }
            $index++;
        }

        $unknown = array_values(array_filter($unknown, fn (string $token): bool => $token !== ''));

        return [
            'unknown' => $unknown,
            'modifiers' => array_values(array_unique($modifiers)),
            'operational' => array_values(array_unique($operational)),
        ];
    }

    /**
     * @param  array<int, string>  $tokens
     * @param  array<int, string>  $phrase
     */
    private function matchesAt(array $tokens, int $index, array $phrase): bool
    {
        foreach ($phrase as $offset => $word) {
            if (($tokens[$index + $offset] ?? null) !== $word) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $tokens
     * @param  array<int, string>  $phrase
     */
    private function findPhrase(array $tokens, array $phrase): ?int
    {
        for ($index = 0; $index <= count($tokens) - count($phrase); $index++) {
            if ($this->matchesAt($tokens, $index, $phrase)) {
                return $index;
            }
        }

        return null;
    }

    private function isPlaceToken(string $token, string $city, string $locality): bool
    {
        foreach (array_filter([$city, $locality]) as $place) {
            if (str_contains($place, $token) || str_contains($token, $place)) {
                return true;
            }
            foreach ($this->tokens($place) as $placeToken) {
                if ($token === $placeToken) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        return preg_split('/\s+/u', $this->normalizer->fold($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function modifierWords(string $language): array
    {
        $common = [
            'price' => ['price', 'prices', 'cost', 'costs', 'rate', 'rates', 'cheap', 'affordable', 'pret', 'preturi', 'costuri', 'tarif', 'tarife', 'precio', 'precios', 'coste', 'costes', 'tarifa', 'tarifas', 'barato', 'prix', 'prezzo', 'prezzi', 'costo', 'tariffe', 'preco', 'precos', 'custo', 'custos', 'cena', 'ceny', 'koszt', 'prijs', 'prijzen', 'kosten', 'preis', 'preise', 'gunstig'],
            'hours' => ['24', '24h', '24hr', 'nonstop', 'orar', 'program', 'hours', 'hour', 'stunden', 'horas', 'heures', 'ore'],
            'urgency' => ['urgent', 'urgently', 'emergency', 'urgenta', 'urgente', 'urgences', 'urgencias', 'urgences'],
            'insurance' => ['insurance', 'medicaid', 'medicare', 'nhs', 'cas', 'cnas', 'asigurare', 'asigurari', 'decontat', 'decontare', 'krankenkasse', 'seguro', 'mutua', 'versicherung'],
            'appointment' => ['appointment', 'appointments', 'booking', 'book', 'programare', 'programari', 'termin', 'cita', 'rendezvous', 'appuntamento'],
            'proximity' => ['near', 'nearby', 'aproape', 'langa', 'linga', 'cerca', 'pres', 'vicino', 'perto', 'dichtbij', 'nabij', 'poblizu', 'centro', 'center', 'del'],
        ];

        return match ($language) {
            'ro' => $common,
            'en' => $common,
            'de' => $common,
            'es' => $common,
            'fr' => $common,
            'it' => $common,
            'pt' => $common,
            'nl' => $common,
            'pl' => $common,
            default => $common,
        };
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function modifierPhrases(string $language): array
    {
        $common = [
            'hours' => ['non stop', '24 de ore', '24 ore', '24 hours', '24 hour', '24 stunden', 'open now', 'abierto ahora', 'nonstop'],
            'urgency' => ['de urgenta', 'de urgență', 'urgent care', 'emergency dental'],
            'insurance' => ['casa de asigurari', 'casa de sanatate', 'asigurare de sanatate', 'health insurance'],
            'appointment' => ['programare online', 'book appointment', 'make appointment'],
            'price' => ['cat costa', 'how much', 'cu cat'],
            'proximity' => ['near me', 'de mine', 'aproape de', 'langa mine', 'cerca de mi', 'près de', 'vicino a'],
        ];

        return $common;
    }

    /**
     * Facility, amenity and booking-condition words that qualify a place rather than name a
     * service. Only applied to a category-led phrase, so "pool repair" for a pool company is
     * never mistaken for a hotel amenity.
     *
     * @return array<int, string>
     */
    private function attributeWords(string $language): array
    {
        return [
            'terrasse', 'terrace', 'piscina', 'pool', 'parking', 'wifi', 'wi-fi', 'accessible', 'accessibility',
            'balcon', 'balcony', 'garden', 'garten', 'jardin', 'sauna', 'gym', 'fitness', 'breakfast', 'desayuno',
            'fruhstuck', 'petit-dejeuner', 'colazione', 'air', 'conditioning', 'climatise', 'klimaanlage', 'incluido',
            'included', 'inclus', 'inklusive', 'en-suite', 'ensuite',
        ];
    }

    /**
     * @param  array<int, string>  $modifiers
     * @param  array<int, string>  $operational
     * @return array{concept: string, service: ?string, modifiers: array<int, string>, confirmation: string}
     */
    private function result(string $concept, ?string $service, array $modifiers, array $operational): array
    {
        return [
            'concept' => $concept,
            'service' => $service,
            'modifiers' => $modifiers,
            'confirmation' => match (true) {
                $concept !== self::SERVICE => 'none',
                in_array('hours', $operational, true) => 'hours',
                in_array('insurance', $operational, true) => 'insurance',
                default => 'service',
            },
        ];
    }
}
