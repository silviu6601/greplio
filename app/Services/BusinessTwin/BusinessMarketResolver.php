<?php

namespace App\Services\BusinessTwin;

use App\Models\Location;
use Illuminate\Support\Str;

/**
 * Resolves the business's research market: country, locality, primary customer search
 * language and any secondary languages. Dashboard language is deliberately not involved.
 */
class BusinessMarketResolver
{
    /**
     * ISO country code => [country name, primary language]. This is a regional default only;
     * first-party business evidence and owner preference always win.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const REGION_TO_LOCALE = [
        'RO' => ['Romania', 'ro'],
        'US' => ['United States', 'en'],
        'GB' => ['United Kingdom', 'en'],
        'ES' => ['Spain', 'es'],
        'DE' => ['Germany', 'de'],
        'FR' => ['France', 'fr'],
        'IT' => ['Italy', 'it'],
        'PT' => ['Portugal', 'pt'],
        'NL' => ['Netherlands', 'nl'],
        'PL' => ['Poland', 'pl'],
        'CA' => ['Canada', 'en'],
        'BE' => ['Belgium', 'nl'],
        'AT' => ['Austria', 'de'],
        'CH' => ['Switzerland', 'de'],
        'SE' => ['Sweden', 'sv'],
        'NO' => ['Norway', 'no'],
        'DK' => ['Denmark', 'da'],
        'FI' => ['Finland', 'fi'],
        'CZ' => ['Czechia', 'cs'],
        'HU' => ['Hungary', 'hu'],
        'BG' => ['Bulgaria', 'bg'],
        'GR' => ['Greece', 'el'],
        'IE' => ['Ireland', 'en'],
        'AU' => ['Australia', 'en'],
        'NZ' => ['New Zealand', 'en'],
        'MX' => ['Mexico', 'es'],
        'BR' => ['Brazil', 'pt'],
        'AR' => ['Argentina', 'es'],
        'CL' => ['Chile', 'es'],
        'CO' => ['Colombia', 'es'],
        'JP' => ['Japan', 'ja'],
        'KR' => ['South Korea', 'ko'],
        'IN' => ['India', 'en'],
    ];

    /**
     * @return array{
     *     country: ?string,
     *     country_code: ?string,
     *     locality: ?string,
     *     language: ?string,
     *     secondary_languages: array<int, string>,
     *     source: ?string,
     *     confidence: string
     * }
     */
    public function resolve(Location $location): array
    {
        $evidence = $this->evidence($location);
        $countryCode = $evidence['country_code'];
        $country = $countryCode === null ? null : (self::REGION_TO_LOCALE[$countryCode][0] ?? null);
        if ($countryCode !== null && $country === null) {
            // Country observed but outside the curated table: preserve the code, do not guess
            // an English or US market.
            $country = $countryCode;
        }

        $preferred = Str::lower(trim((string) $location->search_language));
        $secondary = $this->languages((array) $location->secondary_search_languages);
        $profileLanguage = $evidence['language'];

        $language = $preferred !== '' ? $preferred : $profileLanguage;
        $source = $preferred !== '' ? 'owner_preference' : ($profileLanguage !== null ? 'connected_profile' : null);

        if ($language === null && $countryCode !== null && isset(self::REGION_TO_LOCALE[$countryCode])) {
            $language = self::REGION_TO_LOCALE[$countryCode][1];
            $source = 'regional_default';
        }

        // A legitimate multilingual market keeps its secondary languages without inventing one.
        if ($language !== null) {
            $secondary = array_values(array_unique(array_filter(
                [...$secondary, ...($profileLanguage !== null && $profileLanguage !== $language ? [$profileLanguage] : [])],
                fn (string $code): bool => $code !== '' && $code !== $language,
            )));
        }

        $confidence = match (true) {
            $preferred !== '' => 'high',
            $profileLanguage !== null && $countryCode !== null => 'high',
            $profileLanguage !== null || $countryCode !== null => 'medium',
            default => 'unresolved',
        };

        return [
            'country' => $country,
            'country_code' => $countryCode,
            'locality' => $evidence['locality'],
            'language' => $language,
            'secondary_languages' => $secondary,
            'source' => $source,
            'confidence' => $confidence,
        ];
    }

    /**
     * @return array{country_code: ?string, language: ?string, locality: ?string}
     */
    private function evidence(Location $location): array
    {
        $snapshot = app(BusinessIntelligenceContext::class)->connectedSnapshot($location);
        $authorized = (array) $snapshot?->normalized;
        $twin = app(BusinessTwinService::class)->latest($location);
        $public = (array) $twin?->public_profile;

        $countryCode = Str::upper(trim((string) (
            data_get($authorized, 'address.regionCode')
            ?: data_get($public, 'location.address_info.country_code')
            ?: ''
        )));
        if ($countryCode === '') {
            $countryCode = null;
        }

        $locality = trim((string) (
            data_get($authorized, 'address.locality')
            ?: data_get($public, 'location.address_info.city')
            ?: ''
        ));
        if ($locality === '') {
            $locality = null;
        }

        $language = Str::lower(trim((string) data_get($authorized, 'address.languageCode')));
        if ($language === '') {
            $website = app(BusinessIntelligenceContext::class)->websiteEvidence($location);
            $websiteLanguages = (array) data_get($website, 'languages', []);
            $language = $websiteLanguages === [] ? null : Str::lower(trim((string) reset($websiteLanguages)));
        }
        if ($language === '') {
            $language = null;
        }

        return ['country_code' => $countryCode, 'language' => $language, 'locality' => $locality];
    }

    /**
     * @param  array<int|string, mixed>  $languages
     * @return array<int, string>
     */
    private function languages(array $languages): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $language): string => Str::lower(trim((string) $language)),
            $languages,
        ), fn (string $code): bool => $code !== ''));
    }
}
