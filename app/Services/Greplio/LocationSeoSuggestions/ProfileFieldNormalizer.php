<?php

namespace App\Services\Greplio\LocationSeoSuggestions;

use App\Models\LocationSeoSuggestion;

class ProfileFieldNormalizer
{
    public const FIELD_WEBSITE = 'website';

    public const FIELD_PHONE = 'phone';

    public const FIELD_BUSINESS_HOURS = 'business_hours';

    public const FIELD_ADDRESS = 'address';

    public const FIELD_BUSINESS_DESCRIPTION = 'business_description';

    public const FIELD_BUSINESS_CATEGORIES = 'business_categories';

    public const FIELD_LOGO = 'logo';

    public const FIELD_PHOTOS = 'photos';

    public const FIELD_SERVICES = 'services';

    public const FIELD_PRODUCTS = 'products';

    public const FIELD_OPENING_DATE = 'opening_date';

    public const FIELD_MENU = 'menu';

    public const FIELD_BOOKING_LINK = 'booking_link';

    public const FIELD_ATTRIBUTES = 'attributes';

    public const FIELD_SOCIAL_LINKS = 'social_links';

    public const FIELD_OTHER_PROFILE_DETAILS = 'other_profile_details';

    /**
     * @return array<string, array<int, string>>
     */
    public static function patterns(): array
    {
        return [
            self::FIELD_WEBSITE => [
                'website', 'web site', 'site', 'url', 'link', 'domain',
                'site web', 'sitio web', 'site-ul', 'website-ul',
            ],
            self::FIELD_PHONE => [
                'phone', 'phone number', 'telephone', 'contact number',
                'call', 'tel', 'telefon', 'numar de telefon', 'nr. telefon',
                'numéro de téléphone', 'teléfono', 'telefonul',
            ],
            self::FIELD_BUSINESS_HOURS => [
                'hours', 'opening hours', 'business hours', 'schedule',
                'timetable', 'program', 'programul de functionare',
                'program de functionare', 'programul', 'ore', 'orar',
                'horaire', 'horarios', 'orar de functionare', 'functionare',
            ],
            self::FIELD_ADDRESS => [
                'address', 'location address', 'street',
                'adresa', 'adresse', 'dirección',
            ],
            self::FIELD_BUSINESS_DESCRIPTION => [
                'description', 'business description', 'about',
                'descriere', 'descrierea afacerii', 'descripción',
                "description de l'entreprise",
            ],
            self::FIELD_BUSINESS_CATEGORIES => [
                'category', 'categories', 'business category',
                'categorie', 'categorii', 'categoria', 'categoría',
            ],
            self::FIELD_LOGO => [
                'logo', 'visual identity', 'identity',
                'identitate vizuala', 'identité visuelle',
                'main image', 'imagine principala',
            ],
            self::FIELD_PHOTOS => [
                'photo', 'photos', 'images', 'poze', 'fotografii',
                'imagenes', 'imágenes', 'imagine', 'image',
            ],
            self::FIELD_SERVICES => [
                'service', 'services', 'servicii', 'servicios',
            ],
            self::FIELD_PRODUCTS => [
                'product', 'products', 'produse', 'productos',
            ],
            self::FIELD_OPENING_DATE => [
                'opening date', 'open date', 'launch date',
            ],
            self::FIELD_MENU => [
                'menu', 'meniu',
            ],
            self::FIELD_BOOKING_LINK => [
                'booking', 'reservation', 'rezervare',
            ],
            self::FIELD_ATTRIBUTES => [
                'attribute', 'attributes', 'atribute',
            ],
            self::FIELD_SOCIAL_LINKS => [
                'social', 'facebook', 'instagram', 'twitter',
            ],
            self::FIELD_OTHER_PROFILE_DETAILS => [
                'essential details', 'key details', 'profile details',
                'business details', 'date esentiale',
                'informatii esentiale',
                'profilului', 'profilul', 'detalles esenciales',
                'informations essentielles',
            ],
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function extractFields(LocationSeoSuggestion $suggestion): array
    {
        $detected = [];
        $seen = [];

        $structuredFields = data_get($suggestion->metadata, 'missing_fields')
            ?? data_get($suggestion->metadata, 'profile_missing_fields');

        if (is_array($structuredFields)) {
            foreach ($structuredFields as $field) {
                $canonical = self::normalizeToken((string) $field);
                if ($canonical !== null && ! isset($seen[$canonical])) {
                    $detected[] = $canonical;
                    $seen[$canonical] = true;
                }
            }
        }

        $evidence = (array) ($suggestion->evidence ?? []);
        $evidenceText = collect($evidence)
            ->map(fn (array $row): string => (string) ($row['detail'] ?? ''))
            ->implode(' ');

        if ($evidenceText !== '') {
            foreach (self::normalizeText($evidenceText) as $field) {
                if (! isset($seen[$field])) {
                    $detected[] = $field;
                    $seen[$field] = true;
                }
            }
        }

        if (empty($detected)) {
            $cleaned = self::cleanTitle($suggestion->title);

            foreach (self::normalizeText($cleaned) as $field) {
                if (! isset($seen[$field])) {
                    $detected[] = $field;
                    $seen[$field] = true;
                }
            }
        }

        self::sortFields($detected);

        return $detected;
    }

    /**
     * @param  array<int, string>  $fields
     */
    public static function buildLabel(array $fields): string
    {
        if (empty($fields)) {
            return __('Complete missing Google Business Profile details');
        }

        if (count($fields) === 1) {
            return self::fieldLabel(reset($fields));
        }

        if (count($fields) === 2) {
            return __('Add :first and :second to Google Business Profile', [
                'first' => self::fieldName(reset($fields)),
                'second' => self::fieldName(end($fields)),
            ]);
        }

        $last = array_pop($fields);
        $list = implode(', ', array_map(fn ($f) => self::fieldName($f), $fields));

        return __('Add :list, and :last to Google Business Profile', [
            'list' => $list,
            'last' => self::fieldName($last),
        ]);
    }

    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            self::FIELD_WEBSITE => __('Add website to Google Business Profile'),
            self::FIELD_PHONE => __('Add phone number to Google Business Profile'),
            self::FIELD_BUSINESS_HOURS => __('Add business hours to Google Business Profile'),
            self::FIELD_ADDRESS => __('Add address to Google Business Profile'),
            self::FIELD_BUSINESS_DESCRIPTION => __('Add business description to Google Business Profile'),
            self::FIELD_BUSINESS_CATEGORIES => __('Add business categories to Google Business Profile'),
            self::FIELD_LOGO => __('Add a logo or main image to Google Business Profile'),
            self::FIELD_PHOTOS => __('Add photos to Google Business Profile'),
            self::FIELD_SERVICES => __('Add services to Google Business Profile'),
            self::FIELD_PRODUCTS => __('Add products to Google Business Profile'),
            self::FIELD_OPENING_DATE => __('Add opening date to Google Business Profile'),
            self::FIELD_MENU => __('Add menu to Google Business Profile'),
            self::FIELD_BOOKING_LINK => __('Add booking link to Google Business Profile'),
            self::FIELD_ATTRIBUTES => __('Add business attributes to Google Business Profile'),
            self::FIELD_SOCIAL_LINKS => __('Add social links to Google Business Profile'),
            default => __('Complete missing Google Business Profile details'),
        };
    }

