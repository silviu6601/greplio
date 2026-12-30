<?php

namespace App\Services\ContinuousIntelligence;

use Illuminate\Support\Str;

/**
 * Deterministic, language-aware keyword handling shared by discovery, quality
 * and lifecycle. The original phrase is always preserved by the caller; the
 * values returned here are for matching only.
 *
 * - canonical() keeps accents and case-folds for storage/display consistency.
 * - fold() removes diacritics so "cafenea" and "cafenea" never count twice.
 * - variantKey() folds, drops language stopwords and light plurals, then sorts,
 *   so close wordings of one search are matched without mixing measurements.
 */
class KeywordNormalizer
{
    /**
     * Romanian plurals that a simple suffix rule would get wrong. Kept small on
     * purpose: only cases with a single, unambiguous singular form.
     *
     * @var array<string, string>
     */
    private const RO_PLURALS = [
        'baruri' => 'bar',
        'cabinete' => 'cabinet',
        'cafenele' => 'cafenea',
        'clinici' => 'clinica',
        'hoteluri' => 'hotel',
        'restaurante' => 'restaurant',
        'salonuri' => 'salon',
        'servicii' => 'serviciu',
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private const STOPWORDS = [
        'en' => ['near', 'me', 'nearby', 'best', 'top', 'the', 'a', 'an', 'in', 'on', 'at', 'for', 'of', 'and', 'or', 'to', 'from', 'with', 'local', 'service', 'services', 'company', 'companies', 'shop', 'store', 'open', 'that', 'your'],
        'ro' => ['aproape', 'de', 'lângă', 'linga', 'langa', 'cel', 'cea', 'cei', 'cele', 'mai', 'bun', 'bună', 'buna', 'bune', 'în', 'in', 'la', 'pe', 'și', 'si', 'sau', 'cu', 'pentru', 'un', 'o', 'serviciu', 'servicii', 'magazin', 'companie', 'firma', 'din'],
        'es' => ['cerca', 'de', 'mi', 'mejor', 'los', 'las', 'el', 'la', 'en', 'y', 'o', 'para', 'por', 'con', 'un', 'una', 'servicio', 'servicios', 'tienda', 'empresa'],
        'de' => ['in', 'der', 'die', 'das', 'nähe', 'nahe', 'beste', 'bester', 'besten', 'und', 'oder', 'für', 'mit', 'von', 'ein', 'eine'],
        'fr' => ['près', 'pres', 'de', 'meilleur', 'meilleure', 'les', 'le', 'la', 'en', 'à', 'a', 'et', 'ou', 'pour', 'avec', 'un', 'une', 'service'],
        'it' => ['vicino', 'a', 'migliore', 'migliori', 'il', 'lo', 'la', 'i', 'gli', 'le', 'in', 'e', 'o', 'per', 'con', 'un', 'una', 'servizio', 'servizi'],
        'pt' => ['perto', 'de', 'melhor', 'melhores', 'os', 'as', 'o', 'a', 'em', 'e', 'ou', 'para', 'com', 'um', 'uma', 'servico', 'servicos'],
        'nl' => ['in', 'de', 'het', 'een', 'buurt', 'nabij', 'dichtbij', 'beste', 'en', 'of', 'voor', 'met', 'van'],
        'pl' => ['w', 'poblizu', 'najlepszy', 'najlepsza', 'i', 'lub', 'dla', 'z', 'usluga', 'uslugi', 'sklep', 'firma'],
    ];

    public function canonical(string $phrase): string
    {
        $normalized = class_exists(\Normalizer::class)
            ? (\Normalizer::normalize($phrase, \Normalizer::FORM_C) ?: $phrase)
            : $phrase;

        return Str::squish(mb_strtolower(trim((string) $normalized)));
    }

    /**
     * Case- and accent-insensitive form used only for matching. The original
     * spelling (including diacritics) is kept separately by every caller.
     */
    public function fold(string $phrase): string
    {
        $canonical = $this->canonical($phrase);

        if (! class_exists(\Normalizer::class)) {
            return $canonical;
        }

        $decomposed = \Normalizer::normalize($canonical, \Normalizer::FORM_D);
        if ($decomposed === false) {
            return $canonical;
        }

        return Str::squish((string) preg_replace('/\p{Mn}+/u', '', $decomposed));
    }

    /**
     * @return array<int, string>
     */
    public function stopwords(string $language): array
    {
        $language = $this->normalizeLanguage($language);

        return self::STOPWORDS[$language] ?? self::STOPWORDS['en'];
    }

    /**
     * A conservative singularization used only to group close variants. It never
     * changes a word it is unsure about.
     */
    public function stem(string $word, string $language): string
    {
        $word = str_replace(["'", '’'], '', $this->fold($word));
        if (mb_strlen($word) < 3) {
            return $word;
        }

        $language = $this->normalizeLanguage($language);

        if ($language === 'en' && str_ends_with($word, 'ies') && mb_strlen($word) > 4) {
            return mb_substr($word, 0, -3).'y';
        }
        if (in_array($language, ['en', 'es', 'pt', 'nl', 'pl'], true)
            && str_ends_with($word, 's')
            && ! str_ends_with($word, 'ss')
            && mb_strlen($word) > 3) {
            return mb_substr($word, 0, -1);
        }
        if ($language === 'ro') {
            return self::RO_PLURALS[$word] ?? $word;
        }

        return $word;
    }

    /**
     * @param  array<int, string>  $extraStopwords
     */
    public function variantKey(string $phrase, string $language, array $extraStopwords = []): string
    {
        $words = preg_split('/\s+/u', $this->fold($phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = array_map(fn (string $word): string => $this->fold($word), [...$this->stopwords($language), ...$extraStopwords]);
        $stop = array_flip(array_filter($stop, fn (string $word): bool => $word !== ''));

        $words = array_values(array_unique(array_map(
            fn (string $word): string => $this->stem($word, $language),
            array_filter($words, fn (string $word): bool => $word !== '' && ! isset($stop[$this->fold($word)])),
        )));
        sort($words);

        return implode(' ', $words);
    }

    private function normalizeLanguage(string $language): string
    {
        return mb_strtolower(trim($language));
    }
}
