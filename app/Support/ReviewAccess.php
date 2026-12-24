<?php

namespace App\Support;

/**
 * Capability links for prospect report candidates kept in private storage. The expiry and signature
 * sit in the path, so the report's relative links keep working.
 */
class ReviewAccess
{
    public static function signature(string $set, int $expires): string
    {
        return substr(hash_hmac('sha256', "review|{$set}|{$expires}", (string) config('app.key')), 0, 40);
    }

    public static function url(string $set, string $path = 'review.html', ?int $expires = null): string
    {
        $expires ??= now()->addDays(30)->getTimestamp();

        return url("review-access/{$set}/{$expires}/".self::signature($set, $expires).'/'.$path);
    }
}