    public static function fieldName(string $field): string
    {
        return match ($field) {
            self::FIELD_WEBSITE => __('website'),
            self::FIELD_PHONE => __('phone number'),
            self::FIELD_BUSINESS_HOURS => __('business hours'),
            self::FIELD_ADDRESS => __('address'),
            self::FIELD_BUSINESS_DESCRIPTION => __('business description'),
            self::FIELD_BUSINESS_CATEGORIES => __('business categories'),
            self::FIELD_LOGO => __('logo'),
            self::FIELD_PHOTOS => __('photos'),
            self::FIELD_SERVICES => __('services'),
            self::FIELD_PRODUCTS => __('products'),
            self::FIELD_OPENING_DATE => __('opening date'),
            self::FIELD_MENU => __('menu'),
            self::FIELD_BOOKING_LINK => __('booking link'),
            self::FIELD_ATTRIBUTES => __('attributes'),
            self::FIELD_SOCIAL_LINKS => __('social links'),
            default => __('profile details'),
        };
    }

    public static function labelIsUgly(string $label): bool
    {
        $lower = str($label)->lower()->ascii()->toString();

        if (str_contains($lower, 'update profile:')) {
            return true;
        }

        // The safe fallback label itself is not ugly
        if (str_contains($lower, 'complete missing')
            && ! str_contains($lower, 'complete missing google business profile details')) {
            return true;
        }

        // Flag raw non-English fragments that survived normalization
        $rawFragments = [
            'completeaz', 'programul de functionare', 'datele esentiale',
            'informatiile esentiale', 'profilului google',
        ];
        foreach ($rawFragments as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return false;
    }

    public static function labelIsTruncated(string $label): bool
    {
        $len = mb_strlen($label);

        return $len > 80;
    }

    private static function cleanTitle(string $title): string
    {
        return str($title)
            ->replace('Complete missing profile field:', '')
            ->replace('complete missing profile field:', '')
            ->replace('Complete missing profile field :', '')
            ->replace('Add ', '')
            ->replace('add ', '')
            ->trim()
            ->toString();
    }

    /**
     * @return array<int, string>
     */
    private static function normalizeText(string $text): array
    {
        $detected = [];
        $seen = [];
        $lower = str($text)->lower()->ascii()->toString();

        $otherPatterns = self::patterns()[self::FIELD_OTHER_PROFILE_DETAILS] ?? [];
        $hasOther = false;
        foreach ($otherPatterns as $p) {
            if (str_contains($lower, $p)) {
                $hasOther = true;
                break;
            }
        }

        foreach (self::patterns() as $field => $patterns) {
            if ($field === self::FIELD_OTHER_PROFILE_DETAILS) {
                continue;
            }

            foreach ($patterns as $pattern) {
                if (str_contains($lower, $pattern)) {
                    if (! isset($seen[$field])) {
                        $detected[] = $field;
                        $seen[$field] = true;
                    }
                    break;
                }
            }
        }

        // Only add OTHER_PROFILE_DETAILS when nothing concrete was found
        if ($hasOther && empty($detected)) {
            $detected[] = self::FIELD_OTHER_PROFILE_DETAILS;
        }

        return $detected;
    }

    private static function normalizeToken(string $token): ?string
    {
        $lower = str($token)->lower()->ascii()->trim()->toString();

        if ($lower === '') {
            return null;
        }

        foreach (self::patterns() as $field => $patterns) {
            foreach ($patterns as $pattern) {
                if ($lower === $pattern || $lower === str_replace(' ', '_', $pattern)) {
                    return $field;
                }
            }
        }

        foreach (self::patterns() as $field => $patterns) {
            foreach ($patterns as $pattern) {
                if (str_contains($lower, $pattern) || str_contains($pattern, $lower)) {
                    return $field;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $fields
     */
    private static function sortFields(array &$fields): void
    {
        $order = [
            self::FIELD_WEBSITE,
            self::FIELD_PHONE,
            self::FIELD_BUSINESS_HOURS,
            self::FIELD_ADDRESS,
            self::FIELD_BUSINESS_DESCRIPTION,
            self::FIELD_BUSINESS_CATEGORIES,
            self::FIELD_LOGO,
            self::FIELD_PHOTOS,
            self::FIELD_SERVICES,
            self::FIELD_PRODUCTS,
            self::FIELD_OPENING_DATE,
            self::FIELD_MENU,
            self::FIELD_BOOKING_LINK,
            self::FIELD_ATTRIBUTES,
            self::FIELD_SOCIAL_LINKS,
            self::FIELD_OTHER_PROFILE_DETAILS,
        ];

        usort($fields, fn (string $a, string $b): int => array_search($a, $order) <=> array_search($b, $order));
    }
}
