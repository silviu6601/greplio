<?php

namespace App\Services\Greplio;

use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use Illuminate\Support\Str;

class ReviewReplyContextAnalyzer
{
    /**
     * @var array<string, array<int, string>>
     */
    private array $languageSignals = [
        'ro' => ['și', 'pentru', 'foarte', 'mulțumim', 'mâncare', 'servire', 'a fost', 'recomand', 'ne pare rău', 'ă', 'â', 'î', 'ș', 'ț'],
        'en' => ['the', 'and', 'very', 'thank', 'great', 'good', 'service', 'food', 'was', 'were', 'really'],
        'es' => ['gracias', 'muy', 'servicio', 'comida', 'fue', 'estaba', 'porque', 'para', 'una', 'el', 'la'],
    ];

    /**
     * @var array<string, array{keywords: array<int, string>, aliases: array<int, string>}>
     */
    private array $topicMap = [
        'food' => ['keywords' => ['food', 'meal', 'dish', 'dishes', 'mâncare', 'preparate', 'comida'], 'aliases' => ['food_quality']],
        'drinks' => ['keywords' => ['drink', 'drinks', 'coffee', 'cocktail', 'cocktails', 'beer', 'vin', 'bere', 'cafea', 'băuturi', 'bebidas'], 'aliases' => []],
        'service' => ['keywords' => ['service', 'serviciu', 'servire', 'servicio'], 'aliases' => ['service', 'communication']],
        'staff' => ['keywords' => ['staff', 'team', 'server', 'manager', 'chelner', 'ospătar', 'echipă', 'personal', 'equipo'], 'aliases' => ['staff']],
        'wait time' => ['keywords' => ['wait', 'waiting', 'delay', 'slow', 'queue', 'wait time', 'așteptare', 'întârziere', 'lent', 'espera', 'retraso'], 'aliases' => ['wait_time']],
        'price/value' => ['keywords' => ['price', 'prices', 'value', 'cost', 'expensive', 'cheap', 'preț', 'prețuri', 'scump', 'valoare', 'precio', 'precios', 'caro'], 'aliases' => ['price', 'billing']],
        'atmosphere' => ['keywords' => ['atmosphere', 'music', 'vibe', 'ambience', 'atmosferă', 'ambient', 'ambiente'], 'aliases' => ['atmosphere']],
        'view' => ['keywords' => ['view', 'views', 'rooftop', 'panorama', 'priveliște', 'vista'], 'aliases' => []],
        'cleanliness' => ['keywords' => ['clean', 'dirty', 'spotless', 'cleanliness', 'curat', 'murdar', 'limpio', 'sucio'], 'aliases' => ['cleanliness']],
        'reservation' => ['keywords' => ['reservation', 'reservations', 'booking', 'appointment', 'rezervare', 'rezervări', 'reserva'], 'aliases' => ['booking']],
        'birthday/event' => ['keywords' => ['birthday', 'party', 'event', 'anniversary', 'zi de naștere', 'petrecere', 'evento', 'cumpleaños'], 'aliases' => []],
        'location' => ['keywords' => ['location', 'parking', 'downtown', 'central', 'locație', 'parcare', 'ubicación'], 'aliases' => ['location']],
        'accessibility' => ['keywords' => ['accessible', 'wheelchair', 'stairs', 'accessibility', 'accesibil', 'scaun cu rotile', 'accesibilidad'], 'aliases' => []],
        'product/service quality' => ['keywords' => ['quality', 'calitate', 'qualidad', 'product', 'products', 'treatment'], 'aliases' => ['product', 'products']],
    ];

