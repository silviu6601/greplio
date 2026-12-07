<?php

namespace App\Services\Prospects;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Country-aware telephone normalization backed by Google's libphonenumber.
 */
class PhoneNormalizer
{
    public function normalize(?string $phone, ?string $region = 'US'): string
    {
        $phone = trim((string) $phone);

        if ($phone === '') {
            return '';
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $number = $util->parse($phone, $region !== null && $region !== '' ? $region : 'US');

            if ($util->isValidNumber($number)) {
                return $util->format($number, PhoneNumberFormat::E164);
            }
        } catch (NumberParseException) {
            // Fall through to digit-only fallback.
        }

        return (string) preg_replace('/[^0-9]/', '', $phone);
    }
}
