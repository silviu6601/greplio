<?php

namespace App\Services\Greplio\DataHub;

use App\Models\ReviewRequestRecipient;

/**
 * Shared, deterministic contact normalization used by BOTH the API/webhook
 * ingestion pipeline and the CSV import pipeline. CSV and API must never
 * diverge on how email/phone identities are canonicalized.
 */
class CustomerContactNormalizer
{
    public function normalizeEmail(?string $email): ?string
    {
        if (! filled($email)) {
            return null;
        }

        $email = mb_strtolower(trim((string) $email));

        return $email === '' ? null : $email;
    }

    public function normalizePhone(?string $phone): ?string
    {
        if (! filled($phone)) {
            return null;
        }

        return ReviewRequestRecipient::normalizePhone((string) $phone);
    }

    public function isE164Phone(?string $phone): bool
    {
        return ReviewRequestRecipient::isE164Phone($phone);
    }

    /**
     * Conservative identity key: email OR phone. Never name alone.
     */
    public function identityKey(?string $email, ?string $phone): ?string
    {
        $email = $this->normalizeEmail($email);
        $phone = $this->normalizePhone($phone);

        if ($email !== null) {
            return 'email:'.$email;
        }

        if ($phone !== null) {
            return 'phone:'.$phone;
        }

        return null;
    }
}