    /**
     * @param  array{business_name: ?string, city: ?string, state: ?string, country: ?string, business_categories: array<int, string>, grounded_review_terms: array<int, string>, safe_business_terms: array<int, string>, seo_terms: array<int, string>}  $seoContext
     * @param  array{all: array<int, string>, positive: array<int, string>, negative: array<int, string>, grounding_text: string, highlight_text: string}  $detailSupport
     * @return array{review_analysis: array<string, mixed>, trusted_context: array<string, mixed>, local_keyword_plan: array<string, mixed>}
     */
    public function analyze(Review $review, ?ReviewAnalysisResult $analysisResult, array $seoContext, array $detailSupport): array
    {
        $review->loadMissing('location');

        $text = trim((string) ($review->review_text ?: $review->original_review_text ?: ''));
        $ratingOnly = $text === '';
        $expectedLanguage = $this->expectedLanguage($review, $analysisResult, $text);
        $groundedTopics = $this->groundedTopics($text, $analysisResult, $detailSupport);
        $trustedHighlights = $this->trustedHighlights($analysisResult?->review_highlights ?? []);
        $localMentions = $this->localMentions($text, $review, $seoContext);

        return [
            'review_analysis' => [
                'language' => $expectedLanguage,
                'dominant_language' => $expectedLanguage,
                'original_language' => $this->normalizeLanguageCode($review->original_language ?? $analysisResult?->detected_language),
                'rating' => $review->rating === null ? null : (int) $review->rating,
                'sentiment' => $this->analysisSentiment($review, $analysisResult, $ratingOnly),
                'review_topics' => $groundedTopics,
                'praise_points' => array_slice($detailSupport['positive'], 0, 3),
                'complaint_points' => array_slice($detailSupport['negative'], 0, 3),
                'named_staff_or_people' => $this->namedPeople($text, $review, $seoContext),
                'local_mentions' => $localMentions,
                'reportability_hints' => array_values(array_filter([
                    $analysisResult?->risk_level,
                    ...($analysisResult?->complaint_categories ?? []),
                ])),
                'rating_only' => $ratingOnly,
            ],
            'trusted_context' => [
                'business_name' => $seoContext['business_name'],
                'city' => $seoContext['city'],
                'state' => $seoContext['state'],
                'country' => $seoContext['country'],
                'postal_code' => $review->location?->postal_code,
                'business_type' => $seoContext['business_categories'][0] ?? null,
                'business_categories' => $seoContext['business_categories'],
                'google_profile_category' => $seoContext['business_categories'][0] ?? null,
                'approved_local_keywords' => array_values(array_unique(array_merge($localMentions, array_slice($seoContext['safe_business_terms'], 0, 4)))),
                'trusted_highlights' => $trustedHighlights,
                'language_locale' => $expectedLanguage,
            ],
            'local_keyword_plan' => $this->localKeywordPlan($seoContext, $detailSupport, $localMentions),
        ];
    }

    private function expectedLanguage(Review $review, ?ReviewAnalysisResult $analysisResult, string $text): string
    {
        $dominantTextLanguage = $this->dominantLanguageFromText($text);
        $hintLanguage = $this->normalizeLanguageCode($review->original_language ?? $analysisResult?->detected_language);

        if ($dominantTextLanguage !== null) {
            return $dominantTextLanguage;
        }

        if ($hintLanguage !== null) {
            return $hintLanguage;
        }

        return $this->defaultLanguageFromLocation($review);
    }

    private function defaultLanguageFromLocation(Review $review): string
    {
        $country = mb_strtolower((string) $review->location?->country);

        return match (true) {
            in_array($country, ['ro', 'rou'], true) || str_contains($country, 'romania') => 'ro',
            in_array($country, ['es', 'mx', 'co', 'ar', 'cl', 'pe'], true)
                || str_contains($country, 'spain')
                || str_contains($country, 'mexico')
                || str_contains($country, 'colombia')
                || str_contains($country, 'argentina')
                || str_contains($country, 'chile')
                || str_contains($country, 'peru') => 'es',
            default => 'en',
        };
    }

    private function dominantLanguageFromText(string $text): ?string
    {
        if ($text === '') {
            return null;
        }

        $normalized = ' '.mb_strtolower($text).' ';
        $scores = [];

        foreach ($this->languageSignals as $language => $signals) {
            $scores[$language] = 0;

            foreach ($signals as $signal) {
                $scores[$language] += substr_count($normalized, ' '.mb_strtolower($signal).' ');
                if (mb_strlen($signal) === 1) {
                    $scores[$language] += substr_count($normalized, $signal) * 2;
                }
            }
        }

        arsort($scores);
        $topLanguage = array_key_first($scores);
        $topScore = $scores[$topLanguage] ?? 0;
        $runnerUpScore = count($scores) > 1 ? array_values($scores)[1] : 0;

        if ($topScore < 2 || $topScore === $runnerUpScore) {
            return null;
        }

        return $topLanguage;
    }

    private function normalizeLanguageCode(?string $language): ?string
    {
        if (! filled($language)) {
            return null;
        }

        $language = Str::lower(trim((string) $language));

        return match (true) {
            str_starts_with($language, 'ro') => 'ro',
            str_starts_with($language, 'es') => 'es',
            str_starts_with($language, 'en') => 'en',
            default => null,
        };
    }

    private function analysisSentiment(Review $review, ?ReviewAnalysisResult $analysisResult, bool $ratingOnly): string
    {
        if ($ratingOnly) {
            return 'rating_only';
        }

        return match ($analysisResult?->sentiment ?? $review->sentiment) {
            'positive', 'negative', 'mixed', 'neutral' => (string) ($analysisResult?->sentiment ?? $review->sentiment),
            default => ((int) ($review->rating ?? 0) >= 4 ? 'positive' : ((int) ($review->rating ?? 0) <= 2 ? 'negative' : 'neutral')),
        };
    }

