<?php

namespace App\Services\Greplio\BundleSocial;

class BundleSocialClientSelector
{
    public static function resolve(?string $mode, bool $enabled, string $environment): string
    {
        return match (true) {
            $mode === 'fake' => ArrayBundleSocialClient::class,
            $mode === 'http' => HttpBundleSocialClient::class,
            $environment === 'testing' => ArrayBundleSocialClient::class,
            default => HttpBundleSocialClient::class,
        };
    }
}
