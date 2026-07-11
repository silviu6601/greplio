<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use Illuminate\Support\Str;

class ReviewReplyLanguageResolver
{
    /**
     * @var array<string, array<int, string>>
     */
    private array $languageSignals = [
        'ro' => ['mulțumim', 'multumim', 'și', 'pentru', 'foarte', 'mâncare', 'servire', 'a fost', 'ă', 'â', 'î', 'ș', 'ț'],
        'en' => ['thank', 'great', 'service', 'food', 'was', 'were', 'very', 'the', 'and'],
        'es' => ['gracias', 'muy', 'servicio', 'comida', 'fue', 'estaba', 'visita', 'por', 'para'],
        'fr' => ['merci', 'très', 'service', 'nourriture', 'était', 'visite', 'accueil'],
        'de' => ['danke', 'sehr', 'essen', 'service', 'war', 'besuch', 'gut'],
        'it' => ['grazie', 'molto', 'cibo', 'servizio', 'era', 'visita', 'buono'],
        'pt' => ['obrigado', 'obrigada', 'muito', 'comida', 'serviço', 'foi', 'visita'],
        'nl' => ['dank', 'erg', 'eten', 'service', 'was', 'bezoek'],
        'pl' => ['dziękuję', 'bardzo', 'jedzenie', 'obsługa', 'było', 'wizyta'],
        'tr' => ['teşekkür', 'çok', 'yemek', 'hizmet', 'ziyaret', 'iyiydi'],
        'el' => ['ευχαριστ', 'πολύ', 'φαγητό', 'εξυπηρέτηση', 'επίσκεψη'],
        'ja' => ['ありがとう', 'とても', '料理', 'サービス', '訪問'],
        'ko' => ['감사', '정말', '음식', '서비스', '방문'],
        'zh' => ['谢谢', '餐', '服务', '很好', '访问'],
        'ar' => ['شكرا', 'جدا', 'الخدمة', 'الطعام', 'الزيارة'],
    ];

    /**
     * @var array<string, string>
     */
    private array $countryLanguageMap = [
        'RO' => 'ro',
        'ROMANIA' => 'ro',
        'ES' => 'es',
        'SPAIN' => 'es',
        'MX' => 'es',
        'MEXICO' => 'es',
        'CO' => 'es',
        'COLOMBIA' => 'es',
        'AR' => 'es',
        'ARGENTINA' => 'es',
        'CL' => 'es',
        'CHILE' => 'es',
        'PE' => 'es',
        'PERU' => 'es',
        'FR' => 'fr',
        'FRANCE' => 'fr',
        'DE' => 'de',
        'GERMANY' => 'de',
        'AT' => 'de',
        'AUSTRIA' => 'de',
        'IT' => 'it',
        'ITALY' => 'it',
        'PT' => 'pt',
        'PORTUGAL' => 'pt',
        'BR' => 'pt',
        'BRAZIL' => 'pt',
        'NL' => 'nl',
        'NETHERLANDS' => 'nl',
        'PL' => 'pl',
        'POLAND' => 'pl',
        'TR' => 'tr',
        'TURKEY' => 'tr',
        'GR' => 'el',
        'GREECE' => 'el',
        'JP' => 'ja',
        'JAPAN' => 'ja',
        'KR' => 'ko',
        'KOREA' => 'ko',
        'SOUTH KOREA' => 'ko',
        'CN' => 'zh',
        'CHINA' => 'zh',
        'TW' => 'zh',
        'TAIWAN' => 'zh',
        'SA' => 'ar',
        'SAUDI ARABIA' => 'ar',
        'AE' => 'ar',
        'UNITED ARAB EMIRATES' => 'ar',
        'US' => 'en',
        'USA' => 'en',
        'UNITED STATES' => 'en',
        'GB' => 'en',
        'UK' => 'en',
        'UNITED KINGDOM' => 'en',
        'CA' => 'en',
        'CANADA' => 'en',
        'AU' => 'en',
        'AUSTRALIA' => 'en',
        'IE' => 'en',
        'IRELAND' => 'en',
    ];

    /**
     * @var array<string, string>
     */
    private array $timezoneLanguageMap = [
        'Europe/Bucharest' => 'ro',
        'Europe/Madrid' => 'es',
        'Europe/Paris' => 'fr',
        'Europe/Berlin' => 'de',
        'Europe/Rome' => 'it',
        'Europe/Lisbon' => 'pt',
        'America/Sao_Paulo' => 'pt',
        'Europe/Amsterdam' => 'nl',
        'Europe/Warsaw' => 'pl',
        'Europe/Istanbul' => 'tr',
        'Europe/Athens' => 'el',
        'Asia/Tokyo' => 'ja',
        'Asia/Seoul' => 'ko',
        'Asia/Shanghai' => 'zh',
        'Asia/Taipei' => 'zh',
        'Asia/Riyadh' => 'ar',
        'Asia/Dubai' => 'ar',
    ];

