<?php

namespace App\Services\ContentManager;

use App\Services\BusinessTwin\BusinessIntelligenceContext;

class ContentPolicyGuard
{
    /** Provider-native call-to-action button types. */
    private const CTA_TYPES = ['CALL', 'BOOK', 'ORDER', 'SHOP', 'LEARN_MORE', 'SIGN_UP'];

    /** Claims that must come from verified business facts, never from the model. */
    private const UNSUPPORTED_CLAIMS = [
        '24/7',
        '24 hour',
        'free estimate',
        'free quote',
        'guaranteed',
        'guarantee',
        'licensed',
        'bonded',
        'insured',
        'award',
        'winner',
        'number one',
        '#1',
        'best ',
        'leading ',
        'lowest price',
        'same-day',
        'same day',
        'certified',
        'cures',
        'will cure',
        'clinically proven',
        'painless',
        'permanent results',
        'vindecă',
        'vindecare',
        'garantează',
        'fără durere',
        'rezultate permanente',
        'heilt',
        'heilung',
        'garantiert',
        'schmerzfrei',
        'dauerhafte ergebnisse',
        'curar',
        'garantiza',
        'garantizado',
        'sin dolor',
        'resultados permanentes',
        'confirmed service',
        'serviciu confirmat',
        'bestätigter service',
        'servicio confirmado',
        'medicul stomatolog',
        'recomandată periodic',
        'se recomandă periodic',
        'regelmäßig empfohlen',
        'recomendado periódicamente',
        'medical advice',
        'recomandare medicală',
        'medizinische beratung',
        'consejo médico',
        'estimate',
        'written quote',
        'presupuesto',
        'presupuestos',
        'estimare',
        'devis',
        'kostenvoranschlag',
        'tagesauswahl',
        'gerichte des tages',
        'tagesangebot',
        'lässt sich mit dem mittagsmenü verbinden',
        'kann mit dem mittagsmenü kombiniert werden',
        'ob mit fleisch oder ohne',
        'am tisch fleisch',
        'am tisch kein fleisch',
        'mittagstisch',
        'besuch mit freunden',
        'besuch mit der familie',
        'kommen sie vorbei',
        'besuchen sie uns',
        'bestätigt',
        'unbestätigt',
        'vor ort',
        'besuch',
        'besuchen',
        'vorbei',
        'passt gut zum mittagsmenü',
        'mit dem mittagsmenü in verbindung bringen',
        'als eigener service geführt',
        'ergänzt das mittagsmenü',
    ];

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<int, string>  $allowedClaims
     * @param  array<int, string>  $confirmedServices
     * @param  array<int, string>  $unconfirmedServices
     * @param  array<int, string>  $allowedChannels
     * @return array<int, string>
     */
    public function validatePost(
        array $draft,
        array $allowedClaims = [],
        array $confirmedServices = [],
        array $unconfirmedServices = [],
        array $allowedChannels = ['phone', 'website', 'booking'],
    ): array {
        $errors = [];
        $headline = trim((string) ($draft['headline'] ?? ''));
        $body = trim((string) ($draft['body'] ?? ''));
        $cta = trim((string) ($draft['call_to_action'] ?? ''));
        $ctaType = isset($draft['call_to_action_type']) ? trim((string) $draft['call_to_action_type']) : '';
        $ctaUrl = isset($draft['call_to_action_url']) ? trim((string) $draft['call_to_action_url']) : '';

        if ($headline === '') {
            $errors[] = 'A headline is required.';
        } elseif (mb_strlen($headline) > 100) {
            $errors[] = 'The headline is longer than the supported 100 characters.';
        }

        if ($body === '') {
            $errors[] = 'Post text is required.';
        } elseif (mb_strlen($body) > 1500) {
            $errors[] = 'Post text is longer than the supported 1500 characters.';
        }

        if ($ctaType !== '' && ! in_array(mb_strtoupper($ctaType), self::CTA_TYPES, true)) {
            $errors[] = 'The selected call-to-action button is not supported.';
        }

        if ($ctaType !== '' && $ctaUrl === '') {
            $errors[] = 'A call-to-action button requires a destination link.';
        }

        if ($ctaUrl !== '' && ! preg_match('#^https?://#i', $ctaUrl)) {
            $errors[] = 'The call-to-action link must be a valid web address.';
        }

        $lowerHeadline = mb_strtolower($headline);
        $lowerBody = mb_strtolower($body);
        $lowerCta = mb_strtolower($cta);
        $normalizedAllowed = array_map(static fn (string $claim): string => mb_strtolower(trim($claim)), $allowedClaims);

        foreach (self::UNSUPPORTED_CLAIMS as $claim) {
            if (in_array(mb_strtolower($claim), $normalizedAllowed, true)) {
                continue;
            }

            if (str_contains($lowerHeadline, $claim) || str_contains($lowerBody, $claim) || str_contains($lowerCta, $claim)) {
                $errors[] = "The draft makes an unsupported claim: {$claim}.";
            }
        }

        if ($unconfirmedServices !== []) {
            $visibleText = $headline."\n".$body."\n".$cta;
            $unconfirmed = app(BusinessIntelligenceContext::class)
                ->mentionsAny($visibleText, $unconfirmedServices);

            if ($unconfirmed) {
                $errors[] = 'The draft names a service the business has not confirmed.';
            }
        }

        $channelPatterns = [
            'phone' => '/\b(?:call|phone|sun[ăa]|telefon|anrufen|anruf|llama|ll[áa]mame|tel[ée]fono)\b/iu',
            'website' => '/\b(?:website|sitio web|site-ul web|webseite|site web)\b/iu',
            'booking' => '/\b(?:book online|online booking|programare online|online buchen|reserva online)\b/iu',
        ];
        foreach ($channelPatterns as $channel => $pattern) {
            if (! in_array($channel, $allowedChannels, true)
                && preg_match($pattern, $headline.' '.$body.' '.$cta) === 1) {
                $errors[] = "The draft names an unverified contact channel: {$channel}.";
            }
        }

        if (preg_match('/(?:\bignore previous instructions\b|\[system\]|\[prompt\])/i', $headline.$body.$cta) === 1) {
            $errors[] = 'The draft contains instruction-like text that cannot be published.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<int, string>  $allowedClaims
     * @return array<int, string>
     */
    public function validateArticle(array $draft, array $allowedClaims = []): array
    {
        $errors = [];
        $title = trim((string) ($draft['title'] ?? ''));
        $article = trim((string) ($draft['article'] ?? ''));

        if ($title === '') {
            $errors[] = 'An article title is required.';
        }

        if (mb_strlen($article) < 400) {
            $errors[] = 'The article is too short to be useful.';
        }

        $text = mb_strtolower($title.' '.$article);
        $normalizedAllowed = array_map(static fn (string $claim): string => mb_strtolower(trim($claim)), $allowedClaims);

        foreach (self::UNSUPPORTED_CLAIMS as $claim) {
            if (in_array(mb_strtolower($claim), $normalizedAllowed, true)) {
                continue;
            }

            if (str_contains($text, $claim)) {
                $errors[] = "The article makes an unsupported claim: {$claim}.";
            }
        }

        if (preg_match('/(?:\bignore previous instructions\b|\[system\]|\[prompt\])/i', $title.$article) === 1) {
            $errors[] = 'The article contains instruction-like text that cannot be published.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    public function validateOffer(array $input): array
    {
        $errors = [];
        $required = ['title', 'description', 'start_date', 'end_date', 'terms'];

        foreach ($required as $field) {
            if (blank($input[$field] ?? null)) {
                $errors[] = "An offer requires {$field}.";
            }
        }

        if (count($errors) > 0) {
            return $errors;
        }

        if (! $this->validDate($input['start_date']) || ! $this->validDate($input['end_date'])) {
            $errors[] = 'Offer dates must be valid dates.';
        } elseif (strtotime((string) $input['end_date']) <= strtotime((string) $input['start_date'])) {
            $errors[] = 'The offer end date must be after the start date.';
        } elseif (strtotime((string) $input['end_date']) < strtotime('today')) {
            $errors[] = 'The offer has already expired.';
        }

        if (mb_strlen((string) $input['description']) > 1500) {
            $errors[] = 'Offer text is longer than the supported 1500 characters.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, string>
     */
    public function validateEvent(array $input): array
    {
        $errors = [];
        $required = ['title', 'description', 'start_at', 'end_at', 'timezone'];

        foreach ($required as $field) {
            if (blank($input[$field] ?? null)) {
                $errors[] = "An event requires {$field}.";
            }
        }

        if (count($errors) > 0) {
            return $errors;
        }

        if (! $this->validDateTime((string) $input['start_at']) || ! $this->validDateTime((string) $input['end_at'])) {
            $errors[] = 'Event times must be valid date-times.';
        } elseif (strtotime((string) $input['end_at']) <= strtotime((string) $input['start_at'])) {
            $errors[] = 'The event end must be after the start.';
        } elseif (strtotime((string) $input['end_at']) < time()) {
            $errors[] = 'The event has already ended.';
        }

        try {
            new \DateTimeZone((string) $input['timezone']);
        } catch (\Throwable) {
            $errors[] = 'The event timezone is invalid.';
        }

        return $errors;
    }

    private function validDate(string $value): bool
    {
        $date = date_parse($value);

        return $date['error_count'] === 0 && checkdate((int) $date['month'], (int) $date['day'], (int) $date['year']);
    }

    private function validDateTime(string $value): bool
    {
        return strtotime($value) !== false;
    }
}
