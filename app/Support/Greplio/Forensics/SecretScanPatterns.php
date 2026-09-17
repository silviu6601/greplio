<?php

namespace App\Support\Greplio\Forensics;

/**
 * Shared private-artifact secret scan patterns.
 *
 * Kept in its own class so generated archives can ship the services that use
 * the scan without shipping the pattern literals themselves (which would
 * otherwise be a self-match).
 */
class SecretScanPatterns
{
    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            '/APP_KEY=base64:[A-Za-z0-9+\/=]{20,}/',
            '/sk-[A-Za-z0-9]{20,}/',
            '/DEEPSEEK_API_KEY=\S{10,}/',
            '/OPENAI_API_KEY=\S{10,}/',
            '/DB_PASSWORD=\S+/',
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        ];
    }
}