    public function resolve(Review $review, ?ReviewAnalysisResult $analysisResult = null): ReviewReplyLanguageResolution
    {
        $review->loadMissing(['location', 'tenant']);
        $originalText = trim((string) $review->original_review_text);
        $reviewText = trim((string) $review->review_text);
        $metadataLanguage = $this->firstLanguage([
            $review->original_language,
            $review->provider_review_language,
            $review->displayed_review_text_language,
            $analysisResult?->detected_language,
        ]);
        $providerOriginalLanguage = $this->firstLanguage([
            $review->original_language,
            $review->provider_review_language,
        ]);

        if ($originalText !== '') {
            $inferred = $this->detectDominantLanguage($originalText);
            $declaredOriginalLanguage = $this->normalizeLocale($review->original_language);
            $language = $inferred ?? $declaredOriginalLanguage ?? 'en';

            return new ReviewReplyLanguageResolution($originalText, $language, 'original_review_text', $inferred !== null && $declaredOriginalLanguage !== null && $inferred !== $declaredOriginalLanguage, false);
        }

        if ($reviewText !== '') {
            $inferred = $this->detectDominantLanguage($reviewText);
            $language = $inferred ?? 'en';
            $providerOriginalLanguageWithoutOriginalText = $providerOriginalLanguage !== null;

            return new ReviewReplyLanguageResolution(
                $reviewText,
                $language,
                'review_text_inferred',
                $metadataLanguage !== null && $language !== $metadataLanguage,
                false,
                $providerOriginalLanguageWithoutOriginalText,
            );
        }

        $defaultLanguage = $this->businessDefaultLanguage($review);

        return new ReviewReplyLanguageResolution(
            '',
            $defaultLanguage ?? $metadataLanguage ?? 'en',
            $defaultLanguage !== null || $metadataLanguage === null ? 'location_default' : 'metadata_fallback',
            false,
            true,
        );
    }

    public function expectedLanguage(Review $review, ?ReviewAnalysisResult $analysisResult, ?string $text = null): string
    {
        if ($text === null) {
            return $this->resolve($review, $analysisResult)->replyLanguage;
        }

        $reviewText = $text ?? $this->reviewText($review);
        $textLanguage = $this->detectDominantLanguage($reviewText);

        if ($textLanguage !== null) {
            return $textLanguage;
        }

        $candidates = trim((string) $reviewText) === ''
            ? [$this->inferFromLocation($review->location)]
            : [$review->original_language, $analysisResult?->detected_language, $this->inferFromLocation($review->location)];

        foreach ($candidates as $candidate) {
            $normalized = $this->normalizeLocale($candidate);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        return 'en';
    }

    /** @param array<int, mixed> $candidates */
    private function firstLanguage(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (($language = $this->normalizeLocale(is_string($candidate) ? $candidate : null)) !== null) {
                return $language;
            }
        }

        return null;
    }

    private function businessDefaultLanguage(Review $review): ?string
    {
        foreach ([
            $review->location?->getAttribute('primary_language'),
            $review->location?->getAttribute('language'),
            $review->location?->getAttribute('locale'),
            $review->tenant?->getAttribute('primary_language'),
            $review->tenant?->getAttribute('language'),
            $review->tenant?->getAttribute('locale'),
            $this->inferFromLocation($review->location),
        ] as $candidate) {
            if (($language = $this->normalizeLocale(is_string($candidate) ? $candidate : null)) !== null) {
                return $language;
            }
        }

        return null;
    }

    public function detectDominantLanguage(?string $text): ?string
    {
        $text = trim((string) $text);

        if ($text === '') {
            return null;
        }

        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            return 'ar';
        }

        if (preg_match('/\p{Han}/u', $text) === 1) {
            return 'zh';
        }

        if (preg_match('/\p{Hiragana}|\p{Katakana}/u', $text) === 1) {
            return 'ja';
        }

        if (preg_match('/\p{Hangul}/u', $text) === 1) {
            return 'ko';
        }

        if (preg_match('/\p{Greek}/u', $text) === 1) {
            return 'el';
        }

        $normalized = ' '.Str::of($text)
            ->lower()
            ->replaceMatches('/[^\p{L}\p{N}]+/u', ' ')
            ->squish()
            ->toString().' ';
        $scores = [];

        foreach ($this->languageSignals as $language => $signals) {
            $scores[$language] = 0;

            foreach ($signals as $signal) {
                $needle = Str::lower($signal);
                $scores[$language] += mb_strlen($needle) === 1
                    ? substr_count($normalized, $needle) * 2
                    : substr_count($normalized, ' '.$needle.' ');
            }
        }

        arsort($scores);
        $topLanguage = array_key_first($scores);
        $topScore = $scores[$topLanguage] ?? 0;
        $runnerUpScore = count($scores) > 1 ? array_values($scores)[1] : 0;

        if ($topScore < 1 || $topScore === $runnerUpScore) {
            return null;
        }

        return $topLanguage;
    }

    public function normalizeLocale(?string $locale): ?string
    {
        if (! filled($locale)) {
            return null;
        }

        $locale = str_replace('-', '_', trim((string) $locale));
        $locale = Str::lower($locale);
        $base = Str::before($locale, '_');

        return array_key_exists($base, $this->languageSignals) ? $base : null;
    }

    public function inferFromLocation(?Location $location): ?string
    {
        if ($location === null) {
            return null;
        }

        foreach ([
            $location->country,
            $location->region,
            $this->countryCodeFromComponents($location),
        ] as $candidate) {
            $normalized = Str::upper(trim((string) $candidate));

            if ($normalized !== '' && array_key_exists($normalized, $this->countryLanguageMap)) {
                return $this->countryLanguageMap[$normalized];
            }
        }

        $timezone = trim((string) $location->timezone);

        if ($timezone !== '' && array_key_exists($timezone, $this->timezoneLanguageMap)) {
            return $this->timezoneLanguageMap[$timezone];
        }

        return null;
    }

    private function reviewText(Review $review): string
    {
        return trim((string) ($review->review_text ?: $review->original_review_text ?: ''));
    }

    private function countryCodeFromComponents(Location $location): ?string
    {
        $components = $location->address_components;

        if (! is_array($components)) {
            return null;
        }

        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }

            $types = array_map('strtolower', array_map('strval', $component['types'] ?? []));

            if (in_array('country', $types, true)) {
                return isset($component['short_name']) ? (string) $component['short_name'] : (isset($component['long_name']) ? (string) $component['long_name'] : null);
            }
        }

        return null;
    }
}
