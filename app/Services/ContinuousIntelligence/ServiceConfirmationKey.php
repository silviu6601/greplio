<?php

namespace App\Services\ContinuousIntelligence;

use App\Services\BusinessManager\ServiceIdentity;
use App\Services\Prospects\SearchIntelligenceService;

/**
 * One shared, deterministic identity for a service the owner is asked to confirm.
 *
 * The key is not a display name and it is not a translation table. It removes only
 * generic head words ("treatment", "service", "tratamentul") and the business's own
 * category vocabulary, so equivalent wordings in different languages and from
 * different sources reduce to the same decision without hardcoding any industry.
 * Distinct procedures and body parts always stay distinct.
 */
class ServiceConfirmationKey
{
    public function __construct(
        private readonly KeywordNormalizer $normalizer,
        private readonly SearchIntelligenceService $seeds,
    ) {}

    /**
     * The key for a name read from one observation. Equivalent wordings share a key,
     * while commercially distinct offerings never do.
     */
    public function key(string $name, array $observation): string
    {
        $language = mb_strtolower((string) ($observation['language'] ?? 'en'));
        $tokens = $this->tokens($name);

        if ($tokens === [] || array_intersect($tokens, $this->genericHeads($language)) === []) {
            return ServiceIdentity::canonical($name);
        }

        $core = array_values(array_filter(
            array_diff($tokens, $this->genericHeads($language)),
            fn (string $word): bool => ! in_array(mb_substr($word, 0, 6), $this->businessVocabularyPrefixes($observation, $language), true),
        ));

        return $core === [] ? ServiceIdentity::canonical($name) : 'core:'.implode(' ', $core);
    }

    /**
     * A generic head followed only by the business's own category words is broad
     * evidence, not a service the owner must confirm.
     */
    public function genericHeadOnly(string $name, array $observation): bool
    {
        $language = mb_strtolower((string) ($observation['language'] ?? 'en'));
        $tokens = $this->tokens($name);

        if ($tokens === [] || array_intersect($tokens, $this->genericHeads($language)) === []) {
            return false;
        }

        $remaining = array_values(array_diff($tokens, $this->genericHeads($language)));
        if ($remaining === []) {
            return true;
        }

        $vocabulary = $this->businessVocabularyPrefixes($observation, $language);

        foreach ($remaining as $word) {
            if (! in_array(mb_substr($word, 0, 6), $vocabulary, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The same key when only the Business Twin context is available, used by the
     * service inventory so it cannot drift from the opportunity engine.
     *
     * @param  array<string, mixed>  $context
     */
    public function fromContext(string $name, array $context): string
    {
        $language = (string) ($context['market']['language'] ?? 'en');
        $primary = (string) ($context['categories']['primary'] ?? '');
        $additional = array_values(array_filter((array) ($context['categories']['additional'] ?? []), 'is_string'));
        $observation = [
            'language' => $language,
            'business' => [
                'categories' => array_values(array_filter([$primary, ...$additional])),
                'canonical' => (array) ($context['categories']['canonical'] ?? []),
                'direct_categories' => array_values(array_filter([$primary])),
            ],
        ];

        return $this->key($name, $observation);
    }

    /** @return array<int, string> */
    private function tokens(string $name): array
    {
        return preg_split('/\s+/u', $this->normalizer->fold($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Language-specific generic head words, including common inflected and definite
     * forms so "treatment", "treatments", "tratamentul" and "tratamentele" all match.
     *
     * @return array<int, string>
     */
    public function genericHeads(string $language): array
    {
        $heads = [
            'ro' => [
                'tratament', 'tratamente', 'tratamentul', 'tratamentului', 'tratamentele', 'tratamentelor',
                'serviciu', 'servicii', 'serviciul', 'serviciile',
                'terapie', 'terapii', 'terapia', 'terapiile',
                'consiliere', 'consilierea', 'consultatii', 'consultatiile',
            ],
            'en' => ['treatment', 'treatments', 'service', 'services', 'therapy', 'therapies', 'counselling', 'counseling', 'consultation', 'consultations'],
            'de' => ['behandlung', 'behandlungen', 'therapie', 'therapien', 'service', 'beratung', 'beratungen'],
            'es' => ['tratamiento', 'tratamientos', 'servicio', 'servicios', 'terapia', 'terapias', 'consulta', 'consultas'],
            'fr' => ['traitement', 'traitements', 'service', 'services', 'therapie', 'therapies', 'consultation', 'consultations'],
            'it' => ['trattamento', 'trattamenti', 'servizio', 'servizi', 'terapia', 'terapie', 'consulenza', 'consulenze'],
            'pt' => ['tratamento', 'tratamentos', 'servico', 'servicos', 'terapia', 'terapias', 'consulta', 'consultas'],
        ];

        return array_values(array_unique([
            ...($heads[$language] ?? $heads['en']),
            'treatment', 'treatments', 'service', 'services', 'therapy', 'therapies', 'consultation', 'consultations',
        ]));
    }

    /**
     * The first six characters of every significant business-type word. A head word
     * followed only by these words ("tratamente stomatologice") is broad evidence.
     *
     * @return array<int, string>
     */
    private function businessVocabularyPrefixes(array $observation, string $language): array
    {
        $canonical = (array) ($observation['business']['canonical'] ?? []);
        $labels = array_values(array_unique(array_filter([
            ...(array) ($observation['business']['categories'] ?? []),
            data_get($canonical, 'primary.original_label'),
            data_get($canonical, 'primary.localized_label'),
            ...array_map(fn (array $identity): ?string => $identity['original_label'] ?? $identity['localized_label'] ?? null, (array) ($canonical['additional'] ?? [])),
        ], fn (mixed $label): bool => is_string($label) && $label !== '')));
        $terms = $labels;
        foreach ($labels as $label) {
            $terms = [...$terms, ...$this->seeds->seedTerms(['category' => $label], $language)];
        }
        $terms = array_values(array_unique(array_filter($terms, fn (mixed $term): bool => is_string($term) && $term !== '')));
        $vocabulary = [];
        foreach ($terms as $term) {
            foreach (preg_split('/\s+/u', $this->normalizer->fold($term), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                if (mb_strlen($word) >= 3) {
                    $vocabulary[] = mb_substr($word, 0, 6);
                }
            }
        }

        return array_values(array_unique($vocabulary));
    }
}
