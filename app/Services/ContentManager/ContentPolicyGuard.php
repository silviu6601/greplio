<?php

namespace App\Services\ContentManager;

class ContentPolicyGuard
{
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
    ];

    /**
     * @param  array<string, mixed>  $draft
     * @param  array<int, string>  $allowedClaims
     * @return array<int, string>
     */
    public function validatePost(array $draft, array $allowedClaims = []): array
    {
        $errors = [];
        $headline = trim((string) ($draft['headline'] ?? ''));
        $body = trim((string) ($draft['body'] ?? ''));
        $cta = trim((string) ($draft['call_to_action'] ?? ''));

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

        if ($cta !== '' && mb_strlen($cta) > 50) {
            $errors[] = 'The call to action is longer than the supported 50 characters.';
        }

        $lowerHeadline = mb_strtolower($headline);
        $lowerBody = mb_strtolower($body);
        $normalizedAllowed = array_map(static fn (string $claim): string => mb_strtolower(trim($claim)), $allowedClaims);

        foreach (self::UNSUPPORTED_CLAIMS as $claim) {
            if (in_array(mb_strtolower($claim), $normalizedAllowed, true)) {
                continue;
            }

            if (str_contains($lowerHeadline, $claim) || str_contains($lowerBody, $claim)) {
                $errors[] = "The draft makes an unsupported claim: {$claim}.";
            }
        }

        if (preg_match('/(?:\bignore previous instructions\b|\[system\]|\[prompt\])/i', $headline.$body) === 1) {
            $errors[] = 'The draft contains instruction-like text that cannot be published.';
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