    /**
     * @param  array{all: array<int, string>, positive: array<int, string>, negative: array<int, string>, grounding_text: string, highlight_text: string}  $detailSupport
     * @return array<int, string>
     */
    private function groundedTopics(string $text, ?ReviewAnalysisResult $analysisResult, array $detailSupport): array
    {
        $haystack = mb_strtolower($text.' '.implode(' ', $detailSupport['all']).' '.implode(' ', $this->trustedHighlights($analysisResult?->review_highlights ?? [])));
        $topics = [];

        foreach ($this->topicMap as $topic => $config) {
            foreach ($config['keywords'] as $keyword) {
                if (str_contains($haystack, mb_strtolower($keyword))) {
                    $topics[] = $topic;

                    continue 2;
                }
            }

            foreach ($config['aliases'] as $alias) {
                if (in_array($alias, $analysisResult?->topics ?? [], true) || in_array($alias, $analysisResult?->complaint_categories ?? [], true) || in_array($alias, $analysisResult?->praise_categories ?? [], true)) {
                    $topics[] = $topic;

                    continue 2;
                }
            }
        }

        return array_values(array_unique($topics));
    }

    /**
     * @param  array<int|string, mixed>  $highlights
     * @return array<int, string>
     */
    private function trustedHighlights(array $highlights): array
    {
        $terms = [];

        foreach ($highlights as $highlight) {
            foreach (['feature', 'topic', 'category'] as $key) {
                $value = data_get($highlight, $key);

                if (is_string($value) && filled($value)) {
                    $terms[] = str($value)->replace('_', ' ')->squish()->toString();
                }
            }
        }

        return array_values(array_unique(array_filter($terms)));
    }

    /**
     * @param  array{business_name: ?string, city: ?string, state: ?string, country: ?string, business_categories: array<int, string>, grounded_review_terms: array<int, string>, safe_business_terms: array<int, string>, seo_terms: array<int, string>}  $seoContext
     * @return array<int, string>
     */
    private function localMentions(string $text, Review $review, array $seoContext): array
    {
        $mentions = [];

        foreach (array_filter([
            $seoContext['business_name'],
            $seoContext['city'],
            $review->location?->region,
            $review->location?->postal_code,
        ]) as $term) {
            if (is_string($term) && $text !== '' && stripos($text, $term) !== false) {
                $mentions[] = $term;
            }
        }

        return array_values(array_unique($mentions));
    }

    /**
     * @param  array{business_name: ?string, city: ?string, state: ?string, country: ?string, business_categories: array<int, string>, grounded_review_terms: array<int, string>, safe_business_terms: array<int, string>, seo_terms: array<int, string>}  $seoContext
     * @return array<int, string>
     */
    private function namedPeople(string $text, Review $review, array $seoContext): array
    {
        if ($text === '') {
            return [];
        }

        preg_match_all('/\b[A-ZĂÂÎȘȚ][\p{L}\'-]{2,}\b/u', $text, $matches);
        $blocked = array_map(
            fn (string $term): string => mb_strtolower($term),
            array_filter([
                $seoContext['business_name'],
                $seoContext['city'],
                $seoContext['state'],
                $seoContext['country'],
                $review->reviewer_name,
            ]),
        );

        $names = [];

        foreach ($matches[0] ?? [] as $candidate) {
            $normalized = mb_strtolower($candidate);

            if (in_array($normalized, $blocked, true) || in_array($normalized, ['great', 'thanks', 'thank', 'amazing', 'mulțumim'], true)) {
                continue;
            }

            $names[$normalized] = $candidate;
        }

        return array_values($names);
    }

    /**
     * @param  array{business_name: ?string, city: ?string, state: ?string, country: ?string, business_categories: array<int, string>, grounded_review_terms: array<int, string>, safe_business_terms: array<int, string>, seo_terms: array<int, string>}  $seoContext
     * @param  array{all: array<int, string>, positive: array<int, string>, negative: array<int, string>, grounding_text: string, highlight_text: string}  $detailSupport
     * @param  array<int, string>  $localMentions
     * @return array<string, mixed>
     */
    private function localKeywordPlan(array $seoContext, array $detailSupport, array $localMentions): array
    {
        $safeBusinessTerms = array_values(array_filter([
            $seoContext['business_name'],
            ...array_slice($seoContext['business_categories'], 0, 2),
        ]));
        $safeLocationTerms = array_values(array_unique(array_filter([
            $seoContext['city'],
            ...array_slice($localMentions, 0, 2),
        ])));
        $safeServiceTerms = array_values(array_slice($detailSupport['all'], 0, 3));
        $termsToAvoid = ['general', 'your experience', 'seo optimized', 'price', 'wait time', 'service', 'atmosphere'];
        $allowedReasons = [];

        foreach ($safeBusinessTerms as $term) {
            $allowedReasons[$term] = $term === ($seoContext['business_name'] ?? null) ? 'exact business name' : 'trusted business category';
        }

        foreach ($safeLocationTerms as $term) {
            $allowedReasons[$term] = $term === ($seoContext['city'] ?? null) ? 'trusted city from location profile' : 'explicitly mentioned local signal';
        }

        foreach ($safeServiceTerms as $term) {
            $allowedReasons[$term] = 'grounded in the review text or trusted highlights';
        }

        return [
            'safe_business_terms' => $safeBusinessTerms,
            'safe_location_terms' => $safeLocationTerms,
            'safe_service_terms' => $safeServiceTerms,
            'terms_to_avoid' => $termsToAvoid,
            'allowed_reasons' => $allowedReasons,
        ];
    }
}
